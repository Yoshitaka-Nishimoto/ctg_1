# contextGraph.md — ctg_1 コンテキストグラフ設計書 兼 開発判断ログ

> **agent へ**: このファイルは仕様の正本です。実装がこのファイルと食い違う場合は、実装を直すか、ここに「開発判断ログ」を追記してから仕様を更新してください。黙って逸脱しないでください。

---

## 1. 概念（参考: YouTube「Context Graphs: AI's Next Big Idea」/ Foundation Capital 論考）

| 用語 | 意味 | ctg_1 での実体 |
|---|---|---|
| System of record（従来） | 「何が起きたか」を残す | `sources`, `transcript_segments`, `summaries` |
| **Decision trace（判断の痕跡）** | 「なぜそうしたか」を、判断の瞬間に一次記録として残す | `decision_traces` |
| **Exception（例外）** | ルール通りに処理できず、判断が要ったケース | `decision_traces.outcome = 'needs_review'` と、それへの人間の裁定 |
| **Precedent（前例）** | 過去の例外処理の結果。次の判断の入力になる | `decision_traces.is_precedent = true`（人間の裁定は既定で前例） |
| Cross-system signals | 複数ソースにまたがる手がかり | 複数動画・複数ノウハウ間のエッジ、類似度、出現回数 |
| Emergent schema | スキーマを利用から発見する | `relation_types`（未知の関係は `proposed` として登録し、人間が採用） |

基本原則:

1. **What と Why を分けて両方残す。** 事実（動画・字幕・抽出結果）と判断（なぜ重複とみなしたか、なぜこの字幕を選んだか）を別テーブルに保存し、エッジから判断へ辿れるようにする。
2. **判断は実行時に記録する。** 後からログを ETL して作るのではなく、ジョブ／エージェントが判断したその場で `decision_traces` を書く。
3. **人間の修正は最も価値の高いデータ。** 承認・却下・修正には必ず理由を求め、前例として次回の判断プロンプトに入れる。
4. **自動化してよい範囲はポリシーで明示する。** 閾値・優先順位は `config/ctg.php` とポリシー ID で管理し、判断の記録にポリシー ID を残す。
5. **スキーマは育てる。** 関係の種類は固定語彙から始め、AI が新しい関係を提案したら `proposed` として保存し、人間の採用で語彙を増やす。

---

## 2. 2 つのコンテキストグラフ

```
┌────────────────────────── プロダクトのコンテキストグラフ（PostgreSQL + pgvector）──────────────────────────┐
│  [source]──has──▶[segment]            [knowhow]◀─extracted_from─[source]                                   │
│     │                                   │  ▲  ╲                                                               │
│     └──summarized_as──▶[summary]        │  │   ╲─mentions──▶[concept]──related_to──▶[concept]                │
│                                         │  └──supports / contradicts / extends / duplicate_of──[knowhow]      │
│        すべてのエッジ ──decided_by──▶ [decision_trace] ◀──precedent_of── [decision_trace(human)]             │
└────────────────────────────────────────────────────────────────────────────────────────────────────────────┘
┌──────────── 開発のコンテキストグラフ ────────────┐
│ graphify-out/graph.json, GRAPH_REPORT.md（コード構造） │
│ + 本ファイル §9「開発判断ログ」（設計の Why）           │
└──────────────────────────────────────────────────┘
```

---

## 3. データモデル（PostgreSQL）

埋め込み次元 `D` は `config('ctg.embedding.dimensions')`（`.env` の `EMBEDDING_DIMENSIONS`）から読む。マイグレーションでもこの値を使う。

### 3.1 事実レイヤ（What）

**sources** — 取り込んだ動画
| 列 | 型 | 備考 |
|---|---|---|
| id | bigint PK | |
| url | text | 正規化済み `https://www.youtube.com/watch?v={video_id}` |
| video_id | varchar(32) unique | |
| title, channel, channel_id | text | |
| published_at | timestamptz null | |
| duration_sec | int null | |
| language | varchar(16) null | 採用した字幕言語 |
| transcript_kind | varchar(16) null | `manual` / `auto` / `asr`（音声文字起こし）/ `none` |
| status | varchar(24) | `queued, fetching, segmenting, summarizing, linking, done, failed, needs_review` |
| error | text null | |
| metadata | jsonb | yt-dlp の JSON から必要項目のみ |
| submitted_by | bigint null | users.id |
| timestamps | | |

**transcript_segments** — 検索・根拠用のチャンク
| 列 | 型 | 備考 |
|---|---|---|
| id | bigint PK | |
| source_id | FK cascade | |
| seq | int | (source_id, seq) unique |
| start_sec, end_sec | numeric(10,2) | 動画リンク `&t={floor(start_sec)}s` に使う |
| text | text | |
| token_estimate | int | |
| embedding | vector(D) | HNSW index（cosine） |

**summaries** — 要約（バージョン管理）
| 列 | 型 | 備考 |
|---|---|---|
| id, source_id | | |
| version | int | (source_id, version) unique |
| tldr | text | 1〜2 文 |
| body_md | text | 日本語 Markdown |
| key_points | jsonb | `[{text, start_sec}]` |
| model, prompt_version | varchar | |
| is_current | bool | |

**knowhows** — 再利用できる知見（グラフの主要ノード）
| 列 | 型 | 備考 |
|---|---|---|
| id | bigint PK | |
| source_id | FK | 初出の動画 |
| title | varchar(200) | 命令形・名詞句で簡潔に |
| body | text | 何を・いつ・なぜ・どうやって |
| category | varchar(64) | 例: 設計, 運用, 学習法, ツール, ビジネス |
| tags | jsonb | 文字列配列 |
| evidence | jsonb | `[{segment_id, start_sec, end_sec, quote_short}]`（quote は 100 字以内） |
| confidence | real | 0〜1（抽出時の自己評価） |
| status | varchar(16) | `active, merged, rejected, needs_review` |
| merged_into_id | FK self null | |
| embedding | vector(D) | HNSW index |

**concepts** — 概念・ツール・人物などのエンティティ
| 列 | 型 | 備考 |
|---|---|---|
| id | bigint PK | |
| name | varchar(200) | 表示名 |
| normalized_name | varchar(200) unique | 小文字化・空白正規化・表記ゆれ吸収後 |
| kind | varchar(32) | `concept, tool, person, organization, method` |
| description | text null | |
| aliases | jsonb | |
| embedding | vector(D) | |

### 3.2 グラフレイヤ（関係）

**relation_types** — 関係の語彙（育つスキーマ）
| 列 | 型 | 備考 |
|---|---|---|
| key | varchar(48) PK | |
| label_ja | varchar(100) | |
| directed | bool | |
| status | varchar(16) | `core`（初期語彙）/ `proposed`（AI 提案）/ `accepted` / `rejected` |
| proposed_by_trace_id | FK null | |
| usage_count | int | |

初期語彙（`core`、Seeder で投入）:

| key | label_ja | 方向 | from → to |
|---|---|---|---|
| extracted_from | 抽出元 | ○ | knowhow → source |
| summarized_as | 要約 | ○ | source → summary |
| mentions | 言及 | ○ | knowhow/source → concept |
| supports | 補強する | ○ | knowhow → knowhow |
| contradicts | 矛盾する | × | knowhow ↔ knowhow |
| extends | 発展させる | ○ | knowhow → knowhow |
| prerequisite_of | 前提となる | ○ | knowhow/concept → knowhow |
| example_of | 具体例である | ○ | knowhow → concept |
| duplicate_of | 重複 | ○ | knowhow → knowhow（統合先） |
| related_to | 関連 | × | concept ↔ concept |

**graph_edges**
| 列 | 型 | 備考 |
|---|---|---|
| id | bigint PK | |
| from_type, from_id | morph | `source, summary, knowhow, concept`（Relation::enforceMorphMap で短縮名を固定） |
| to_type, to_id | morph | |
| relation | FK → relation_types.key | |
| weight | real | 0〜1（類似度または判定の確信度） |
| evidence | jsonb | 根拠のセグメント ID・時刻など |
| decision_trace_id | FK null | **このエッジを作った判断**（Why への入口） |
| status | varchar(16) | `active, retracted` |
| unique | (from_type, from_id, to_type, to_id, relation) | |

無向の関係は `from_id < to_id` に正規化して 1 本だけ保存する。

### 3.3 判断レイヤ（Why）

**decision_traces**
| 列 | 型 | 備考 |
|---|---|---|
| id | bigint PK | |
| action | varchar(48) | 下表 |
| actor_type | varchar(16) | `agent, job, human, system` |
| actor_id | varchar(100) | エージェントクラス名・ジョブ名・users.id |
| subject_type, subject_id | morph | 判断の対象 |
| inputs | jsonb | 判断に使った文脈: 候補 ID と類似度、参照したセグメント、**参照した前例 ID** |
| policy_ids | jsonb | 適用したポリシー（§5） |
| rationale | text | 理由（日本語、200〜600 字目安） |
| outcome | varchar(32) | `applied, skipped, needs_review, approved, rejected, overridden` |
| confidence | real null | |
| model, prompt_version | varchar null | AI 判断の場合 |
| parent_trace_id | FK self null | 人間の裁定 → 元の AI 判断 |
| is_precedent | bool | 人間の裁定は既定 true |
| embedding | vector(D) null | rationale + 対象要約の埋め込み（**類似した前例の検索用**） |
| created_at | | 更新しない（追記のみ） |

`decision_traces` は **追記のみ（append-only）** とする。訂正は新しいトレースを `parent_trace_id` 付きで追加する。

記録すべき action:

| action | いつ | actor |
|---|---|---|
| ingest.accept / ingest.skip_duplicate | URL 受付時 | job |
| transcript.select_track | 字幕トラック選択時（言語・手動/自動） | job |
| transcript.fallback_asr | 字幕なしで音声文字起こしに切替時 | job |
| summary.generate | 要約生成時（モデル・プロンプト版） | agent |
| knowhow.extract | ノウハウ抽出時（件数・除外理由） | agent |
| knowhow.link | ノウハウ間の関係判定時 | agent |
| knowhow.merge_proposal | 重複統合の提案時 | agent |
| concept.resolve | 概念の同一視（表記ゆれ統合）時 | agent/job |
| relation.propose | 未知の関係を提案時 | agent |
| review.approve / review.reject / review.edit | 人間がレビュー画面で裁定時 | human |
| answer.generate | 質問応答時（使った根拠 ID） | agent |

### 3.4 ER 図

```mermaid
erDiagram
    sources ||--o{ transcript_segments : has
    sources ||--o{ summaries : has
    sources ||--o{ knowhows : "first extracted"
    knowhows }o--o| knowhows : merged_into
    graph_edges }o--|| relation_types : relation
    graph_edges }o--o| decision_traces : decided_by
    decision_traces }o--o| decision_traces : parent
    relation_types }o--o| decision_traces : proposed_by
```

---

## 4. 処理フロー

### 4.1 取り込みパイプライン（キュー: `Bus::chain`）

```mermaid
flowchart TD
    A[URL 入力 Livewire] --> B{URL 正規化 / video_id 抽出}
    B -->|不正| X[バリデーションエラー]
    B --> C{既存 video_id?}
    C -->|あり| C1[trace: ingest.skip_duplicate → 既存ページへ]
    C -->|なし or 再取込指定| D[sources 作成 status=queued / trace: ingest.accept]
    D --> E[FetchTranscriptJob: yt-dlp でメタデータ + 字幕]
    E -->|字幕なし| E1{ASR 有効?}
    E1 -->|はい| E2[音声取得 → Transcription / trace: transcript.fallback_asr]
    E1 -->|いいえ| F1[status=failed + 理由 / 説明文のみで要約は行わない]
    E --> F[SegmentAndEmbedJob: 時刻付きチャンク化 + 埋め込み]
    E2 --> F
    F --> G[SummarizeJob: VideoSummarizer エージェント 構造化出力]
    G --> H[summaries, knowhows, concepts, edges 保存 / trace: summary.generate, knowhow.extract]
    H --> I[LinkKnowhowsJob: 類似検索 + 前例検索 → KnowhowLinker エージェント]
    I -->|確信度 ≥ 閾値 かつ ポリシー上自動可| J[edges 作成 trace outcome=applied]
    I -->|それ以外| K[trace outcome=needs_review → レビュー画面]
    J --> L[status=done]
    K --> L
```

### 4.2 字幕取得（yt-dlp）

```bash
# メタデータ
yt-dlp --skip-download --dump-json "<URL>"
# 字幕（手動字幕優先 → 自動字幕）
yt-dlp --skip-download --write-subs --write-auto-subs \
       --sub-langs "ja,ja-orig,en,en-orig" --sub-format "vtt" \
       -o "storage/app/private/yt/%(id)s/%(id)s.%(ext)s" "<URL>"
```

- 選択の優先順位は **P-001**。選んだトラックと候補一覧を `transcript.select_track` に記録する。
- VTT はタイムスタンプを保持したままパースし、自動字幕にありがちな重複行（ローリング表示）を除去する。
- コマンドは `Illuminate\Support\Facades\Process` で実行し、タイムアウト・終了コード・stderr を記録する。URL はシェルに文字列連結せず、引数配列で渡す。

### 4.3 セグメント化

- 目安: 1 セグメント 400〜700 トークン（日本語なら 800〜1,400 字）、前後 1 文の重なり。文の切れ目と字幕キューの境界で区切る。
- 各セグメントに `start_sec`（最初のキュー）と `end_sec`（最後のキュー）を持たせる。
- 埋め込みはバッチで生成する（`Embeddings::for([...])->generate()`）。キャッシュを有効にする。

### 4.4 要約・抽出（VideoSummarizer エージェント）

- 入力: タイトル、チャンネル、説明文の冒頭、全セグメント（`[seq|mm:ss] text` 形式）。字幕が長すぎる場合（目安 120k トークン超）は、セグメント群ごとに部分要約してから統合する（map-reduce）。
- 出力（構造化出力、すべて日本語）:

```json
{
  "tldr": "string",
  "summary_md": "string（見出し・箇条書きを含む Markdown）",
  "key_points": [{"text": "string", "start_sec": 0}],
  "knowhows": [{
    "title": "string", "body": "string", "category": "string",
    "tags": ["string"], "evidence_segment_seqs": [0], "confidence": 0.0
  }],
  "concepts": [{"name": "string", "kind": "concept|tool|person|organization|method", "description": "string"}],
  "knowhow_concepts": [{"knowhow_index": 0, "concept_name": "string", "relation": "mentions|example_of|prerequisite_of"}]
}
```

- ノウハウの条件（プロンプトに明記）: 動画の内容に根拠があること／他の文脈でも再利用できること／単なる事実の羅列や宣伝は除外すること／1 動画あたり 3〜15 件。
- 除外したものの傾向を `knowhow.extract` の rationale に残す。

### 4.5 関係付け（KnowhowLinker エージェント）= コンテキストグラフの中核

新しいノウハウ `k` ごとに次を行う。

1. **候補検索**: `knowhows` から `whereVectorSimilarTo('embedding', k.embedding, minSimilarity: 0.75)` で上位 8 件（同じ動画のものと `status != active` のものは除外）。
2. **前例検索**: `decision_traces` から `action in (knowhow.link, review.*)` かつ `is_precedent = true` のものを、`k` と候補の埋め込みで類似検索して上位 5 件。
3. **プロンプトの組み立て**（§6 の予算内）: `k`、候補（タイトル・本文・出典・類似度）、前例（AI の判断 → 人間の裁定と理由）、適用ポリシー。
4. **判定**（構造化出力）: 候補ごとに `relation`（語彙 + `none` + `other:<提案名>`）、`confidence`、`rationale`、`used_precedent_ids`。
5. **適用**: ポリシー P-002〜P-005 に従い、`applied` ならエッジを作成し、そうでなければ `needs_review` にする。どちらの場合も `decision_traces` を 1 件書き、エッジの `decision_trace_id` に紐付ける。
6. `other:<名前>` の場合は `relation_types` に `proposed` として登録し（`relation.propose`）、エッジは作らずレビューに回す。

### 4.6 レビュー（人間による例外処理）

- `/review` に `outcome = needs_review` の判断を一覧表示する（対象 2 件の比較表示、AI の理由、参照した前例）。
- 操作は **承認 / 却下 / 関係を変更して承認**。**理由の入力を必須**（20 字以上）にする。
- 裁定は新しい trace（`actor_type=human, parent_trace_id=元, is_precedent=true`）として追加し、エッジ作成や統合を実行する。
- `duplicate_of` を承認したら、統合元を `status=merged, merged_into_id` にし、統合元のエッジを統合先へ付け替える（付け替え自体も trace に残す）。

### 4.7 質問応答（Ask）

1. 質問を埋め込み、`knowhows` と `transcript_segments` をそれぞれ類似検索する（ハイブリッド: pg の全文検索 `to_tsvector('simple', ...)` も併用可）。
2. 上位ノウハウを起点に、グラフを 1〜2 ホップ展開する（§7 の再帰 CTE）。`contradicts` は必ず含める。
3. 関連する人間の裁定（前例）があれば「注意事項」として含める。
4. 回答エージェントは、**根拠 ID と動画リンク（`&t=秒s`）を必ず付け**、根拠がなければ「保存済みのノウハウからは答えられない」と答える。
5. `answer.generate` に、使った根拠 ID を記録する。

---

## 5. ポリシー（`config/ctg.php` で値を管理）

| ID | 内容 | 既定値 |
|---|---|---|
| P-001 | 字幕の選択順: 手動 ja → 手動 en → 自動 ja → 自動 en → その他の手動 → ASR（有効時のみ） | — |
| P-002 | `duplicate_of` は **自動適用しない**。類似度 ≥ `dup_review_threshold` かつ判定が duplicate ならレビューへ | 0.88 |
| P-003 | `contradicts` は自動適用せずレビューへ（AI の誤判定の影響が大きいため） | — |
| P-004 | `supports / extends / prerequisite_of / example_of` は確信度 ≥ `auto_link_confidence` なら自動適用 | 0.80 |
| P-005 | 同種の判断で、人間の前例と AI の結論が食い違う場合は、確信度にかかわらずレビューへ | — |
| P-006 | 出力言語は日本語。固有名詞・コード・コマンドは原文のまま | — |
| P-007 | 引用（quote_short）は 100 字以内。字幕全文を UI にそのまま表示しない（時刻リンクで元動画へ誘導） | 100 |
| P-008 | 同一 video_id の再取り込みは明示指定時のみ。その場合は summaries の version を上げ、古いノウハウは再リンク対象にする | — |

ポリシーを変えたら §9 に記録し、`prompt_version` を上げる。

---

## 6. コンテキスト組み立て（プロンプト予算）

| 要素 | 上限の目安 |
|---|---|
| システム指示 + ポリシー | 1.5k トークン |
| 対象ノウハウ | 0.5k |
| 候補ノウハウ（8 件） | 4k |
| 前例（5 件、AI 判断 + 人間裁定 + 理由） | 3k |
| 出力スキーマ | 0.5k |

前例の書式:

```
[前例 #123] 2026-12-20 人間が「却下」: AIは duplicate_of と判断(0.91)。
理由: 「同じテーマだが、片方は小規模チーム向け、もう片方は大規模組織向けで手順が異なるため別物として扱う」
```

---

## 7. グラフ探索 SQL（参考）

```sql
-- knowhow :id から 2 ホップ以内（active なエッジのみ、方向を問わず）
WITH RECURSIVE walk(node_type, node_id, depth, path) AS (
  SELECT 'knowhow'::text, :id::bigint, 0, ARRAY['knowhow:' || :id]
  UNION ALL
  SELECT CASE WHEN e.from_type = w.node_type AND e.from_id = w.node_id THEN e.to_type ELSE e.from_type END,
         CASE WHEN e.from_type = w.node_type AND e.from_id = w.node_id THEN e.to_id   ELSE e.from_id   END,
         w.depth + 1,
         w.path || (CASE WHEN e.from_type = w.node_type AND e.from_id = w.node_id
                         THEN e.to_type || ':' || e.to_id ELSE e.from_type || ':' || e.from_id END)
  FROM walk w
  JOIN graph_edges e
    ON e.status = 'active'
   AND ((e.from_type = w.node_type AND e.from_id = w.node_id)
     OR (e.to_type   = w.node_type AND e.to_id   = w.node_id))
  WHERE w.depth < 2
)
SELECT DISTINCT ON (node_type, node_id) node_type, node_id, depth
FROM walk
WHERE NOT (node_type = 'knowhow' AND node_id = :id)
  AND array_length(path, 1) = array_length(ARRAY(SELECT DISTINCT unnest(path)), 1)  -- 循環除外
ORDER BY node_type, node_id, depth;
```

実装は `App\Services\ContextGraph\GraphQuery` にまとめ、Eloquent から利用する。

---

## 8. 埋め込み設定

Anthropic は埋め込み API を提供していないため、埋め込みは別プロバイダを使う（Laravel AI SDK の埋め込み対応プロバイダ: OpenAI, OpenAI Compatible, Gemini, Azure, Bedrock, Cohere, Mistral, Jina, VoyageAI, Ollama, OpenRouter）。

| 選択肢 | `.env` 例 | 次元 | 備考 |
|---|---|---|---|
| **VoyageAI（既定・推奨）** | `EMBEDDING_PROVIDER=voyageai` `EMBEDDING_MODEL=<最新の汎用モデル>` `EMBEDDING_DIMENSIONS=1024` | 1024 | 日本語も可。モデル名は導入時に公式ドキュメントで確認する |
| OpenAI | `EMBEDDING_PROVIDER=openai` `EMBEDDING_MODEL=text-embedding-3-small` `EMBEDDING_DIMENSIONS=1536` | 1536 | |
| Ollama（ローカル・無料） | `EMBEDDING_PROVIDER=ollama` `EMBEDDING_MODEL=<埋め込みモデル>` `EMBEDDING_DIMENSIONS=<モデル依存>` | 可変 | GPU がない場合は遅い |

- **次元数は最初のマイグレーション前に確定する。** 変更時は列を作り直し、全件を再埋め込みする（Artisan コマンド `ctg:reembed` を用意する）。
- テキスト生成: `AI_TEXT_PROVIDER=anthropic`、`AI_SUMMARY_MODEL=claude-sonnet-5-5`（要約・関係判定）、`AI_FAST_MODEL=claude-haiku-5-5`（概念の正規化などの軽い処理）。

---

## 9. 開発判断ログ（Development Decision Traces）

> **agent へ**: 設計・ライブラリ選定・スキーマ変更・ポリシー変更・想定外の回避策を行ったら、ここに追記する（新しいものを下に）。書式は下のテンプレートに従う。**判断の理由と、採らなかった案**を必ず書く。

テンプレート:

```
### D-XXXX: <タイトル>
- 日付 / 判断者: YYYY-MM-DD / agent|human
- 文脈: なぜ判断が必要になったか
- 決定: 何をしたか
- 却下した案: 何を採らなかったか、その理由
- 影響: 変更したファイル・テーブル・ポリシー
- 前例参照: 関連する D-XXXX（あれば）
```

### D-0001: グラフ DB を別に立てず、PostgreSQL のノード/エッジテーブル + 再帰 CTE で実装する
- 日付 / 判断者: 2026-12-19 / human（設計時）
- 文脈: コンテキストグラフにはベクトル検索とグラフ探索の両方が必要。
- 決定: PostgreSQL + pgvector に一本化し、エッジは `graph_edges`（ポリモーフィック）、探索は再帰 CTE で行う。
- 却下した案: Neo4j の追加（運用対象が増え、ベクトルとの結合クエリが複雑になる）、Apache AGE（Sail の pgvector イメージに追加ビルドが必要で、Eloquent との相性が悪い）。
- 影響: §3, §7

### D-0002: 判断の記録（decision_traces）は追記のみとし、人間の裁定を前例として再利用する
- 日付 / 判断者: 2026-12-19 / human（設計時）
- 文脈: 参考動画の主題である「なぜ」の記録と監査可能性を担保するため。
- 決定: 更新・削除は行わず、訂正は `parent_trace_id` 付きの新規トレースで行う。人間の裁定は `is_precedent=true` とし、埋め込みで類似前例を検索して次の判断プロンプトに入れる。
- 却下した案: エッジに理由の列だけを持たせる案（判断の履歴と前例検索ができない）。
- 影響: §3.3, §4.5, §4.6

### D-0003: 重複・矛盾は自動適用しない
- 日付 / 判断者: 2026-12-19 / human（設計時）
- 文脈: 誤った統合はデータを壊し、元に戻しにくい。
- 決定: P-002, P-003 のとおり、レビューを必須とする。
- 却下した案: 類似度だけで自動統合する案。
- 影響: §5

### D-0004: アプリは Sail のまま動かし、WSL の Apache2 はリバースプロキシにする
- 日付 / 判断者: 2026-12-19 / human（設計時）
- 文脈: 既存環境に Apache2 と Sail があり、他の Sail プロジェクトとポートを共存させたい。
- 決定: Sail を `APP_PORT=8081` で起動し、Apache2 の `ctg1.localhost` から転送する。Laravel 側で trustProxies を設定する。
- 却下した案: Sail コンテナ内に Apache を入れる案（Sail 標準ランタイムから外れ、保守が重くなる）。
- 影響: CLAUDE.md Phase 2〜3

<!-- agent はこの下に D-0005 から追記する -->
