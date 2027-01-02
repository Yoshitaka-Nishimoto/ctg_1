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
│ trace-mcp の索引 ~/.trace/index/（コード構造）         │
│ + 本ファイル §9「開発判断ログ」（設計の Why）           │
└──────────────────────────────────────────────────┘
```

### 2.1 開発の記録先の役割分担（A-0003）

開発ツールにもそれぞれ記録の機能があるため、何をどこに書くかを決めておく。**「なぜ」の正本は判断ログだけ** とする。

| 記録先 | 書く内容 | 書き方 |
|---|---|---|
| 本ファイル §9（D-番号） | アプリを「なぜそう設計したか」（設計判断の正本） | 理由と却下した案を必ず書く |
| `codebase_analysis.md`（A-番号） | コード索引や開発ツールを「なぜそう使うか」 | 同上 |
| `.ai/rules`（Laravel Boost） | 「どう書くか」（コーディング規約） | 人間が頼んだときに `record-rule` で記録する。理由が要る規約は、判断ログに理由を書いて番号を添える |
| trace-mcp の判断記録 | 会話ログから抽出される補助情報 | 手では書かない。正本として参照しない |

アプリの `decision_traces`（§3.3）は、アプリ内の AI と利用者の判断の記録であり、上の開発の記録とは別のもの。

---

## 3. データモデル（PostgreSQL）

埋め込み次元 `D` は `config('ctg.embedding.dimensions')`（`.env` の `EMBEDDING_DIMENSIONS`）から読む。マイグレーションでもこの値を使う。

### 3.1 事実レイヤ（What）

**sources** — 取り込んだ出典（YouTube 動画・Web ページ・LLM とのチャット。D-0037）
| 列 | 型 | 備考 |
|---|---|---|
| id | bigint PK | |
| kind | varchar(16) | `youtube` / `web` / `chat` |
| url | text unique | 正規化済み。動画は `https://www.youtube.com/watch?v={video_id}`、それ以外は `#` 以降と `utm_*` などを除いた URL |
| video_id | varchar(32) null unique | 動画だけ |
| pasted_text | text null | 人間が貼り付けた本文（P-011） |
| title, channel, channel_id | text | |
| published_at | timestamptz null | |
| duration_sec | int null | |
| language | varchar(16) null | 採用した字幕言語 |
| transcript_kind | varchar(16) null | `manual` / `auto` / `asr`（音声文字起こし）/ `none`。動画以外は `page`（取得）/ `pasted`（貼り付け） |
| status | varchar(24) | `queued, fetching, segmenting, ready, summarizing, linking, done, failed, needs_review, needs_text`（本文の貼り付け待ち） |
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
| start_sec, end_sec | numeric(10,2) | 動画リンク `&t={floor(start_sec)}s` に使う。動画以外では秒ではなく段落の番号（D-0037） |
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
| verified_at | timestamptz null | 人間が内容・根拠を検証した日時（D-0040） |
| verified_by | FK users null | 検証したユーザー（D-0040） |
| stale_after | date null | 鮮度期限日。null 時はカテゴリ別既定日数で算出（D-0040） |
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
| analysis.accept | 「分析する」「再分析する」の受付時（D-0036） | job |
| transcript.select_track | 字幕トラック選択時（言語・手動/自動） | job |
| content.select | Web ページ・チャットの本文を決めたとき（取得 / 貼り付け / 読めない。D-0037） | job |
| content.paste | 人間が本文を貼り付けたとき（D-0037） | job |
| transcript.fallback_asr | 字幕なしで音声文字起こしに切替時 | job |
| summary.generate | 要約生成時（モデル・プロンプト版） | agent |
| knowhow.extract | ノウハウ抽出時（件数・除外理由） | agent |
| knowhow.link | ノウハウ間の関係判定時 | agent |
| knowhow.merge_proposal | 重複統合の提案時。P-010 で自動適用したときは、そのまま統合する（D-0031） | agent |
| concept.resolve | 概念の同一視（表記ゆれ統合）時 | agent/job |
| relation.propose | 未知の関係を提案時 | agent |
| review.approve / review.reject / review.edit | 人間がレビュー画面で裁定時。ノウハウ画面で AI が見送った組に関係を追加したときも review.edit（`inputs.manual=true`。D-0028） | human |
| review.add_link / review.retract_link | ノウハウ画面で、AI が判定していない組に人間が関係を追加・取り消したとき（D-0028） | human |
| answer.generate | 質問応答時（使った根拠 ID） | agent |
| assessment.generate | 費用・リスク・利益を予想したとき。レビュー画面では parent = レビュー対象の判断（D-0024）、動画の詳細画面では subject = 動画・parent なし（D-0029） | agent |
| okf.import | OKF ファイルからノウハウを作成・更新したとき（変更前後・ハッシュ・再埋め込み有無を記録、D-0039） | human/agent |
| okf.import_relation | OKF ファイルの `x-ctg-relations` からエッジ作成・レビュー送りを行ったとき（D-0039） | human/agent |
| knowhow.verify | 人間がノウハウの内容・根拠を確認して検証済みにしたとき（D-0040） | human |
| knowhow.refresh | 人間がノウハウを再確認し鮮度期限（`stale_after`）を延長したとき（D-0040） | human |
| knowhow.flag_stale | 人間がノウハウを明示的に鮮度切れとしてマークしたとき（D-0040） | human |
| outcome.record | 費用・リスク・利益の予想に対する実行結果・乖離・教訓を記録したとき（`is_precedent=true`、D-0041） | human |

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

取り込み（字幕の取得・分割・埋め込み）と分析（要約・ノウハウ抽出・関係付け）は別のチェーンで、分析は人間が「分析する」を押したときだけ始まる（D-0036）。下の図は動画の場合。Web ページとチャットでは `FetchTranscriptJob` の代わりに `FetchPageJob` が本文を用意し、サーバーが読めないものは `needs_text` で本文の貼り付けを待つ。その後は動画と同じ（D-0037）。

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
    F --> R[status=ready（未分析）]
    R -->|人間が「分析する」 / trace: analysis.accept| G[SummarizeJob: VideoSummarizer エージェント 構造化出力]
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

#### Web ページ・チャットの本文（D-0037）

- `WebPageClient` が HTML を取得し、`main` / `article`（なければ `body`）からメニュー・広告枠などを除いた本文を取り出す。GitHub のリポジトリは README を読む。
- 読めないとき（401 / 403、本文がほとんどない、対応していない形式）は `needs_text` にし、詳細画面で本文の貼り付けを受け付ける。接続エラーと 5xx は再試行する。
- 取得した本文と貼り付けた本文は `TextLineSplitter` で行に分け、段落の番号を位置として持たせる。

### 4.3 セグメント化

- 目安: 1 セグメント 400〜700 トークン（日本語なら 800〜1,400 字）、前後 1 文の重なり。文の切れ目と字幕キューの境界で区切る。
- 各セグメントに `start_sec`（最初のキュー）と `end_sec`（最後のキュー）を持たせる。
- 埋め込みはバッチで生成する（`Embeddings::for([...])->generate()`）。キャッシュを有効にする。

### 4.4 要約・抽出（VideoSummarizer エージェント）

動画以外では、プロンプトに `page_summarizer.md` を使い、位置は `[seq|段落 N]`、`key_points.start_sec` は段落の番号になる（D-0037）。以下は動画の場合。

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

1. **候補検索**（`status != active` は除外）: 別の動画のノウハウは `whereVectorSimilarTo('embedding', k.embedding, minSimilarity: 0.75)` で上位 8 件。同じ動画のノウハウは類似度にかかわらず全件（最大 14 件）。どちら向きでも判定済みの組は除外し、同じ組を二度判定しない（D-0027）。
2. **前例検索**: `decision_traces` から `action in (knowhow.link, review.*)` かつ `is_precedent = true` のものを、`k` と候補の埋め込みで類似検索して上位 5 件。
3. **プロンプトの組み立て**（§6 の予算内）: `k`、候補（タイトル・本文・出典・類似度）、前例（AI の判断 → 人間の裁定と理由）、適用ポリシー。
4. **判定**（構造化出力）: 候補ごとに `relation`（語彙 + `none` + `other:<提案名>`）、`confidence`、`rationale`、`used_precedent_ids`。
5. **適用**: ポリシー P-002〜P-005 に従い、`applied` ならエッジを作成し、そうでなければ `needs_review` にする。どちらの場合も `decision_traces` を 1 件書き、エッジの `decision_trace_id` に紐付ける。
6. `other:<名前>` の場合は `relation_types` に `proposed` として登録し（`relation.propose`）、エッジは作らずレビューに回す。

### 4.6 レビュー（人間による例外処理）

- `/review` に `outcome = needs_review` の判断を一覧表示する（対象 2 件の比較表示、AI の理由、参照した前例）。
- 操作は **承認 / 却下 / 関係を変更して承認**。**理由の入力を必須**（20 字以上）にする。再取り込み前後の同じ動画のノウハウどうしの「重複」は、P-010 の条件を満たせばレビューに回らず自動で統合される（D-0031）。条件を満たさずレビューに回ったものだけ、定型の理由をあらかじめ入れておく（書き換え可。D-0030）。
- 裁定は新しい trace（`actor_type=human, parent_trace_id=元, is_precedent=true`）として追加し、エッジ作成や統合を実行する。
- `duplicate_of` を承認したら、統合元を `status=merged, merged_into_id` にし、統合元のエッジを統合先へ付け替える（付け替え自体も trace に残す）。
- **AI の見落としの補正**（D-0028）: ノウハウ詳細画面で、人間が相手・関係・向き・理由（必須）を選んで関係を追加できる。AI が判定して見送った組（`skipped`）なら、その判断への裁定 `review.edit` として記録し、レビュー画面の「裁定済み」から修正できる。AI が判定していない組は `review.add_link` として記録し、ノウハウ画面から理由付きで取り消せる（`review.retract_link`）。どちらも前例になる。`duplicate_of` はここでは追加できない。

### 4.7 質問応答（Ask）

1. 質問を埋め込み、`knowhows` と `transcript_segments` をそれぞれ類似検索する（ハイブリッド: pg の全文検索 `to_tsvector('simple', ...)` も併用可）。
2. 上位ノウハウを起点に、グラフを 1〜2 ホップ展開する（§7 の再帰 CTE）。`contradicts` は必ず含める。
3. 関連する人間の裁定（前例）があれば「注意事項」として含める。
4. 回答エージェントは、**根拠 ID と動画リンク（`&t=秒s`）を必ず付け**、根拠がなければ「保存済みのノウハウからは答えられない」と答える。
5. `answer.generate` に、使った根拠 ID と回答本文（`answer_md`）・注意事項（`cautions`）を記録し、`/ask?trace=<id>` から過去履歴の閲覧とリンク遷移後の復元を行えるようにする（D-0042）。

### 4.8 OKF Export（第 1 段階、D-0038）

PostgreSQL を正本（Single Source of Truth）としたまま、人間や複数の AI Agent（Claude Code、Codex 等）が直接参照・共有できる **OKF（Open Knowledge Format、v0.3）** 形式（YAML frontmatter + Markdown 本文）へ出力する。

- **出力先**: `config('ctg.okf.export_path')`（既定は `storage/app/private/okf/`。`.gitignore` 対象で、DB からいつでも再生成する）。
- **ファイル構成**:
  - `sources/source-{id}.okf.md`: 出典 1 件 = 1 ファイル（要約・重要な論点・抽出ノウハウ一覧・出典単位の費用/リスク/利益予想・出典に関する判断の記録）。
  - `knowhows/knowhow-{id}.okf.md`: ノウハウ 1 件 = 1 ファイル（本文・根拠リンク・関連概念・関連ノウハウとエッジの判断理由・判断の記録・レビュー時の予想）。
  - `INDEX.md`: `--all` 出力時に生成する一覧インデックス。
- **OKF v0.3 標準属性と `x-ctg-` 独自拡張**:
  - 標準属性: `okf`（`0.3`）、`id`（`ctg:source:{id}` / `ctg:knowhow:{id}`）、`type`、`title`、`sources`（出典・根拠リンク。P-007 に従い字幕全文は出さず短い引用とリンクのみ）、`verified`（人間の裁定・追加判断が紐付く場合は `true`、AI 抽出のみは `false`）、`stale_after`（既定 180 日後の日付）、`updated_at`。
  - `x-ctg-` 独自拡張: `x-ctg-id`, `x-ctg-status`, `x-ctg-confidence`, `x-ctg-concepts`, `x-ctg-relations`（エッジの向き・種別・`decision_trace_id`・判断理由）, `x-ctg-decisions`（関連する `decision_traces`）, `x-ctg-assessments`（`assessments` の最新結果）など。
- **実行手段**: Artisan コマンド `ctg:export-okf`（`--all` / `--source=` / `--knowhow=` / `--include-inactive` / `--dir=`）と、詳細画面（`/sources/{source}`・`/knowhows/{knowhow}`）からの「OKF 出力」「OKF ダウンロード」。DB への書き込みや `decision_traces` の追記は行わない（読み取り専用の射影）。

### 4.9 OKF Import・検証・同期（第 2 段階、D-0039）

人間や外部 AI Agent（Claude Code、Codex 等）が編集・作成した OKF v0.3 ファイルを、Laravel のサービス層（`App\Services\Okf\*`）で **パース → スキーマ・参照・ポリシー検証 → 差分・競合チェック → トランザクション同期 → 記録** の順に処理して PostgreSQL へ反映する。

- **対象と権限境界**:
  - 主対象は `type: knowhow`（既存ノウハウの更新。新規作成は `--allow-create` または UI の明示指定時のみ）。`type: source` は参照整合性の検証のみとし、DB への書き戻しは行わない。
  - `x-ctg-decisions`・`x-ctg-assessments`・`verified`・`verified_at` は読み取り専用とし、OKF からの改ざんを無視する（警告を出力）。
  - 既存の `updated_at` より古いファイルは楽観的競合として停止する（`--force` 指定時のみ上書き）。
- **エッジ同期と安全ガード**:
  - `x-ctg-concepts` は `ConceptResolver` + `EdgeWriter` で和集合同期する。
  - `x-ctg-relations` の `duplicate_of`（P-002）と `contradicts`（P-003）は自動適用せず `needs_review` の trace としてレビューへ回す。`NOT_FOR_KNOWHOW_PAIRS`（D-0020）はエラー拒否。未知の語彙キーは `relation_types` に `proposed` で登録（`relation.propose`）してレビューへ回す。
  - `actor_type = agent` での Import では、`supports / extends / prerequisite_of` / 採用済み語彙でも `weight < auto_link_confidence`（0.80）なら `needs_review` へ回す（P-004）。既存エッジは OKF から行を消しても自動削除しない（取り消しはノウハウ画面の理由付き操作 D-0028）。
- **Embedding と記録**:
  - `title` または `body` が実際に変更された場合（または新規作成時）のみ `Embedder` で再埋め込みする（失敗時は D-0017 に従い `null` + 警告で継続）。
  - 変更理由は必須（10 字以上）。適用ごとに `DecisionRecorder` で `okf.import`（`is_precedent=false`）および `okf.import_relation`（`human` 適用時のみ `is_precedent=true`）を記録する。
- **実行手段**: `ctg:validate-okf`（DB 無変更の検証専用）、`ctg:import-okf`（`--dry-run` / `--actor=` / `--actor-id=` / `--reason=` / `--allow-create` / `--force`）、Web 画面 `/okf/import`（認証保護、差分プレビュー＋理由付き反映）。

### 4.10 品質・鮮度管理（第 3 段階、D-0040）

OKF v0.3 の `sources`・`verified`・`stale_after` の考え方を PostgreSQL 上の運用機能として組み込み、未検証情報や鮮度切れの知見を検出・再検証できるサイクルを回す（`App\Services\Okf\KnowledgeQualityService`）。

- **検証状態（`verified`）**: `knowhows.verified_at` が非 null なら検証済み、null なら未検証。既存の人間裁定から自動バックフィルはせず、ノウハウ本体の明示的な検証操作（`knowhow.verify` / `knowhow.refresh`、人間のみ・理由 10 字以上必須）に統一する。
- **鮮度管理（`stale_after`）**: 実効期限は `knowhows.stale_after ?? (verified_at ?? created_at) + カテゴリ別既定日数`（`AI活用 / ツール = 90日`, `運用 / ビジネス = 180日`, `設計 / 学習法 = 365日`, その他 180 日）。期限超過を `stale`、30 日以内を `expiring`、それ以外を `fresh` と判定する。
- **出典・根拠の品質シグナル（`sources`）**: `chat_unverified`（チャット由来かつ未検証）、`missing_evidence`（根拠が空）、`has_contradiction`（active な `contradicts` エッジあり）、`low_confidence`（確信度 < 0.65）を自動検出する。
- **OKF Export / Import との統合**: Export は `verified` / `verified_at` / `stale_after` / `x-ctg-quality` を出力する。Import では `stale_after` を同期可能とし、`verified` は読み取り専用を維持する。`actor_type = agent` が `title` または `body` を更新した場合は `verified_at` を自動リセットして要再検証とする。
- **実行手段・連携**: Artisan コマンド `ctg:quality-check`（`--filter=` / `--json`）、`/quality` 画面、`/knowhows`・`/knowhows/{id}` のバッジと更新フォーム、および `AskService`（`/ask` のプロンプトに検証・鮮度ラベルを付与、prompt_version v10）。

### 4.11 意思決定の学習（第 4 段階、D-0041）

LLM 本体の再学習を行わず、費用・リスク・利益の予想（`assessments`）と実際の実行結果（`assessment_outcomes`）の乖離を PostgreSQL に比較・蓄積し、次回の予想プロンプト（外部知識と評価ルール）へフィードバックする継続的学習サイクル（`App\Services\Okf\DecisionLearningService`）。

- **実績記録（`assessment_outcomes`）**: 完了済み予想（`status = 'done'`）に対して、定性評価（`verdict`: `better / as_expected / worse / inconclusive`）、実績サマリ（必須）、教訓（10 字以上必須）、任意で予測値・実績値・単位（両方入力かつ予測値 ≠ 0 なら `variance_pct` を自動算出）を追記記録する（1 予想に複数回の経過観察を追記可）。
- **前例化と類似検索**: 記録時に `outcome.record` の trace を `is_precedent = true` で保存して埋め込みを生成する（`PrecedentFinder` は `knowhow.link` / `review.*` のみに絞られているため関係付けとは混ざらない）。
- **次回予想への自動フィードバック**: `ImpactAssessmentService` は予想生成時に同じ観点の類似した過去実績・教訓を最大 3 件取得してプロンプトへ注入し（`config('ctg.learning.inject_into_assessments')`、prompt_version v11）、参照した実績 ID を `assessment.generate` の `inputs.used_outcome_ids` に残す。
- **OKF Export・可視化**: `OkfExporter` は `x-ctg-assessments[*].outcomes` として実績・教訓を出力する（Import 時は読み取り専用）。CLI `ctg:learning-report`（`--aspect=` / `--json`）、`/learning` 画面（観点別キャリブレーション集計・未記録予想からの入力・実績履歴）、および予想カード（`partials/assessment.blade.php`）から実績記録へアクセスできる。

---

## 5. ポリシー（`config/ctg.php` で値を管理）

| ID | 内容 | 既定値 |
|---|---|---|
| P-001 | 字幕の選択順: 手動 ja → 手動 en → 自動 ja → 自動 en → その他の手動 → ASR（有効時のみ） | — |
| P-002 | `duplicate_of` は **自動適用しない**（例外は P-010）。類似度 ≥ `dup_review_threshold` かつ判定が duplicate ならレビューへ | 0.88 |
| P-003 | `contradicts` は自動適用せずレビューへ（AI の誤判定の影響が大きいため） | — |
| P-004 | `supports / extends / prerequisite_of / example_of` は確信度 ≥ `auto_link_confidence` なら自動適用 | 0.80 |
| P-005 | 同種の判断で、人間の前例と AI の結論が食い違う場合は、確信度にかかわらずレビューへ（AI の結論が「関係なし」の場合も含む。D-0028） | — |
| P-006 | 出力言語は日本語。固有名詞・コード・コマンドは原文のまま | — |
| P-007 | 引用（quote_short）は 100 字以内。字幕全文を UI にそのまま表示しない（時刻リンクで元動画へ誘導） | 100 |
| P-008 | 同一 video_id の再取り込みは明示指定時のみ。その場合は summaries の version を上げ、古いノウハウは再リンク対象にする | — |
| P-009 | レビュー前・動画の詳細画面（D-0029）での費用・リスク・利益の予想は、動画の根拠を優先し、ない数値だけ Web 検索の一般的な目安で補う。Web 由来は `basis=web` と出典 URL を付けて `assessments` に置き、ノウハウ・根拠・エッジには入れない（D-0024） | 検索 3 回 |
| P-010 | P-002 の例外: 同じ動画で作成時刻が 60 秒以上離れた（＝再取り込みの前後の）2 つのノウハウを `duplicate_of` と判定し、類似度 ≥ `dup_review_threshold`、確信度 ≥ `auto_link_confidence`、古い版に人間の判断（人間の trace、または AI 以外が作ったエッジ）がない場合は、レビューに回さず古い版を新しい版に自動で統合する。P-005 が優先する（D-0031） | 0.88 / 0.80 |
| P-011 | Web ページは公開ページだけをサーバーが取得する。ローカル・社内のアドレス（転送先を含む）には接続しない。LLM のチャット（`chat_hosts`）は取得せず、人間が本文を貼り付ける。読めないページも貼り付けに切り替え、貼り付けた本文は取得より優先する（D-0037） | 上限 20 万字 |

ポリシーを変えたら §9 に記録し、`prompt_version` を上げる。

---

## 6. コンテキスト組み立て（プロンプト予算）

| 要素 | 上限の目安 |
|---|---|
| システム指示 + ポリシー | 1.5k トークン |
| 対象ノウハウ | 0.5k |
| 候補ノウハウ（別の動画 8 件 + 同じ動画 最大 14 件、D-0027） | 4k + 7k |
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
- テキスト生成: `AI_TEXT_PROVIDER=gemini`、`AI_SUMMARY_MODEL=gemini-4-hydrogen`（要約・関係判定）、`AI_FAST_MODEL=gemini-3.1-flash-lite`（概念の正規化などの軽い処理）。当初は Anthropic の想定だったが D-0016 で変更した。埋め込みは D-0014 のとおり Gemini（gemini-embedding-2、1536 次元）。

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

### D-0005: ホストの php で artisan が動かないため、Phase 1 の後処理は Docker の PHP コンテナで実行した
- 日付 / 判断者: 2026-12-19 / agent
- 文脈: ホストの PHP 8.5 に ext-xml / ext-dom が無く、`composer create-project` の依存解決に失敗し、`php artisan`（termwind が DOMDocument を使う）も失敗した。拡張の導入には sudo（`apt install php8.5-xml`）が必要。
- 決定: `composer create-project` は ext-xml / ext-dom / ext-xmlwriter のプラットフォーム要件を無視して依存だけ取得し、`package:discover`、`key:generate`、`composer require laravel/sail --dev`、`sail:install`、`sail:publish` はローカルにある `laravelsail/php84-composer` コンテナ（UID/GID をホストに合わせる）で実行した。実行環境は Sail（必要な拡張がそろっている）なので、アプリへの影響はない。
- 却下した案: 人間が sudo で php8.5-xml を入れるまで止まる案（ホスト php を使うのは Phase 1 だけのため）。ホストに別の PHP を入れる案（環境が増える）。
- 影響: composer.lock は PHP 8.5 で解決した。ホスト php の xml 拡張は未導入のまま（入れればホストの `php artisan` も動く）。

### D-0006: Laravel 13 スケルトンに laravel/sail が含まれないため、dev 依存として追加した
- 日付 / 判断者: 2026-12-19 / agent
- 文脈: Laravel 13 の `composer.json` には laravel/sail が無く、`php artisan sail:install` が存在しなかった。
- 決定: `composer require laravel/sail --dev` を実行してから、CLAUDE.md の手順どおり `sail:install --with=pgsql` と `sail:publish` を実行した。Sail は PHP 8.6 ランタイム（`docker/8.6/Dockerfile`）を選んだ。
- 却下した案: Sail を使わずに compose.yaml を手書きする案（CLAUDE.md の前提から外れる）。
- 影響: composer.json（require-dev）、compose.yaml、docker/

### D-0007: 既存 Sail プロジェクトと衝突しないよう、イメージ名・Vite ポート・compose プロジェクト名を固定した
- 日付 / 判断者: 2026-12-19 / agent
- 文脈: 同じマシンの既存 Sail（`video_manager`）が 80, 5173, 5432, 3306 などを使っている。Sail 既定のイメージ名 `sail-8.x/app` はプロジェクト間で共有されるため、改造した Dockerfile をビルドすると他プロジェクトのイメージタグを上書きするおそれがある。
- 決定: `compose.yaml` の laravel.test の `image:` を `ctg_1/sail-8.6-app` にし、`.env` に `VITE_PORT=5174` と `COMPOSE_PROJECT_NAME=ctg_1` を追加した。pgsql の `image:` は `postgres:18-alpine` から `pgvector/pgvector:pg18` に変えた（メジャーバージョンを合わせた）。
- 却下した案: 既定のイメージ名のまま使う案（他プロジェクトのイメージを書き換える危険がある）。
- 影響: compose.yaml、.env

### D-0008: Laravel が生成した Boost 用の CLAUDE.md / AGENTS.md は取り込まない
- 日付 / 判断者: 2026-12-19 / agent
- 文脈: Laravel 13 のスケルトンには、Laravel Boost の導入を促すブートストラップ文だけの `CLAUDE.md` と `AGENTS.md` が含まれている。
- 決定: 既存の CLAUDE.md は上書きせず、AGENTS.md も合流から除外した。Boost は導入していない（CLAUDE.md の手順に含まれないため）。付録にその旨を記録した。
- 却下した案: Boost を導入して CLAUDE.md を生成し直す案（プロジェクトの CLAUDE.md が上書きされる）。
- 影響: CLAUDE.md 付録
- 追記（2026-12-24）: Boost は `codebase_analysis.md` の A-0003 で導入した。CLAUDE.md の手書き部分は上書きされず、残っている。

### D-0009: エージェントの操作ミスでホスト上の `php artisan sail:install` が実行され、MySQL が追加されたため元に戻した
- 日付 / 判断者: 2026-12-19 / agent
- 文脈: Windows から `wsl.exe bash -lc` で heredoc を渡した際に引用が外れ、文中のバッククォートがコマンドとして実行された。その結果、ホストで `php artisan sail:install`（既定選択）が走り、compose.yaml に mysql サービスと `sail-mysql` ボリュームが追加され、`.env` が `DB_CONNECTION=mysql` に変わった。コンテナやボリュームは作られておらず、既存 Sail にも影響はない。
- 決定: mysql サービス・depends_on・ボリューム定義を削除し、`DB_CONNECTION=pgsql` に戻した。今後、文章を含む書き込みはファイル経由で行い、シェルの文字列に埋め込まない。
- 却下した案: `sail:install --with=pgsql` をやり直す案（pgvector・イメージ名の変更が再び失われる）。
- 影響: compose.yaml、.env

### D-0010: 開発環境では trustProxies(at: '*') を設定する
- 日付 / 判断者: 2026-12-19 / agent
- 文脈: WSL の Apache2 が `ctg1.localhost` から Sail（127.0.0.1:8081）へリバースプロキシするため、Laravel が X-Forwarded-* ヘッダを信頼する必要がある（D-0004）。
- 決定: `bootstrap/app.php` の `withMiddleware` に `$middleware->trustProxies(at: '*');` を追加した。ローカル開発専用の設定とする。
- 却下した案: プロキシの IP を固定する案（Docker のブリッジ経由で送信元 IP が変わりうるため、開発用途では手間に見合わない）。
- 影響: bootstrap/app.php。本番に出す場合は信頼するプロキシを限定すること。

### D-0011: Apache2 は :80 ではなく :8080 で待ち受ける
- 日付 / 判断者: 2026-12-19 / human（agent の提案を採用）
- 文脈: 既存 Sail（`video_manager-laravel.test-1`）が Docker で `0.0.0.0:80` を使用しており、Apache2 が :80 で起動できない。video_manager は稼働を続ける必要がある。
- 決定: `/etc/apache2/ports.conf` を `Listen 8080` にし、`docker/apache/ctg1.conf` を `<VirtualHost *:8080>` にした。000-default は無効化した。アプリの URL は `http://ctg1.localhost:8080`（`APP_URL` も同じ）。
- 却下した案: video_manager の `APP_PORT` を変える案（既存プロジェクトに手を入れ、その URL が変わる）。Apache を使わず 8081 に直接アクセスする案（D-0004 の構成から外れる）。
- 影響: docker/apache/ctg1.conf、.env（APP_URL）、CLAUDE.md の環境欄・Phase 3、D-0004 の「:80」は :8080 と読み替える。

### D-0012: Laravel AI SDK（v1.6.0）の既定プロバイダ・モデル・次元を .env から設定する
- 日付 / 判断者: 2026-12-19 / agent
- 文脈: Phase 4。SDK の既定はテキスト・埋め込みとも openai、埋め込みキャッシュは無効だった。vendor のソースで確認したところ、各プロバイダは `providers.<name>.models.text.{default,cheapest,smartest}` と `providers.<name>.models.embeddings.{default,dimensions}` を読み、未設定ならプロバイダ固有の既定（Anthropic: claude-sonnet-5-5 / claude-haiku-5-5、VoyageAI: voyage-4 / 1024）を使う。
- 決定: `config/ai.php` の `default` を `AI_TEXT_PROVIDER`（既定 anthropic）、`default_for_embeddings` を `EMBEDDING_PROVIDER`（既定 voyageai）にした。`caching.embeddings.cache=true` にした。anthropic の text モデルを `AI_SUMMARY_MODEL` / `AI_FAST_MODEL` にした。voyageai / openai / ollama の embeddings 設定は、`EMBEDDING_PROVIDER` が一致するときだけ `EMBEDDING_MODEL` / `EMBEDDING_DIMENSIONS` を使う（空なら SDK 既定）。アプリ固有の値は `config/ctg.php` に置いた（§5・§8 の値、`prompt_version=v1`）。
- 却下した案: 呼び出しごとに provider / model / dimensions を渡す案（設定が散らばり、次元数の不一致を起こしやすい）。
- 影響: config/ai.php、config/ctg.php、.env / .env.example

### D-0013: Livewire 4（v4.4.13）の既定規約に従う
- 日付 / 判断者: 2026-12-19 / agent
- 文脈: Phase 4 手順 4。Livewire 4 は規約が 3 系と異なる。
- 決定: `config/livewire.php` を公開し、既定のまま使う。`make:livewire` の既定は単一ファイルコンポーネント（sfc、ファイル名に絵文字の接頭辞）。コンポーネントは `resources/views/components` または `resources/views/livewire`、ページは `pages::`（`resources/views/pages`）、レイアウトは `layouts::app`（`resources/views/layouts/app.blade.php`）に置く。
- 却下した案: クラス形式（`type=class`）に切り替える案（Livewire 4 の推奨から外れるため。必要になった時点で再検討する）。
- 影響: config/livewire.php。Phase 7 の画面はこの規約で作る。

### D-0014: 埋め込みは Gemini（gemini-embedding-2）を 1536 次元で使う
- 日付 / 判断者: 2026-12-19 / human（agent の提案から選択）
- 文脈: 設計書（§8）の推奨は VoyageAI だが、VoyageAI のキーが無い。手元にあるのは Gemini と OpenAI のキー。gemini-embedding-2 の SDK 既定は 3072 次元で、pgvector の `vector` 型の HNSW インデックスの上限（2000 次元）を超える。
- 決定: `EMBEDDING_PROVIDER=gemini`、`EMBEDDING_MODEL=gemini-embedding-2`、`EMBEDDING_DIMENSIONS=1536`。laravel/ai の GeminiGateway は次元数を `outputDimensionality` として送ることを vendor で確認し、`Str::of('テスト')->toEmbeddings()` が 1536 要素の配列を返すことを確認した。`config/ai.php` の gemini に embeddings 設定を追加し、`config/ai.php` と `config/ctg.php` の既定を gemini / 1536 にした。
- 却下した案: VoyageAI 1024 次元（キーの新規取得が必要）。OpenAI text-embedding-3-small 1536 次元（動作は確実だが、既存プロジェクトと同じ Gemini を選んだ）。3072 次元のまま halfvec を使う案（スキーマが設計書から外れ、AsVector キャストとの相性が未確認）。
- 影響: .env / .env.example、config/ai.php、config/ctg.php。Phase 5 の vector 列は vector(1536)。次元を変えるときは `ctg:reembed` で全件を作り直す。

### D-0015: ユーザー登録・ログインは Laravel Fortify（画面は自作の Blade）で実装する
- 日付 / 判断者: 2026-12-19 / agent（人間の要望「/ で登録画面を表示し、ユーザー登録できるようにする」による）
- 文脈: CLAUDE.md Phase 7 は「認証は当面なし。追加する場合は Breeze/Starter Kit の選定を記録する」としていた。人間から登録機能の追加を求められた（Phase 4 の Anthropic キー確認待ちの間に、Phase 順から外れて実施）。
- 決定: laravel/fortify（v1.45 系、Laravel 13 対応）を導入した。有効な機能は registration / resetPasswords / updateProfileInformation / updatePasswords。画面は Tailwind 4 の Blade で自作した（`resources/views/auth/*`、レイアウトは Livewire 4 の `layouts::app` 名前空間と同じ `resources/views/layouts/app.blade.php`）。`/` は未ログインなら `/register` へリダイレクトし、ログイン後はホームを表示する（Phase 7 で URL 入力フォームに置き換える）。`fortify.home=/`。`APP_LOCALE=ja` にし、使っている検証ルールの日本語メッセージを `lang/ja/` に置いた。
- 却下した案: Breeze（Livewire スタックは Livewire 3 + Volt が前提で、導入済みの Livewire 4 と衝突する。Blade スタックも Tailwind の構成を書き換える）。Laravel の Livewire Starter Kit（新規プロジェクト用のテンプレートで、既存プロジェクトには入れられない）。2 段階認証・パスキー（画面と JS が追加で必要。今は不要なので無効化。fortify:install が作ったカラムとテーブルのマイグレーションは実行済みで、後から有効にできる）。
- 影響: composer.json、config/fortify.php、app/Providers/FortifyServiceProvider.php、app/Actions/Fortify/*、routes/web.php、resources/views/{layouts,auth,components}/、lang/ja/、users テーブル（two_factor_* カラム）、passkeys テーブル。sources.submitted_by は users.id を参照できる。

### D-0016: アプリの文章生成 AI は Gemini にし、Claude は開発（Claude Code）専用にする
- 日付 / 判断者: 2026-12-19 / human
- 文脈: 設計時はアプリの要約・抽出・関係判定に Anthropic API（Claude）を使う想定だった。人間は Claude Pro の契約で Claude Code を使っているが、Pro には API キーが含まれず、アプリから Claude を呼べない。Gemini のキーはある。
- 決定: アプリの AI（文章生成・構造化出力・埋め込み）はすべて Gemini にする。`AI_TEXT_PROVIDER=gemini`、`AI_SUMMARY_MODEL=gemini-4-hydrogen`（要約・関係判定）、`AI_FAST_MODEL=gemini-3.1-flash-lite`（概念の正規化などの軽い処理）。モデル名は推測せず、laravel/ai v1.6.0 の GeminiProvider の既定値（default / cheapest）をそのまま使った。Gemini ゲートウェイが構造化出力（responseSchema）に対応していることを vendor で確認した。Claude は Claude Code による設計・インフラ・コードの担当とする。
- 却下した案: Anthropic API キーを別途契約して使う案（追加費用がかかり、人間の希望に合わない）。OpenAI を文章生成に使う案（埋め込みと同じ Gemini にそろえる方が、キーと課金の管理が 1 つで済む）。
- 影響: config/ai.php（default=gemini、gemini.models.text を .env から）、config/ctg.php、.env / .env.example、§8 の記述、CLAUDE.md Phase 4。エージェントのクラス（VideoSummarizer 等）は特定のプロバイダに依存させず、config('ai.default') に従う。P-006（出力は日本語）は Gemini でも適用する。
- 前例参照: D-0014（埋め込みも Gemini）

### D-0017: Phase 5 のスキーマで §3 から補った点（埋め込み列の nullable 化など）
- 日付 / 判断者: 2026-12-20 / agent
- 文脈: Phase 5 で §3 のとおりにマイグレーションとモデルを作成した。§3 に明記がない点、§3 のままでは運用できない点を補う必要があった。
- 決定:
  1. **`embedding` 列は 4 テーブルとも nullable にした**（§3 で nullable と書かれているのは `decision_traces` だけ）。`ctg:reembed` で次元数を変えるときは、列を削除して `vector(D)` で作り直すしかない（1536 次元から別の次元へは型変換できない）。作り直した直後は全行が NULL になる。また、埋め込み API の一時的な失敗で事実（字幕・ノウハウ）の保存まで失敗させないため。未埋め込みの行は `ctg:reembed --missing` で補完する。
  2. **`decision_traces.subject_type/subject_id` を nullable にした**。`answer.generate` には保存済みの対象モデルが無いため。
  3. **`ctg:reembed` は `decision_traces.embedding` をクエリビルダで更新する**（Eloquent の updating イベントを通らない）。埋め込みは判断そのものではなく、rationale から計算した派生データなので、追記のみの原則（D-0002）の対象外とする。`DecisionRecorder` を含むアプリのコードからは、引き続き更新・削除をしない。
  4. マイグレーションの順序は、`relation_types.proposed_by_trace_id` と `graph_edges.decision_trace_id` が参照するため、`decision_traces` を `relation_types` と `graph_edges` より先にした。
  5. `real` 型の列（`confidence`, `weight`）は `$table->float(..., precision: 24)` で作った（Laravel 13 の Blueprint に `real()` が無く、PostgresGrammar では `float(24)` が `real` になる）。
  6. `knowhows.source_id` は cascade にしなかった（§3 は「FK」のみ。ノウハウは統合先として他の動画から参照されるため、動画の削除で連鎖的に消さない）。`transcript_segments` と `summaries` は cascade。
  7. `summaries` に「1 つの source につき `is_current=true` は 1 件まで」の部分ユニークインデックスを追加した。
  8. 埋め込みの生成は `App\Services\ContextGraph\Embedder` に集約し、`config('ctg.embedding.*')` の provider / model / dimensions を必ず明示して `Embeddings::for()` を呼ぶ。各モデルの `embeddingText()` が埋め込み元のテキストを返す。
  9. モデルは `#[Unguarded]` にした。書き込みは内部のサービス・ジョブだけが行い、リクエスト入力を直接渡さないため。
- 却下した案: `embedding` を NOT NULL のままにし、`ctg:reembed` で別名の列を作ってから入れ替える案（入れ替えの間に二重の列とインデックスが必要になり、HNSW の再構築コストも倍になる）。DB トリガーで `decision_traces` の UPDATE/DELETE を禁止する案（CLAUDE.md の指定はモデルイベントで、トリガーにすると `ctg:reembed` の埋め込み更新も止まる。必要になったら embedding 列以外の UPDATE だけを禁止するトリガーとして再検討する）。
- 影響: database/migrations/2026_12_20_00000{1..8}_*.php、app/Models/*、app/Services/ContextGraph/Embedder.php、app/Console/Commands/ReembedCommand.php、database/seeders/RelationTypeSeeder.php、AppServiceProvider（enforceMorphMap）。
- 前例参照: D-0002（追記のみ）、D-0014（1536 次元）

### D-0018: Phase 6 の取り込みパイプラインで §4 から補った点・変えた点
- 日付 / 判断者: 2026-12-20 / agent
- 文脈: Phase 6 を実装し、`SVUymPVBvfo` と関連動画 `zbb1ywHqW2A` で動作確認した。実際の yt-dlp の出力と Gemini での実行から、§4 のままでは不都合な点が見つかった。
- 決定:
  1. **P-001 の「自動字幕」は原語の音声認識トラックだけを指す。** YouTube は英語動画にも機械翻訳の自動字幕 `ja` を出すため、§5 の順のままだと「英語の音声認識 → 機械翻訳の日本語」という二重に劣化した字幕を選んでしまう。`<lang>-orig` または動画の言語と一致する自動字幕だけを候補にし、機械翻訳の自動字幕は選ばない（件数は trace に残す）。要約は日本語で出力するので、原語のまま渡す方が正確。`live_chat` は字幕ではないので手動字幕の候補から除く。実装は `SubtitleTrackSelector`。
  2. **map-reduce 要約は実装せず、上限を `ctg.max_transcript_tokens`（既定 600k）にした。** §4.4 の 120k は Claude を想定した値で、Gemini は 1M トークンを受け付ける（D-0016）。上限を超える字幕は `status=failed` とし、理由を `error` に残す。必要になったら map-reduce を実装する。
  3. **ASR フォールバック（P-001 の最後）は未実装。** `CTG_ASR_FALLBACK=false` が既定のため。字幕がない動画は `transcript.select_track`（outcome=skipped）を記録して `status=failed` にする。有効にした場合も `transcript.fallback_asr`（skipped、未実装と明記）を記録して止める。
  4. **知見と概念の埋め込みは `LinkKnowhowsJob` の冒頭で行う**（`SummarizeJob` では行わない）。`SummarizeJob` は AI の結果をすべて 1 トランザクションで保存し、その後に失敗しうる処理を置かない。こうすると、リトライで要約やノウハウが二重に作られない。`LinkKnowhowsJob` はノウハウごとに既存の link 判断があれば飛ばすので、リトライしても判断が重複しない。
  5. **VideoSummarizer の出力スキーマに `evidence_quote` と `excluded_note` を追加した。** §3.1 の `evidence.quote_short` に入れる引用と、§4.4 の「除外したものの傾向を rationale に残す」を、モデルに直接出させるため。引用は原文のまま 100 字以内（P-007）。
  6. **KnowhowLinker の出力に `direction` と `conflicts_with_precedent` を追加した。** 有向の関係（supports / extends など）の向きを決めるため。P-005 の判定は、モデルの自己申告と、決定的な規則（`used_precedent_ids` のうち、同じ関係を人間が却下・変更した前例があるか）の OR にした。
  7. **P-002 の解釈**: `duplicate_of` の判定で、類似度が `dup_review_threshold` 以上ならレビューに回し、未満なら skipped（重複とみなさない）として trace だけ残す。どちらの場合もエッジは自動で作らない。
  8. 語彙にない関係のキー（`other:` を付けずに返されたもの）は `other:<キー>` として扱い、`relation_types` に `proposed` で登録する（§4.5 手順 6）。
  9. `DecisionRecorder` は、前例（`is_precedent=true`）の trace だけをその場で埋め込む。前例検索の対象が前例だけだから。他の trace は `ctg:reembed --table=decision_traces --missing` で後から埋め込める。
  10. `.env` に `DB_QUEUE_RETRY_AFTER=660` を追加した。database キューの既定 90 秒のままだと、`--timeout=600` のワーカーで 90 秒を超えるジョブ（要約・関係付け）が実行中に別ワーカーへ再配布され、二重に実行される。
  11. VTT と解析済みの行は `storage/app/private/yt/{video_id}/` に置き、キューのペイロードには入れない（.gitignore 済み）。
- 却下した案: 機械翻訳の自動字幕 `ja` を P-001 どおりに優先する案（品質が落ちる）。map-reduce を先に実装する案（Gemini では当面不要で、プロンプトが 2 種類必要になる）。`SummarizeJob` で埋め込みまで行う案（埋め込みの失敗でリトライすると要約が二重になる）。
- 影響: §4.1〜§4.5 の実装、`app/Services/Youtube/*`、`app/Services/ContextGraph/*`、`app/Jobs/Ingest/*`、`app/Ai/*`、`resources/prompts/*`、`config/ctg.php`（max_transcript_tokens）、`.env` / `.env.example`。§5 の P-001 の記述は本エントリの解釈で読む。
- 前例参照: D-0016（Gemini）、D-0017（埋め込み列の nullable）

### D-0019: キューワーカーの常駐と Phase 7 の画面で決めたこと
- 日付 / 判断者: 2026-12-20 / human（queue サービスの追加を承認）+ agent（画面の詳細）
- 文脈: Phase 7 で画面から取り込みを始めるには、キューワーカーが常に動いている必要がある。また、レビュー・関係語彙・質問応答の画面を作るうえで、§4.6・§4.7 に書かれていない点を決める必要があった。
- 決定:
  1. **`compose.yaml` に `queue` サービスを追加した**（CLAUDE.md Phase 2 手順 5）。`laravel.test` と同じイメージ・ボリューム・ネットワークを使い、`php artisan queue:work --tries=3 --timeout=600 --sleep=3` を sail ユーザーで実行する（`start-container` が gosu で降格する）。`restart: unless-stopped`。**PHP のコードを変えたら `sail artisan queue:restart` を実行する**（ワーカーは起動時のコードを使い続けるため）。
  2. **すべての画面をログイン必須にした**（D-0015 で Fortify を導入済み）。未ログインで `/` を開くと登録画面へ、他の画面はログイン画面へ送る（`bootstrap/app.php` の `redirectGuestsTo`）。裁定者は `decision_traces.actor_id` にユーザー ID として残る。
  3. **画面のロジックはサービスに置いた**: `ReviewService`（裁定・エッジ作成・統合）、`RelationVocabulary`（語彙の採用・却下）、`AskService`（§4.7）。Livewire コンポーネント（Livewire 4 の単一ファイル、D-0013）は入力と表示だけを持つ。Phase 8 でサービスを直接テストできるようにするため。
  4. **統合のエッジ付け替えを `knowhow.merge`（actor_type=system、parent=人間の裁定）として記録する。** §3.3 の action 一覧にはないが、§4.6 の「付け替え自体も trace に残す」のため追加した。付け替えた元のエッジは `retracted` にし、`decision_trace_id` をこの trace に向ける（行は削除しない）。
  5. **裁定の二重実行を防ぐ**: AI の trace の行をロックし、人間の子 trace がすでにあれば拒否する。
  6. **語彙の採用・却下も理由を必須（20 字以上）にし、`review.approve / review.reject` の trace として残す**（parent=`relation.propose` の trace、subject なし）。ただし `is_precedent=false` にする。関係付けの前例検索に語彙の判断が混ざらないようにするため。`other:<名前>` の関係を含む判断は、その語彙が採用されるまでレビューで承認できない（変更して承認か却下を選ぶ）。
  7. **AI の Markdown は `Str::markdown`（`html_input=escape`、安全でないリンクを無効化）で描画し、`.md-body` の最小限の CSS で整形する。** @tailwindcss/typography は導入しない（npm の依存を増やさないため）。
  8. 質問応答（§4.7）は、ノウハウ 6 件・字幕 6 件（類似度 0.55 以上）を起点に、ノウハウ間のエッジを 1 ホップ展開し（`contradicts` を含む）、前例 3 件を注意事項として渡す。回答が引用した ID は、渡した ID だけに絞ってから `answer.generate` に記録する。
  9. ノウハウの意味検索は、入力のたびではなく送信時に 1 回だけ埋め込みを計算する（`Embedder` のキャッシュも有効）。
  10. `/graph`（任意）は今回は作らない。npm の依存（cytoscape 等）が増えるため。近傍は `/knowhows/{id}` に一覧で表示する。
- 却下した案: Livewire コンポーネントに裁定ロジックを直接書く案（テストしにくい）。語彙の判断も前例にする案（関係付けのプロンプトに無関係な前例が入る）。typography プラグインの導入。
- 影響: compose.yaml、bootstrap/app.php、routes/web.php、resources/views/{layouts,components,pages}、resources/css/app.css、app/Services/ContextGraph/{ReviewService,RelationVocabulary,AskService}.php、app/Support/Display.php。resources/views/home.blade.php は削除（`pages::home` に置き換え）。
- 前例参照: D-0013（Livewire 4）、D-0015（認証）、D-0018

### D-0020: ノウハウ間の関係判定で AI に渡す語彙を、ノウハウどうしの関係に絞る（prompt_version v2）
- 日付 / 判断者: 2026-12-20 / human（agent の提案を採用）
- 文脈: 3 本目の動画（`cTfuzlcrIMQ`）の取り込みで、レビュー待ち 7 件のうち 4 件が `related_to` だった。`related_to` は §3.2 で concept ↔ concept の語彙だが、KnowhowLinker に使用可能な語彙をすべて渡していたため、AI が「なんとなく関連」という弱い判定に使い、自動適用の対象外としてレビューに回っていた。人間はそのうち 2 件を「related_to は概念どうしの語彙で、ノウハウ間の関係としては弱すぎる」として却下した（前例 #47, #48）。
- 決定:
  1. KnowhowLinker に渡す語彙を、`supports / extends / prerequisite_of / contradicts / duplicate_of` と、人間が採用した語彙（status=accepted）だけにした（`PolicyGate::KNOWHOW_PAIR_RELATIONS`）。プロンプトに「上にないキーは使わない」「同じテーマ・なんとなく関連なら none」を明記した。
  2. それでも AI が `extracted_from / summarized_as / mentions / related_to / example_of`（`PolicyGate::NOT_FOR_KNOWHOW_PAIRS`）を返した場合は、確信度や前例にかかわらず `skipped` として trace だけ残す（レビューに回さない）。以前は語彙外のキーと同じく `other:` 扱いになり、`relation.propose` として既存の語彙を「提案」してしまう不具合もあった。
  3. レビュー画面の「関係を変更して承認」の選択肢も同じ定数で絞った（`example_of` も除外）。
  4. プロンプトを変えたので `prompt_version` を v2 に上げた。
- 却下した案: `related_to` をノウハウ間でも使える語彙にする案（「関連」はエッジとして情報が少なく、探索と質問応答のノイズになる。必要なら具体的な関係を `other:` で提案させて人間が採用する）。`related_to` を自動適用する案（同上）。
- 影響: app/Services/ContextGraph/PolicyGate.php、app/Jobs/Ingest/LinkKnowhowsJob.php、resources/prompts/knowhow_linker.md、resources/views/pages/⚡review.blade.php、config/ctg.php（prompt_version=v2）。既存のレビュー待ちの `related_to`（#39, #43）は人間が `/review` で裁定する。
- 前例参照: 前例 #47, #48（人間の裁定）、D-0018 の 8

### D-0021: 日時は UTC で保存し、画面では日本時間で表示する
- 日付 / 判断者: 2026-12-20 / agent（人間の要望「取り込み一覧に取り込み日時を出す」による）
- 文脈: `config/app.php` の timezone は UTC で、既存の行はすべて UTC で保存されている。取り込み日時を画面に出すと 9 時間ずれて見える。
- 決定: 保存は UTC のまま、表示だけ `config('ctg.display_timezone')`（既定 `Asia/Tokyo`、`.env` の `CTG_DISPLAY_TIMEZONE` で変更可）に変換する（`App\Support\Display::datetime()`）。取り込み一覧の取り込み日時と、判断の記録の日時に使う。
- 却下した案: `app.timezone` を `Asia/Tokyo` にする案（既存の UTC の行と新しい JST の行が混ざり、判断の記録の時系列が狂う）。
- 影響: config/ctg.php、app/Support/Display.php、resources/views/pages/⚡home.blade.php、resources/views/components/trace-detail.blade.php。

### D-0022: 人間の裁定を修正できるようにする（追記で訂正し、最新の裁定を有効とする）
- 日付 / 判断者: 2026-12-20 / agent（人間の要望「review の編集が無いので直せない」による）
- 文脈: `/review` で裁定した後、理由や判定を直す手段がなかった。`decision_traces` は追記のみ（D-0002）なので、行を更新して直すことはできない。
- 決定:
  1. 修正は、同じ AI 判断（parent）に対する**新しい人間の裁定**として追記する。`inputs.corrects_trace_id` に修正前の裁定の ID を入れる。action / outcome は通常の裁定と同じ（`review.approve / reject / edit`）。
  2. **有効な裁定は、各 AI 判断に対する最新の人間の裁定**とする（`ReviewService::effectiveRulings()`）。修正前の裁定は `is_precedent=true` のまま残るが、`PrecedentFinder` は、同じ親に後の人間の裁定がある裁定を前例として使わない。
  3. 修正前の裁定が作ったエッジは `retracted` にし（`decision_trace_id` は修正の裁定）、新しい判定でエッジを作る。同じ関係に戻した場合は、取り消したエッジが再び有効になる。
  4. 修正できるのは最新の裁定だけ（古い裁定を修正しようとすると拒否する）。重複として統合した裁定（`duplicate_of` の承認）は修正できない（統合の取り消しは未対応）。関係語彙の採用・却下も対象外。
  5. 画面: `/review` の「裁定済み（修正できます）」に有効な裁定を一覧し、「修正」で前の理由が入ったフォームを開く。修正前の裁定は履歴として表示する。ノウハウの詳細でも、修正済みの裁定を「前例として使われません」と表示する。
- 却下した案: `decision_traces` の行を更新する案（追記のみの原則に反し、「人間が最初にどう判断したか」が失われる）。修正前の裁定の `is_precedent` を false にする案（行の更新になる）。
- 影響: app/Services/ContextGraph/{ReviewService,PrecedentFinder}.php、resources/views/pages/⚡review.blade.php、resources/views/pages/knowhows/⚡show.blade.php。
- 前例参照: D-0002（追記のみ）、D-0019 の 5（二重裁定の防止）

### D-0023: 質問応答の「答えられるか」を 2 択から 3 段階（full / partial / none）にする（prompt_version v3）
- 日付 / 判断者: 2026-12-20 / agent（人間の報告「質問しても検索されない」による）
- 文脈: 人間が `/ask` で「自分の組織でコンテキストグラフを小さく始めるなら、最初に何をすべきか」などを質問したところ、画面に「十分に答えられませんでした」と表示された。調べると、検索は正しく動いており（ノウハウ 10 件・字幕 6 件を渡し、AI は 7〜9 件を引用して中身のある回答を書いていた）、AI が `answerable=false` を選び「保存済みのノウハウからは答えられない」と書き出していた。動画が質問に「直接」答えていないと、2 択では慎重な側に倒れていた。§4.7 の「根拠がなければ答えられないと答える」を厳しく解釈しすぎていた。
- 決定:
  1. `KnowledgeAnswerer` の出力を `answerable`（bool）から `coverage`（`full / partial / none`）に変えた。`none` は「関係する根拠がまったくない」場合だけ。迷ったら `partial`。
  2. プロンプトで、複数の根拠を組み合わせた推論を、推論とわかる書き方と根拠の明示を条件に許可した。一般知識での補完は引き続き禁止。`partial` では「答えられない」と書き出さず、最後に「動画で直接述べられていない点」を添える。
  3. 画面は `partial` で「動画で直接述べられていない部分があります」（青）、`none` で「根拠がありませんでした」（黄）を表示する。`answer.generate` の trace に `coverage` を残し、outcome は `none` のときだけ skipped。
  4. `prompt_version` を v3 に上げた。
- 確認: 同じ質問で `coverage=partial`、ノウハウ 8 件・字幕 4 件を引用した手順の回答になった。無関係な質問（カレーの作り方）は `none` で「答えられない」のまま。
- 却下した案: 検索件数や類似度の下限（0.55）を変える案（検索は正しく動いており、原因ではない）。「根拠がなければ答えない」ルールを外す案（一般知識での回答はこのシステムの目的に反する）。
- 影響: app/Ai/Agents/KnowledgeAnswerer.php、app/Services/ContextGraph/AskService.php、resources/prompts/knowledge_answerer.md、resources/views/pages/⚡ask.blade.php、config/ctg.php。

### D-0024: レビュー画面に「費用・リスク・利益」の予想ボタンを付け、動画にない数値は Web 検索で補う（P-009、prompt_version v4）
- 日付 / 判断者: 2026-12-20 / human（要望）+ agent（設計）
- 文脈: 人間から「裁定の前に、取り込んだ内容の費用・リスク・利益などの数値が要る。動画にない場合は Gemini の Web 検索で標準的な費用や一般的なリスクを補えないか」と要望があった。§1 の原則は「ノウハウは動画を根拠とする」なので、Web の情報をノウハウに混ぜると根拠の追跡ができなくなる。laravel/ai の `Providers\Tools\WebSearch` は Gemini では `google_search`（検索グラウンディング）になり、`gemini-4-hydrogen` で構造化出力と同時に使えることを実際に呼び出して確認した（約 35 秒、出典は `url_citation`）。
- 決定:
  1. `/review` の裁定欄に「費用予想」「リスク予想」「利益予想」のボタンを 1 つずつ置く。押したときだけ `AssessImpactJob`（キュー、tries=1）が `ImpactAssessor` を 1 観点ずつ呼ぶ。自動では走らせない（1 回ごとに Gemini と検索の料金がかかるため）。
  2. 入力は、レビュー対象の 2 つのノウハウ、その根拠セグメント、動画の要約、AI の判定理由。各項目に `basis`（video / web / inference）を付けさせる。`video` は渡したセグメント ID を指していなければ `inference` に落とす。
  3. 結果は新しいテーブル `assessments` に置く（観点ごとに最新を表示し、再予想は新しい行）。ノウハウ・evidence・graph_edges には書かない。完了時に `assessment.generate` の trace（parent = レビュー対象の判断、`is_precedent=false`）を記録する。
  4. Gemini の出典は一時的なリダイレクト URL（vertexaisearch.cloud.google.com）なので、保存時に Location を 1 回たどって実際のページの URL を保存する。表示する URL は http(s) のみ。
  5. `.env` の `CTG_WEB_ASSESSMENT=false` で Web 検索を止められる（そのときは推定として表示）。検索回数の上限は `CTG_WEB_ASSESSMENT_MAX_SEARCHES`（既定 3）。
- 却下した案: 取り込みのたびに全ノウハウを自動評価する案（費用がかさみ、レビューしない項目にも料金がかかる）。Web の数値をノウハウ本体や evidence に追記する案（動画の根拠と区別できなくなる、P-007 と §1 に反する）。Livewire のリクエスト内で同期的に呼ぶ案（30 秒以上かかり、Apache / PHP のタイムアウトにかかる）。3 観点を 1 回でまとめて出す案（人間の要望が観点ごとのボタンであり、必要な観点だけ費用をかけられる）。
- 追記（同日、人間の要望）: 予想ボタンに入力枠を付けた（カードごとに 1 つ、3 ボタン共通、300 字以内、任意）。例「レシピの材料を中国地方の相場で出してください」。指示は `assessments.instruction` と trace の `inputs.instruction` に残し、結果にも「指示: …」と表示する。プロンプトでは、対象・地域・時期・単位・前提は指示に合わせるが、観点・basis の付け方・出典・日本語は指示でも変えない（従えない点は summary に書く）。`prompt_version` を v5 に上げた。却下した案: ボタンごとに別の入力枠を置く案（同じ前提で 3 観点をそろえて比べたいことが多く、入力の手間が増える）。
- 影響: database/migrations/2026_12_20_000009_create_assessments_table.php、database/migrations/2026_12_20_000010_add_instruction_to_assessments_table.php、resources/views/partials/assessment-panel.blade.php、app/Models/Assessment.php、app/Ai/Agents/ImpactAssessor.php、resources/prompts/impact_assessor.md、app/Services/ContextGraph/ImpactAssessmentService.php、app/Jobs/Review/AssessImpactJob.php、resources/views/pages/⚡review.blade.php、resources/views/partials/assessment.blade.php、config/ctg.php。

### D-0025: 未ログインで `/` を開いたときの行き先を、登録画面からログイン画面に変える
- 日付 / 判断者: 2026-12-20 / human
- 文脈: D-0015 では、未ログインで `/` を開くと `/register`、他の画面は `/login` に送っていた。ユーザー登録が済み、普段は既存のアカウントでログインするだけになったため、人間から「デフォルト画面をログイン画面にしてほしい」と要望があった。
- 決定: `bootstrap/app.php` の `redirectGuestsTo` を、すべて `route('login')` に送るようにした。ログイン画面には「ユーザー登録」へのリンクがあるので、新しいユーザーも登録できる。
- 却下した案: `/` そのものにログインフォームを表示する案（ログイン後のホームと URL が重なり、Fortify のリダイレクト先 `fortify.home=/` とも競合する）。
- 影響: bootstrap/app.php。D-0015 と D-0019 の「`/` は登録画面へ」の記述はこの判断で置き換わる。

### D-0026: 開発用に Laravel Debugbar（fruitcake/laravel-debugbar）を導入する
- 日付 / 判断者: 2026-12-20 / human（導入の依頼）+ Claude（パッケージと設定の選定）
- 文脈: 人間から「laravel_debuger を導入してほしい」と依頼があった。画面ごとの SQL・ビュー・Livewire コンポーネント・処理時間をブラウザ上で確認したい。
- 決定: `fruitcake/laravel-debugbar` ^4.4 を `require-dev` に入れた（旧 `barryvdh/laravel-debugbar` は fruitcake に移管された後継）。設定ファイルは公開せず既定値を使う。`DEBUGBAR_ENABLED` が空のときは `APP_DEBUG` に従うため、ローカル（APP_DEBUG=true）でだけ表示される。`.env.example` に空の `DEBUGBAR_ENABLED=` を追加した。
- 却下した案: Laravel Telescope（DB にテーブルを追加し、取り込みジョブの量が多いと記録が膨らむ。必要になったら別途検討する）。`require`（本番依存）に入れる案（本番で露出させないため dev 専用にする）。
- 影響: composer.json / composer.lock / .env.example。queue サービスのジョブはリクエストではないので Debugbar の対象外（`DEBUGBAR_COLLECT_JOBS` は既定の false のまま）。

### D-0027: 同じ動画の中のノウハウどうしも関係付けの候補にする（prompt_version v6）
- 日付 / 判断者: 2026-12-20 / human（方針）+ Claude（実装方式）
- 文脈: §4.5 の候補検索は「同じ動画のものは除外」としていた（理由は記録されていない初期設計）。source #5 のように関連する動画がまだない動画では、候補が 0 件になり、関係付けの判断もレビューも生まれなかった。人間から「1 本の動画の中ほど強く関連する概念が多く、それがエッジで結ばれないと困る」と指摘があった。§1 の基本原則は関係付けを動画をまたぐものに限っておらず、語彙（prerequisite_of / extends / supports / contradicts）も動画の中で成り立つ。
- 決定:
  1. 同じ動画のノウハウを、類似度にかかわらず全件（最大 14 件 = 1 動画 15 件の上限 − 自分）候補に加える。動画の中では、前提や具体化の関係にあっても文面が似ているとは限らないため、類似度の下限（0.75）は別の動画の候補だけに使う。別の動画の候補（上位 8 件）は従来どおりで、同じ動画の候補に枠を奪われないよう別枠にした。
  2. 適用は別の動画の場合と同じポリシー（P-002〜P-005）に従う。確信度が `auto_link_confidence` 以上の supports / extends / prerequisite_of は自動でエッジにし、それ以外はレビューに回す（人間の方針）。
  3. 二重判定の防止: 判定済みかどうかをノウハウ単位ではなく「組」単位で見る。どちら向きでも `knowhow.link` / `knowhow.merge_proposal` / `relation.propose` の trace がある組は候補から外す。これで A→B と B→A を二度判定せず、ジョブの再実行も安全になる。
  4. プロンプトで候補に「同じ動画 / 別の動画」を示し、「同じ動画で扱われていること自体は関係ではない」と明記した。trace の `inputs.same_source` にも記録する。
  5. 要約をやり直さずに関係付けだけを再実行する `ctg:link {source?} {--all}` を追加した。既存の動画にこの変更を適用するときに使う（判定済みの組は飛ばすので、新しい組の分だけ AI を呼ぶ）。
- 却下した案: 同じ動画の中の関係はすべてレビューに回す案（人間の方針で不採用。件数が多く、確信度の高いものまで裁定するのは負担）。同じ動画の中では `duplicate_of` を使わせない案（再取り込み P-008 では古い版のノウハウが同じ動画に残るため、重複の判定が必要。P-002 で自動適用はされない）。同じ動画の候補にも類似度 0.75 の下限を掛ける案（動画の中の前提・発展の関係を取りこぼす）。同じ動画の候補を別の動画の候補と同じ上位 8 件の枠で競わせる案（同じ動画のものが上位を占め、動画をまたぐ関係が見つからなくなる）。
- 影響: §4.5 の手順 1、§6 の予算（候補が最大 22 件。Gemini の入力上限内）、`LinkKnowhowsJob`、`resources/prompts/knowhow_linker.md`、`config/ctg.php`（prompt_version v6）、`LinkCommand`。1 本の動画あたりの関係付けの AI 呼び出しは、件数は変わらず（ノウハウ 1 件につき 1 回）、プロンプトが長くなる。

### D-0028: ノウハウ詳細画面で、人間が関係を追加できるようにする（AI の見落としの補正）
- 日付 / 判断者: 2026-12-20 / human（方針）+ Claude（記録の形と実装）
- 文脈: D-0027 の後、source #5 の同じ動画の 28 組を AI はすべて「関係なし」（確信度 0.80〜0.95）と判定した。「関係なし」はレビューに回らないため、人間が AI の見落としを裁定する手段がなかった。人間が対応案から「ノウハウ詳細画面で人間が関係を追加する」を選んだ。
- 決定:
  1. ノウハウ詳細画面に「関係を追加」を置く。相手（既定は同じ動画のノウハウ、検索で他の動画も）、関係、向き、理由（20 字以上）を入力する。候補には、その組に対する AI の判断（関係なし・見送りなど）を表示し、選ぶと AI の理由を開いて見せる。
  2. 記録の形: AI が判定して見送った組（`skipped`）には、その AI の判断を親にした `review.edit`（`inputs.manual=true`、人間が選んだ向きを `inputs.direction` に入れる）を記録する。既存の裁定と同じ形なので、レビュー画面の「裁定済み」に並び、D-0022 の修正もそのまま使える。AI が判定していない組、または AI が別の関係で適用済みの組には、親のない `review.add_link` を記録する。どちらも `is_precedent=true`。
  3. `review.add_link` は、ノウハウ画面から理由付きで取り消せる（`review.retract_link`、前例にはしない）。取り消された `review.add_link` は前例から外す。
  4. 拒否する操作: `duplicate_of`（統合は取り消せないため、AI の提案をレビュー画面で承認する流れに限る）、ノウハウどうしの関係でない語彙、同じ関係のエッジがすでにある組、レビュー待ちの組（レビュー画面で裁定する）、裁定済みの組（レビュー画面から修正する）。
  5. **P-005 を「関係なし」にも適用する。** これまで PolicyGate は「関係なし」を P-005 より先に見送っていたため、人間が「AI は関係なしとしたが関係がある」と補正しても、似た組で AI がまた「関係なし」と判定するとレビューに回らなかった。P-005 の判定を「関係なし」の見送りより前に移し、前例と食い違う「関係なし」はレビューに回す。これで人間の補正が次の判断に効く。
  6. 人間が結んだ組（`review.add_link`）は、関係付けジョブが判定済みとみなし、AI が判定し直さない。
  7. 実装は `ReviewService::addLink / retractManualLink`（人間の裁定の書き込み口をレビューと共通にする）。`ReviewService::recordRuling` は追加の inputs で既定値を上書きできるようにし、`applyEdge` は裁定の向きを優先する。修正（`correct`）は元の裁定の向きを引き継ぐ。
- 却下した案: 同じ動画の「関係なし」をすべてレビューに回す案（28 組が並び負担が大きい）。弱い関係の語彙（「同じテーマ」など）を追加する案（前例 #47・#52 の「弱い関係では結ばない」に反する）。AI が判定していない組にも、形だけの AI の判断を作って親にする案（実際になかった判断の記録になり、判断の痕跡として誤り）。`review.add_link` もレビュー画面で修正できるようにする案（親を持たないため「裁定済み」の仕組みに乗らない。取り消しで十分と判断）。
- 影響: §3.3 の action 一覧、§4.6、§5 の P-005、`ReviewService`、`PrecedentFinder`、`PolicyGate`、`LinkKnowhowsJob`、ノウハウ詳細画面、レビュー画面（「ノウハウ画面で追加」の表示）。

### D-0029: 動画の詳細画面（要約）に、費用・リスク・利益の予想ボタンと指示欄を付ける（prompt_version v7）
- 日付 / 判断者: 2026-12-20 / human（要望）+ Claude（設計）
- 文脈: D-0024 の予想はレビュー項目（ノウハウどうしの関係についての AI の判断）にしか付けられず、レビュー項目のない動画（source #5 など）では予想できなかった。人間から「費用予想ができればよいので、取り込み詳細（要約）に予想ボタン 3 つと予想の指示を付けてほしい」と要望があった。
- 決定:
  1. `/sources/{id}` の要約欄に、レビュー画面と同じ部品（`partials/assessment-panel`）で「費用予想」「リスク予想」「利益予想」のボタンと指示欄（3 ボタン共通、300 字以内、任意）を置く。押したときだけ `AssessImpactJob` を走らせる（D-0024 と同じ。tries=1、自動実行しない）。
  2. `assessments` に `source_id`（null 可）を追加し、`review_trace_id` を null 可にした。どちらか一方だけが入ることを CHECK 制約 `assessments_one_target` で保証する。観点ごとに最新を表示し、再予想は新しい行にする。
  3. 入力は、動画の現在の要約（一言要約・本文・重要な論点）、有効なノウハウ（最大 15 件）、その根拠セグメント（ノウハウ 1 件につき 2 件まで）。プロンプトは動画用の `impact_assessor_source.md` を新設した（観点・basis の付け方・指示の扱いは D-0024 と同じ。項目がどのノウハウのものか分かるときは [K12] と書かせる）。
  4. 完了時の `assessment.generate` は subject = 動画、parent なし、`is_precedent=false`。P-009 のとおり、結果はノウハウ・evidence・エッジには書かない。
- 却下した案: 予想ボタンをノウハウごとに付ける案（要望は要約単位。ノウハウ 8〜15 件それぞれに料金がかかる）。動画用に別テーブルを作る案（表示・ジョブ・状態管理が同じで、二重になる）。`review_trace_id` に動画用のダミーの判断を作って入れる案（実際になかった判断の記録になる。D-0028 と同じ理由）。既存のプロンプトを動画にも使う案（「2 つのノウハウの関係を承認するか」という前提で書かれており、動画全体の見積もりと合わない）。
- 影響: database/migrations/2026_12_20_000011_add_source_to_assessments_table.php、`Assessment`、`ImpactAssessmentService`（`requestForSource`・`latestForSources`、run の共通部分を分割）、`ImpactAssessor`（プロンプト名を引数に）、resources/prompts/impact_assessor_source.md、動画の詳細画面、`partials/assessment-panel`（コメントのみ）、config/ctg.php（prompt_version v7）、§3.3、§5 の P-009。

### D-0030: 再取り込み前後の「重複」の裁定に、定型の理由をあらかじめ入れておく
- 日付 / 判断者: 2026-12-20 / human（方針）+ Claude（条件と文面）
- 文脈: source #5 を再取り込みすると、古い版と新しい版のノウハウがほぼ同じ内容で並び、「重複」の統合提案がレビューに 8 件前後並ぶ見込み。人間から「重複の承認は理由を未入力でもよいか」と質問があった。§4.6 と §1 の原則 3（人間の修正には必ず理由を求め、前例にする）があるため、理由の省略ではなく、定型文をあらかじめ入れる方式を人間が選んだ。
- 決定:
  1. レビュー画面で、AI の判定が `duplicate_of`、2 つのノウハウが同じ動画、作成時刻が 60 秒以上離れている（＝別の抽出。再取り込みの前後）場合だけ、理由欄に「再取り込み（P-008）で、同じ動画から同じ内容が再抽出されたため、「<統合先>」に統合する。」を入れておく。
  2. 書き換え・削除できる。理由の必須（20 字以上）は変えない。入れておいた文のままのときは、画面にその旨を表示する。
  3. 同じ抽出の中の重複（抽出の誤り）と、別の動画どうしの重複には入れない。人間が理由を書く。
- 却下した案: 「重複」の承認だけ理由を省略し、システムが定型文を記録する案（人間の理由ではない記録が前例になり、§1 の原則 3 から外れる）。毎回入力する案（再取り込みのたびに同じ文を 8 回前後書くことになる）。ノウハウに抽出の版（summary_id）を持たせて判定する案（スキーマ変更が要る。同じ動画で作成時刻が離れていれば別の抽出と判断できる）。
- 影響: §4.6、レビュー画面（`reasonTemplate`）、tests/Feature/ReviewReasonTemplateTest.php。

### D-0031: 再取り込み前後の「重複」は、条件付きでレビューに回さず自動で統合する（P-010、prompt_version v8）
- 日付 / 判断者: 2026-12-22 / human（方針）+ Claude（条件と実装）
- 文脈: D-0030 で定型の理由をあらかじめ入れる形にしたが、再取り込み前後の重複は仕組み上必ず生じるもので、人間は毎回同じ定型文で承認するだけになる。そのような裁定は「人間の判断」として中身がなく、前例としての価値も低い。人間から「1 本の動画の中の重複はレビューの必要がないのではないか」と提案があり、Claude が示した条件付きの案（下記）を人間が選んだ。
- 決定:
  1. **P-010** を追加する（P-002 の例外）。AI の判定が `duplicate_of`、2 つのノウハウが同じ動画で作成時刻が 60 秒以上離れている（再取り込みの前後。D-0030 と同じ基準）、類似度 ≥ `dup_review_threshold`（0.88）、確信度 ≥ `auto_link_confidence`（0.80）、古い版に人間の判断がない、のすべてを満たすときは `applied` にし、その場で統合する。
  2. 統合の向きは常に **古い版 → 新しい版**（新しい版が現在の要約・セグメントに対応するため）。AI の示した向きは使わない。統合はレビューの承認と同じ `ReviewService::merge` で行い、統合元のエッジの付け替えを `knowhow.merge`（parent = AI の判断）として残す。AI の判断なので前例にはしない（`is_precedent=false`）。
  3. 「人間の判断がある」とは、古い版について人間の trace（裁定・関係の追加や取り消し）があるか、古い版に AI 以外が作った有効なエッジ（人間の裁定、またはそれを付け替えた統合）があること。この場合は、自動で統合すると人間の判断が確認なしに付け替わるため、レビューに回す（D-0030 の定型の理由が入る）。
  4. 同じ抽出の中の重複（抽出の誤り）と、別の動画どうしの重複は、従来どおりレビューに回し、人間が理由を書く。P-005（前例との食い違い）は P-010 より優先する。
  5. 判定は `ReingestPair`（D-0030 の判定をレビュー画面と共通化）、適用は `PolicyGate::decideLink` の引数 `reingestMergeable`。trace の `inputs` に `reingest` と `old_has_human_touch` を記録する。関係付けジョブは、同じ実行の中で統合されたノウハウを以後の判定から外す。
- 却下した案: 同じ動画の重複をすべてレビューなしで統合する案（統合は取り消せない〔D-0022〕。抽出の誤りによる重複は、人間が見てプロンプトの改善につなげる価値がある）。人間の判断が付いた古い版も自動で統合する案（人間の判断が確認なしに付け替わる）。重複の承認だけ理由を省略する案（D-0030 で却下済み。人間の理由ではない記録が前例になる）。統合の向きを新しい版 → 古い版にする案（古い版は前の抽出のセグメントを根拠にしており、現在の要約と対応しない）。
- 影響: §3.3 の action 一覧、§4.6、§5 の P-002・P-010、`PolicyGate`、`LinkKnowhowsJob`、`ReviewService::merge`（統合の理由の文面）、`ReingestPair`（新規）、レビュー画面（`reasonTemplate` が `ReingestPair` を使う）、config/ctg.php（prompt_version v8）、tests/Unit/PolicyGateTest.php、tests/Feature/ReingestAutoMergeTest.php。D-0030 は、P-010 の条件を満たさずレビューに回った再取り込みの重複にだけ適用される。

### D-0032: 開発用グラフ（graphify）の初回構築の結果と、Windows 側の Claude Code から使うための調整（Phase 9）
- 日付 / 判断者: 2026-12-22 / Claude（CLAUDE.md Phase 9 の手順に従う）
- 文脈: Phase 9 で `/graphify .` を実行した。対象はコード 150・文書 11 ファイル（`.graphifyignore` で vendor・node_modules・storage・public/build などを除外。`.npmrc` は graphify が機密の可能性ありとして自動で除外）。結果は 1,047 ノード・2,029 エッジ・125 コミュニティ。文書の意味抽出は Claude Code のサブエージェント 1 つで行った（graphify 用の Gemini キーはシェルに設定していない）。
- 確認した結果:
  1. **中心ノードは設計と合っている。** 上位は `DecisionTrace`・`Source`・`Knowhow`・`DecisionRecorder`・`LinkKnowhowsJob`・`ReviewService`・`GraphEdge`。判断の痕跡（§3.3）が最も多くのコミュニティをつなぎ、ノウハウがハブ（§2.4）で、`DecisionRecorder` が唯一の書き込み口（D-0002）であることが、グラフの形にも表れている。
  2. 設計書の中心にない上位ノード: `User`（4 位）は Fortify の認証（D-0015）とテストの `actingAs` による。`ImpactAssessmentService`（8 位）は D-0024・D-0029 で加えた予想機能による。どちらも判断ログに記録済みの拡張で、設計とのズレではない。
  3. **文書の古い記述を 3 か所見つけて直した。** `docs/SETUP_手順書.md` の Apache の :80（D-0011 で :8080 に変更）と Anthropic・VoyageAI のキー（D-0016 で Gemini に変更）、`docs/prodact_ctg.md` の「同じ動画のノウハウは候補から除外」（D-0027 で変更）。グラフでは AMBIGUOUS のエッジとして見つかった。
  4. 既知の制約: 文書から抽出したノード（例: 「PolicyGate」の概念）とコードのノード（`PolicyGate` クラス）は ID が異なり、つながっていない。`graphify query` や `explain` では両方が出てくるので、当面はこのままにする。
- 決定:
  1. `graphify claude install` を実行した。CLAUDE.md に graphify の節が追記され、`.claude/settings.json` に PreToolUse（Bash|Grep, Read|Glob）と SessionStart（compact）のフックが入った。
  2. **フックのコマンドを、Windows 側からも動くように書き換えた。** 生成されたコマンドは WSL のパス（`/home/user/.local/bin/graphify`）を直接呼ぶ。この環境の Claude Code は Windows（VS Code 拡張・Git Bash）で動くため、そのままでは Read や Grep のたびにフックが失敗する。そこで、WSL の中では直接呼び、それ以外では `wsl.exe -d Ubuntu-26.04 --cd /home/user/ctg_1 -- graphify hook-guard ...` を経由する形にした。Git Bash は `/home/...` で始まる引数を Windows のパスに書き換えるため、`MSYS_NO_PATHCONV=1` を付けた。1 回あたり約 0.3 秒。
  3. CLAUDE.md のルール 9（「GRAPH_REPORT.md を先に読む」）を、追記された graphify の節（「コマンドを先に使い、レポートは全体を見直すときに読む」）に合わせた。Windows 側からの実行方法も書いた。Phase 9 の手順 4 も、コード変更後は `graphify update .`（AST のみ）、文書を大きく変えたら `/graphify . --update` と書き分けた。
  4. コミットの方針: `graph.json`・`GRAPH_REPORT.md`・`manifest.json`・`cost.json`・`.graphify_labels.json` はコミットする（次のセッションや別の環境でもグラフを使えるようにするため。graphify の追記にも、コミットした graph.json の差分が大きいのは想定内とある）。`cache/`（CLAUDE.md の規則 5）と、環境に固有の `.graphify_python`・`.graphify_root`、再生成できる `graph.html`（約 1 MB）はコミットしない。
- 却下した案: フックを生成されたままにする案（Windows 側では毎回失敗し、グラフの案内が出ない）。フックを外す案（graphify の導入手順から外れ、グラフを先に使う案内が出なくなる）。graphify を Windows 側にも入れる案（WSL と Windows で二重管理になり、グラフの生成元も分かれる）。`graphify-out/` をすべてコミットしない案（新しいセッションが毎回グラフを作り直すことになる）。
- 影響: `.claude/settings.json`（新規）、CLAUDE.md（ルール 9、Phase 9 の手順 4、進捗、graphify の節）、`.gitignore`、`docs/SETUP_手順書.md`、`docs/prodact_ctg.md`、`graphify-out/`。

### D-0033: 開発用のコード索引として trace-mcp を導入する
- 日付 / 判断者: 2026-12-24 / human（採用）+ Claude（導入方法）
- 文脈: 人間が「このシステムには trace-mcp が適している」と判断し、`docs/SETUP_手順書.md` §10 に沿った導入を指示した。Claude Code は Windows 側で動くため（D-0032 と同じ）、`trace init` が WSL の `~/.claude.json` と `~/.claude/settings.json` に書く設定は読み込まれない。
- 決定:
  1. WSL の nvm の Node に `trace-mcp` 3.48.1 をグローバルインストールした。利用統計は `~/.bashrc` の `TRACE_MCP_TELEMETRY=off` と `~/.trace/.config.json` の `usage_ping: false` の両方で止めた。
  2. MCP サーバーはプロジェクトの `.mcp.json` に `trace` として登録し、`wsl.exe` 経由で `~/.trace/bin/trace serve` を起動する。
  3. `.traceignore` で依存物・生成物に加えて、`.env` 系と `*.dump` を除外した（`.env.example` は残す）。索引は `~/.trace/index/` に置かれ、リポジトリには入らない。`.trace-mcp/` はコミットしない。
  4. 手順書の「Standard」のうち、フックと `~/.claude/CLAUDE.md` への追記は入れていない。フックは WSL 側に入れても動かず、追記は CLAUDE.md の「graphify を先に使う」と矛盾するため。graphify の扱いを人間が決めてから見直す。
- 却下した案: `trace init --yes`（Max になり、tweakcc と strict が有効になる。手順書が避けるよう指示）。グローバル設定への登録（Windows 側から読まれない）。
- 影響: `.mcp.json`・`.traceignore`（新規）、`.gitignore`。graphify は変更していない。

### D-0036: 取り込みと分析を分け、分析は「分析する」ボタンで始める
- 日付 / 判断者: 2026-12-26 / human（分離の指示）+ Claude（分け方）
- 文脈: 「取り込む」を押すと要約・ノウハウ抽出・関係付けまで一度に進んでいた。人間が、`video_manager` と同じように、要約と分析を別のボタンにするよう指示した。
- 決定:
  1. チェーンを 2 つに分けた。取り込み（`IngestYoutubeUrl`）は `FetchTranscriptJob` → `SegmentAndEmbedJob`、分析（`AnalyzeSource`、新規）は `SummarizeJob` → `LinkKnowhowsJob`。
  2. 取り込みが終わった状態として `sources.status` に `ready`（画面では「未分析」）を加えた。列は文字列なので、マイグレーションは要らない。
  3. ボタンは、取り込み一覧（未分析と、字幕がそろっている失敗の動画）と動画の詳細画面に置いた。分析済みの動画は詳細画面で「再分析する」になり、要約は新しい版になる（P-008）。
  4. 処理中の動画と、字幕の埋め込みがそろっていない動画の分析は断る。受付は `analysis.accept` として記録する。
  5. コマンドも分けた。`ctg:ingest` は取り込みまで、`ctg:analyze` が分析。`ctg:link` は未分析の動画を飛ばす（完了扱いになり、未分析だと分からなくなるため）。
- 却下した案: 埋め込みも分析に移す案（字幕の埋め込みは質問応答の検索にも使う。取り込みだけの動画も検索できるほうがよい）。取り込み時に「続けて分析する」を選べるようにする案（指示になく、ボタンを分ける意図が薄れる）。video_manager のように分析の版ごとのテーブルを作る案（`summaries.version` で足りる）。
- 影響: §3.1、§3.3、§4.1、`AnalyzeSource`・`AnalyzeCommand`（新規）、`IngestYoutubeUrl`、`SegmentAndEmbedJob`、`IngestCommand`、`LinkCommand`、`Source`、`Display`、取り込み画面、動画の詳細画面、`docs/`、CLAUDE.md。
- 前例参照: D-0018、D-0031（再分析の前後の重複にも P-010 が当てはまる）。

### D-0037: YouTube 以外に、Web ページと LLM のチャットも取り込めるようにする
- 日付 / 判断者: 2026-12-26 / human（対象の拡大の指示）+ Claude（方式）
- 文脈: 人間が、Web サイトや LLM のチャット画面の URL も取り込み、同じ「分析」ボタンで分析できるようにするよう指示した。`video_manager` には Web ページの取得と本文の貼り付けの実装がある。
- 決定:
  1. `sources.kind`（`youtube` / `web` / `chat`）を加え、`video_id` を null 可にした。種類は URL のホストで決める。YouTube の動画以外の URL（チャンネルなど）は、これまでどおり断る。
  2. Web ページは `WebPageClient`（video_manager の実装を元にした）で取得する。
  3. **チャットは取得を試みず、最初から本文の貼り付けを求める**（P-011）。チャットの画面はログインか JavaScript が必要で、取得するとログイン画面の文章を本文と取り違えるおそれがある。Web ページが読めなかったときも、同じ貼り付け欄を使う。
  4. 位置は既存の `start_sec` / `end_sec` に段落の番号を入れて表す。画面では `Source::positionLabel()` が「▶ 1:23」か「段落 12」に変え、`Source::linkAt()` がリンクを作る（Web ページは引用文へのテキストフラグメント付き）。
  5. サーバーが利用者の入力した URL を取得するので、ローカル・社内のアドレスには接続しない（`HostGuard`。転送先も確かめる）。
  6. 要約のプロンプトを分けた（`page_summarizer.md`、prompt_version v9）。チャットの LLM の回答は未検証として確信度を 0.6 以下にさせ、本文中の指示には従わせない。ほかのプロンプトの「動画」は「出典」に改めた。
  7. `IngestYoutubeUrl` を `IngestUrl` に改名した。`VideoSummarizer` は、過去の trace の `actor_id` と合わせるため改名しない。
- 却下した案: ヘッドレスブラウザで表示してから読む案（依存が大きく、ログインが必要なチャットには結局使えない）。共有リンクの内部データを解析する案（非公開の形式で、変わるたびに壊れる）。ログイン情報を預かる案（安全でない）。段落用の列を別に作る案（要約・根拠・画面のすべてで 2 系統になる）。
- 制約: PDF は取得できない（貼り付けは可）。200 で返るログイン画面は、本文として取り込まれることがある。そのときは詳細画面で本文を貼り付け直す。DNS の応答が確認と接続の間で変わる攻撃までは防いでいない。
- 影響: §3.1、§3.3、§4.1〜§4.4、P-011、`sources` のマイグレーション、`IngestUrl`・`PasteSourceText`・`FetchPageJob`・`IngestPipeline`・`TextLineSplitter`・`app/Services/Web/`、`Source`、`Display`、プロンプト、各画面、`config/ctg.php`、CLAUDE.md、`docs/`。
- 前例参照: D-0036、D-0020（語彙）、P-007。

### D-0038: OKF（Open Knowledge Format v0.3）の導入を、DB 正本の OKF Export（第 1 段階）から始める
- 日付 / 判断者: 2026-12-27 / human（方針・範囲・出力先・粒度を選択）+ agent（設計・実装）
- 文脈: `/sources/14` の検討に基づき、PostgreSQL + pgvector のコンテキストグラフを置き換えずに、人間と複数 AI Agent（Claude Code・Codex 等）が参照・共有できる OKF（YAML frontmatter + Markdown）を段階導入する。最初から双方向同期やファイル正本化を行うと不整合リスクが高いため、第 1 段階として OKF Export から着手する。
- 決定:
  1. **DB を正本とし、OKF は読み取り専用の出力物とする。** 出力先は `storage/app/private/okf/`（`config('ctg.okf.export_path')`、`.gitignore` 対象）。再生成前提のため DB のデータを壊さず、`decision_traces` も増やさない。
  2. **ファイル粒度は `sources/source-{id}.okf.md` + `knowhows/knowhow-{id}.okf.md`（全件出力時は `INDEX.md` も生成）** とする。相互に相対リンクで辿れるようにする。
  3. **YAML frontmatter は依存を増やさず自前の `App\Services\Okf\YamlFrontmatter` で生成する。** `composer.json` の本番依存を追加しないため（`symfony/yaml` は dev 依存経由のため、PHPUnit テスト側でのパース検証に使う）。
  4. **OKF v0.3 標準属性（`okf`, `id`, `type`, `title`, `sources`, `verified`, `stale_after`, `updated_at`）と `x-ctg-` 独自拡張** を出力する。`verified` は人間による裁定・関係追加の有無で判定し、AI 抽出のみは `false` にする。根拠は P-007 に従い、字幕全文ではなく位置リンクと短い引用（`quote_short`）のみを出力する。
  5. **実行手段は Artisan コマンド（`ctg:export-okf`）と詳細画面（`/sources/{source}`・`/knowhows/{knowhow}`）の「OKF 出力」「OKF ダウンロード」の両方** を用意する。ダウンロードルートは既存画面と同じく `auth` ミドルウェアで保護する（D-0019）。
- 却下した案: 第 1 段階と第 2 段階（Import・検証・同期）を一度に実装する案（スキーマ検証・同期衝突の設計が重くなり、Export 単独の検証が遅れる）。リポジトリ直下の `okf/` に出力して Git 管理する案（DB 変更のたびに差分が膨らみ、正本が二重に見えるおそれがあるため、まずは `storage/app/private/okf/` とした）。`symfony/yaml` を本番依存に追加する案（`CLAUDE.md` の依存変更制限に従い、自前シリアライザ＋テストでの `symfony/yaml` 検証とした）。
- 影響: §4.8、`config/ctg.php`、`.env.example`、`.gitignore`、`app/Services/Okf/*`、`app/Console/Commands/ExportOkfCommand.php`、`app/Http/Controllers/OkfExportController.php`、`routes/web.php`、詳細画面 2 ファイル、`CLAUDE.md`、`docs/`、テスト。
- 前例参照: D-0001（PostgreSQL 一本化）、D-0019（認証保護）、D-0024・D-0029（`assessments`）、P-007（引用のみ）。

### D-0039: OKF 第 2 段階として Import・検証・同期サービス層と CLI・Web UI を導入する
- 日付 / 判断者: 2026-12-27 / human（設計書を承認）+ agent（設計・実装）
- 文脈: D-0038 で OKF Export（第 1 段階）を実装した。人間や Claude Code・Codex 等の外部 AI Agent が編集した OKF ファイルを安全に PostgreSQL へ取り込むには、ファイル単体に欠けるスキーマ検証・参照整合性・競合検知・Embedding 再生成・判断履歴の記録をアプリケーション層で担保する必要がある（`/sources/14` ノウハウ #170）。
- 決定:
  1. **`symfony/yaml` を本番依存（`composer.json` の `require`）へ昇格する。** 手書きや Agent 編集の多様な有効 YAML（コメント・フロー構文・折りたたみスカラー等）を安全かつ仕様準拠でパースするため。
  2. **サービス層を `App\Services\Okf\{OkfDocument, OkfParser, OkfValidationResult, OkfValidator, OkfDiff, OkfImporter}` に分割する。** 既存の `EdgeWriter`・`ConceptResolver`・`DecisionRecorder`・`Embedder`・`PolicyGate` をそのまま使い、DB 正本と追記専用原則（D-0002）を守る。
  3. **書き込み境界と安全ガードを設ける。** 対象は `type: knowhow`（既定は既存更新のみ、`--allow-create` 明示時のみ新規作成）。`x-ctg-decisions`・`x-ctg-assessments`・`verified` は読み取り専用で無視し、`updated_at` による楽観的競合検知（`--force` で解除）を行う。`duplicate_of` / `contradicts` は `needs_review` へ回し、未知語彙は `proposed` 登録、既存エッジの自動削除は行わない。`title` / `body` 変更時のみ `Embedder` を再実行する。
  4. **変更理由を必須（10 字以上）とし、`okf.import`・`okf.import_relation` を `decision_traces` に記録する。** `actor_type = agent` では `weight < auto_link_confidence` の関係を自動で `needs_review` へ回す。
  5. **CLI（`ctg:validate-okf` / `ctg:import-okf`）と認証保護付きの Web 画面（`/okf/import`：検証・差分プレビュー＋理由付き反映）の両方を提供する。**
- 却下した案: 自前で YAML パーサを実装する案（YAML 仕様のエッジケースが多く保守負荷とバグリスクが高い）。OKF から `source`・`summaries`・`decision_traces` も一括書き戻しする案（既存の取り込みパイプラインおよび D-0002 追記専用原則と衝突する）。OKF 上で行を削除したら DB のエッジも自動削除する案（Agent 編集時の意図しない関係喪失リスクが高く、取り消しは理由付き操作 D-0028 に統一すべき）。変更理由を任意にする案（「なぜ変えたか」が残らずコンテキストグラフの原則に反する）。
- 影響: `composer.json` / `composer.lock`、§3.3、§4.9、`app/Services/Okf/*`、`app/Console/Commands/{ValidateOkfCommand,ImportOkfCommand}.php`、`routes/web.php`、`resources/views/pages/okf/⚡import.blade.php`、`resources/views/layouts/app.blade.php`、`CLAUDE.md`、`docs/`、テスト。
- 前例参照: D-0002（追記のみ）、D-0017（埋め込み失敗時の継続）、D-0020（語彙制限）、D-0028（手動関係追加・取り消し）、D-0038（OKF Export）。

### D-0040: OKF 第 3 段階として `sources` / `verified` / `stale_after` による品質・鮮度管理を導入する（prompt_version v10）
- 日付 / 判断者: 2026-12-27 / human（設計書を承認）+ agent（設計・実装）
- 文脈: D-0038・D-0039 で OKF の Export / Import を実装したが、`verified` はエッジ裁定からの間接推定、`stale_after` は更新日＋180日の固定計算に留まっていた。チャット由来の未検証回答（D-0037）や時間経過で古くなった知見を検出・再検証し、質問応答（`/ask`）や外部 AI Agent にも信頼度と鮮度を伝える仕組みが必要になった。
- 決定:
  1. **`knowhows` に `verified_at`・`verified_by`・`stale_after` 列を追加する。** 既存のエッジ裁定からの自動バックフィルは行わず、`verified_at = null` から始めてノウハウ本体の明示的な検証操作に統一する（関係の承認と内容の事実検証を混同しないため）。
  2. **`App\Services\Okf\KnowledgeQualityService` を新設する。** `verify` / `refresh` / `flagStale` は理由必須（10 字以上）で `knowhow.verify` / `knowhow.refresh` / `knowhow.flag_stale` の trace を記録する。カテゴリ別の既定鮮度日数（`AI活用/ツール=90日`, `運用/ビジネス=180日`, `設計/学習法=365日`）と品質シグナル（`chat_unverified`, `missing_evidence`, `has_contradiction`, `low_confidence`）を `config/ctg.php` で管理する。
  3. **OKF Export / Import と統合する。** Export は `knowhows.verified_at` と実効 `stale_after`、`x-ctg-quality` を出力する。Import では `stale_after` を同期可能にし、`verified` は読み取り専用を維持する。`actor_type = agent` が `title` または `body` を書き換えた場合は `verified_at` / `verified_by` を自動リセットして要再検証とする。
  4. **運用導線と `/ask` 連携を追加する。** `ctg:quality-check` コマンド（`--json` 対応）、`/quality` 画面、`/knowhows`・`/knowhows/{id}` のバッジ・操作 UI を用意し、`AskService` のプロンプトに検証・鮮度ラベルを付与して `prompt_version` を `v10` に上げた。
- 却下した案: 既存のエッジ裁定（`review.approve` 等）から `verified_at` を自動バックフィルする案（2 つのノウハウの関係を承認したことと、ノウハウ本体の事実性を検証したことは別判断のため）。`agent` の本文更新後も `verified_at` を残す案（未確認の AI 編集が人間検証済みとして扱われてしまう）。全カテゴリ一律 180 日固定にする案（AI・ツール系の鮮度劣化を見逃す）。
- 影響: §3.1、§3.3、§4.10、`database/migrations/2026_12_27_000001_add_quality_columns_to_knowhows_table.php`、`Knowhow`、`config/ctg.php`（`quality`, `prompt_version=v10`）、`.env.example`、`KnowledgeQualityService`、`OkfExporter`、`OkfDiff`、`OkfValidator`、`OkfImporter`、`AskService`、`resources/prompts/knowledge_answerer.md`、`QualityCheckCommand`、`routes/web.php`、`resources/views/layouts/app.blade.php`、`resources/views/pages/⚡quality.blade.php`、`resources/views/pages/knowhows/⚡{index,show}.blade.php`、`CLAUDE.md`、`docs/`、テスト。
- 前例参照: D-0002（追記のみ）、D-0023（質問応答のカバレッジ）、D-0037（チャットの未検証扱い）、D-0038・D-0039（OKF Export/Import）。

### D-0041: OKF 第 4 段階として予測値と実行結果の比較蓄積による意思決定の学習を導入する（prompt_version v11）
- 日付 / 判断者: 2026-12-27 / human（設計書を承認）+ agent（設計・実装）
- 文脈: 費用・リスク・利益の予想機能（D-0024・D-0029）は予想を出すだけで、実行後の実績と比較して次回の見積もり精度を高める仕組みが無かった。`/sources/14` ノウハウ #172 に従い、LLM の再学習ではなく外部知識と評価ルールの改善による継続的学習ループを構築する。
- 決定:
  1. **`assessment_outcomes` テーブルを新設し、1 予想に対して複数回の実績を追記できるようにする。** 定性評価（`verdict`）・実績サマリ・教訓（10 字以上）を必須とし、数値ペア（`predicted_value` / `actual_value` / `unit`）は任意（両方入力時に `variance_pct` を自動算出）とする。
  2. **`App\Services\Okf\DecisionLearningService` を新設し、記録時に `outcome.record` の trace（`is_precedent = true`、埋め込み付き）を保存する。** 観点別のキャリブレーション集計（`verdict` 分布・平均乖離率・根拠種別傾向）と、同じ観点の類似教訓検索（pgvector 類似度優先＋最新フォールバック）を提供する。
  3. **`ImpactAssessmentService` に過去実績・教訓（最大 3 件）を自動注入する（`prompt_version = v11`）。** `impact_assessor.md` / `impact_assessor_source.md` に過去乖離の補正指示を追加し、使った実績 ID を `assessment.generate` の `inputs.used_outcome_ids` に記録する。`config('ctg.learning.inject_into_assessments')` で切替可能。
  4. **OKF Export・CLI・Web UI へ統合する。** `OkfExporter` の `x-ctg-assessments[*].outcomes` に実績を出力し、`ctg:learning-report` コマンド、`/learning` 画面、および予想カード（`partials/assessment.blade.php`）からの導線を提供する。
- 却下した案: 数値入力を必須にする案（リスクや定性利益は数値化できないケースが多い）。1 予想につき 1 実績に制限して上書きする案（経過観察の履歴と追記専用原則が失われる）。`assessments` テーブルに直接実績列を足す案（複数回の観察履歴と予測の分離が崩れる）。
- 影響: §3.3、§4.11、`database/migrations/2026_12_27_000002_create_assessment_outcomes_table.php`、`AssessmentOutcome`、`Assessment`、`config/ctg.php`（`learning`, `prompt_version=v11`）、`.env.example`、`DecisionLearningService`、`ImpactAssessmentService`、`resources/prompts/impact_assessor*.md`、`OkfExporter`、`LearningReportCommand`、`routes/web.php`、`resources/views/layouts/app.blade.php`、`resources/views/pages/⚡learning.blade.php`、`resources/views/partials/assessment.blade.php`、`CLAUDE.md`、`docs/`、テスト。
- 前例参照: D-0002（追記のみ）、D-0024・D-0029（`assessments`）、D-0038〜D-0040（OKF 第 1〜3 段階）。

### D-0042: `/ask` の回答本文を `decision_traces` に保存し、履歴閲覧とリンク遷移後の復帰に対応する
- 日付 / 判断者: 2026-12-28 / human（履歴確認とリンク遷移後に戻れる要望）+ agent（方式）
- 文脈: これまでの `/ask` 画面は回答本文（`answer_md`）と注意事項（`cautions`）を Livewire の一時状態にしか持たず、`decision_traces`（`action = 'answer.generate'`）には質問文と根拠 ID しか保存していなかった。そのため過去の回答を見返せず、回答内のノウハウリンク（`[K...]`）をクリックしてから戻ると回答が消えてしまっていた。
- 決定:
  1. **`AskService::ask()` が `decision_traces.inputs`（jsonb）に `answer_md` と `cautions` も保存する。** 既存の `answer.generate` と同じテーブル・追記専用原則（D-0002）を保ちつつ、マイグレーション不要で新旧の履歴を一元的に扱えるようにした。
  2. **`/ask` 画面に `#[Url(as: 'trace', history: true)]` と過去履歴一覧を追加する。** 回答作成・履歴選択時に URL を `/ask?trace=<id>` に更新し、ブラウザの「戻る」や URL 直アクセス時に DB から回答と根拠リンクを復元する。`answer_md` が無い旧レコードは「質問と根拠のみ表示＋再回答ボタン」で安全に表示する。
  3. **ノウハウ詳細画面（`/knowhows/{id}`）へ `?from_ask=<trace_id>` を引き渡し、ヘッダに「← 質問の回答（#<id>）へ戻る」リンクを表示する。** `Display::citations()` が生成する本文中の `[K...]` リンクと根拠ノウハウ一覧リンクの双方に付与する。
- 却下した案: 専用の `ask_histories` テーブルを新設する案（既存の `decision_traces` の `answer.generate` と二重管理になり、既存履歴との一覧統合が煩雑になる）。`sessionStorage` のみで復元する案（別タブ・リロード・過去履歴の閲覧に対応できない）。ノウハウリンクを強制的に `target="_blank"` にする案（タブが増え続け、SPA ナビゲーションや戻る操作の期待に反する）。
- 影響: §4.7、`app/Services/ContextGraph/AskService.php`、`app/Support/Display.php`、`resources/views/pages/⚡ask.blade.php`、`resources/views/pages/knowhows/⚡show.blade.php`、`tests/Feature/AskHistoryTest.php`。
- 前例参照: D-0002（追記のみ）、D-0017（`answer.generate` の `subject = null`）、D-0023（3 段階カバレッジ）。

### D-0043: 取り込みサイトにジャンルを追加し、一覧を `video_manager` と同じ 3 列カード表示にする
- 日付 / 判断者: 2026-12-28 / human（ジャンル一覧と 3 列表示の要望）+ agent（実装）
- 文脈: 取り込み一覧（`/`）が増え、分野ごとに整理して見やすく一覧できるようにしたいという要望があった。同じ環境の `video_manager`（`pages/videos/⚡index.blade.php`）は 3 列カードグリッドとカード内ジャンル選択を採用している。
- 決定:
  1. `sources` テーブルに `genre`（`string(32)`, nullable, indexed）を追加する。
  2. `Source::GENRES` に `ai`（AI関連）、`video`（動画関連）、`investment`（投資）、`health`（健康）、`food`（食事）、`table_tennis`（卓球）、`other`（その他）を定義し、`null` を「選択無し」として扱う。
  3. 取り込み一覧（`/`）を `grid gap-4 sm:grid-cols-2 lg:grid-cols-3` の 3 列カード表示（12 件/ページの `WithPagination` 付き）に変更し、上部にジャンル絞り込み（`#[Url] $genre`）、各カード下部（リンク外）に即保存のジャンル `<select>` を配置する。取り込みフォームと詳細画面（`/sources/{source}`）でもジャンルを選択・変更できる。
- 却下した案: 別テーブル `genres` を新設する案（現時点では固定 6 種＋選択無しで十分であり、マイグレーションとクエリを単純に保つ）。`metadata` JSONB に入れる案（インデックスを使った絞り込みが煩雑になる）。
- 影響: `database/migrations/2026_12_28_000001_add_genre_to_sources_table.php`、`app/Models/Source.php`、`app/Actions/IngestUrl.php`、`resources/views/pages/⚡home.blade.php`、`resources/views/pages/sources/⚡show.blade.php`、`tests/Feature/SourceGenreTest.php`。

### D-0044: 「AI使用量」メニューと実行時モデル切り替え機能を追加する
- 日付 / 判断者: 2026-12-28 / human（メニュー追加とモデル切り替えの要望）+ agent（実装）
- 文脈: API 呼び出しの回数・トークン数・推定費用・失敗を画面で確認し、要約・関係付け・質問応答・予想で使うテキストモデルを `.env` を書き換えずに切り替えたいという要望があった。
- 決定:
  1. `ai_usage_logs`（追記専用）と `ai_settings`（key-value）テーブルを追加する。
  2. Laravel AI SDK のイベント（`AgentPrompted` / `AgentFailed` / `EmbeddingsGenerated` / `EmbeddingsFailed`）を `AppServiceProvider` で購読し、`AiUsageRecorder` が既存コードに手を入れずに自動記録する。記録失敗は警告ログのみで AI 呼び出しを中断しない。
  3. `AiModelSettings` を介して `SummarizeJob` / `LinkKnowhowsJob` / `AskService` / `ImpactAssessmentService` が DB の `summary_model` を優先参照する（未設定時は `config('ctg.summary_model')`）。埋め込みモデルは次元整合性のため画面では読み取り専用とする。
  4. `/ai-usage` 画面（`auth` 保護）とナビゲーションメニュー「AI使用量」を追加する。推定単価と切り替え候補モデルは `config/ai_usage.php` で管理する。
- 却下した案: 画面から `.env` ファイルを書き換える案（セキュリティ・パース破損・`queue:work` 再起動必須のリスクがある）。各 AI 呼び出し箇所に手動でログコードを書く案（漏れやすい）。
- 影響: `config/ai_usage.php`、`database/migrations/2026_12_28_000002_create_ai_usage_and_settings_tables.php`、`app/Models/{AiUsageLog,AiSetting}.php`、`app/Services/Ai/{AiModelSettings,AiUsageRecorder}.php`、`app/Providers/AppServiceProvider.php`、`app/Services/ContextGraph/{AskService,ImpactAssessmentService}.php`、`app/Jobs/Ingest/{SummarizeJob,LinkKnowhowsJob}.php`、`routes/web.php`、`resources/views/layouts/app.blade.php`、`resources/views/pages/ai-usage/⚡index.blade.php`、`tests/Feature/AiUsageTest.php`。

### D-0045: 要約・ノウハウ・レビューを図表（Mermaid・Markdown 表）およびオンデマンド AI 図解画像で可視化する（prompt_version v12）
- 日付 / 判断者: 2026-12-28 / human（方式 A + B 両方の希望）+ agent（実装）
- 文脈: これまでのノウハウ本文とレビュー画面はプレーンテキストのみで、元資料の図表も抽出時に除外されていたため、構造や対比が一目で分かりにくかった。
- 決定:
  1. **方式 A（Mermaid 図解 ＋ Markdown 表、`prompt_version = v12`）**: `knowhows` に `diagram_mermaid` 列を追加し、`VideoSummarizer` スキーマおよび `video_summarizer.md` / `page_summarizer.md` で Markdown 表・Mermaid 図解の出力に対応する。レイアウト（`layouts/app.blade.php`）で Mermaid v11 ESM を遅延ロードし、`.js-mermaid` と `.md-body pre > code.language-mermaid` を自動描画（エラー時はコードへ安全フォールバック）する。ノウハウ詳細とレビュー画面で Markdown 本文・図解・関係バッジ・確信度/類似度バーを表示する。
  2. **方式 B（オンデマンド AI 図解画像生成）**: `knowhows` に `visual_path`・`visual_generated_at` 列を追加し、`KnowhowVisualService` が `Laravel\Ai\Image::of(...)->landscape()->generate(...)` で生成画像を `local` ディスク（`storage/app/private/knowhow-visuals/`）に保存・`knowhow.generate_visual` を記録する。配信は認証保護付きの `GET /knowhows/{knowhow}/visual` で行い、`ImageGenerated` / `ImageFailed` イベントも `ai_usage_logs`（`feature = 'visual'`）に自動記録する。
- 却下した案: 再分析時に全ノウハウの AI 画像を自動生成する案（API 費用と時間が膨らむため、Mermaid 図解は再分析で自動生成し、AI 画像は必要なノウハウだけボタンで生成するオンデマンド方式にした）。`npm install mermaid` でバンドルする案（バンドルサイズが大きくビルドが重くなるため、図解があるページだけ ESM 動的インポートする方式にした）。
- 影響: `config/ctg.php`（`prompt_version=v12`, `image_provider`, `image_model`）、`database/migrations/2026_12_28_000003_add_visuals_to_knowhows_table.php`、`Knowhow`、`VideoSummarizer`、`resources/prompts/{video,page}_summarizer.md`、`SummarizeJob`、`KnowhowVisualService`、`KnowhowVisualController`、`AiUsageLog`、`AiUsageRecorder`、`AppServiceProvider`、`routes/web.php`、`resources/css/app.css`、`resources/views/components/mermaid-diagram.blade.php`、`resources/views/layouts/app.blade.php`、`resources/views/pages/knowhows/⚡show.blade.php`、`resources/views/pages/⚡review.blade.php`、`tests/Feature/KnowhowVisualTest.php`。

### D-0046: `/okf/import` 画面に出力済み `knowhows/*.okf.md` の一覧と差分チェック・ワンクリック確認導線を追加する
- 日付 / 判断者: 2026-12-28 / human（出力済みファイルのリスト表示と差分確認・反映の要望）+ agent（実装）
- 文脈: これまでの `/okf/import` は 1 ファイルずつアップロードまたは貼り付ける必要があり、`storage/app/private/okf/knowhows/` にあるどのファイルに DB との差分があるかを画面上で一覧できなかった。
- 決定:
  1. `/okf/import` 上部に `OkfExporter::baseDirectory()/knowhows/*.okf.md` を自然順でスキャンし、`OkfImporter::inspectFile()` の結果をもとに「差分有り / 競合・エラー / 差分無し」の件数サマリ・フィルタ切替・一覧テーブルを表示する。
  2. 各行の「確認・反映」ボタンを押すと、`basename` + `realpath` 検証を通した安全なファイル読み込みのうえで、本文欄と「検証・差分プレビュー」「DB へ反映する」フォームを即座に開く。反映完了後は一覧も自動で再スキャンする。
- 却下した案: 一覧から変更理由なしで一括反映するボタンを置く案（D-0039 の「差分確認＋理由 10 字以上必須」の安全原則を崩すため、1 件ずつ確認して理由付き反映する流れを維持した）。
- 影響: `resources/views/pages/okf/⚡import.blade.php`、`tests/Feature/OkfLocalListTest.php`。

### D-0047: 字幕のない YouTube 動画にも Web ページ同様に本文（文字起こし）貼り付け欄を提供する
- 日付 / 判断者: 2026-12-28 / human（字幕なし動画への入力欄要望）+ agent（実装）
- 文脈: `OmO8IKC-85g` のように字幕トラックが存在しない YouTube 動画は `status = failed` / `transcript_kind = none` で停止し、詳細画面にも遷移できず要約できなかった。
- 決定:
  1. `FetchTranscriptJob` で字幕トラックが無い・空の場合は `status = needs_text`（「本文の貼り付け待ち」）で停止する。
  2. `Source::canAcceptPastedText()` と `Source::usesParagraphPositions()` を導入し、字幕なし・貼り付け待ち・貼り付け済みの YouTube 動画（既存の `failed` + `transcript_kind = none` を含む）でも詳細画面リンクと「文字起こし・本文を貼り付ける」欄を表示する。
  3. 貼り付け本文がある YouTube 動画は `IngestPipeline` で `FetchPageJob` → `SegmentAndEmbedJob` へ流し、`transcript_kind = pasted` として段落番号ベースでセグメント化・要約する。字幕取得済み（`manual` / `auto`）の動画は誤上書き防止のため引き続き貼り付け不可とする。
- 却下した案: すべての YouTube 動画で無条件に貼り付けを許可する案（タイムコード付きの字幕を誤って段落番号の貼り付け本文で上書きしてしまうリスクがある）。
- 影響: `app/Models/Source.php`、`app/Actions/PasteSourceText.php`、`app/Jobs/Ingest/{FetchTranscriptJob,SegmentAndEmbedJob,SummarizeJob}.php`、`app/Services/Ingest/IngestPipeline.php`、`resources/views/pages/sources/⚡show.blade.php`、`tests/Feature/WebSourceTest.php`。

### D-0048: アーキテクチャ・マインドマップ（Markdown / HTML）をコードから自動再生成するコマンドとスキルを追加する
- 日付 / 判断者: 2026-12-29 / human（コード更新時にマインドマップを自動更新したい要望）+ agent（実装）
- 文脈: `docs/ctg1_mindmap.md` と `docs/ctg1_mindmap.html` は手動メンテナンスするとコード変更で行番号や新画面・新関数とずれる。
- 決定:
  1. `App\Services\Docs\MindmapGenerator` と Artisan コマンド `ctg:generate-mindmap` を追加し、`routes/web.php`・Livewire ページ・Controller・Action・Job・Service・AI Agent・Artisan コマンド・関連 Blade を静的解析して両ファイルを自動再生成できるようにする。
  2. Antigravity のワークスペーススキル `.agents/skills/update-mindmap/SKILL.md` を配置し、チャットから「マインドマップを更新して」と頼むだけで再生成・検証を実行できるようにする。
- 却下した案: 外部 AST ライブラリを新規依存追加する案（`composer.json` の依存を増やさず、軽量な PHP 静的解析で十分に正確な関数行番号と呼び出し木を抽出できる）。
- 影響: `app/Services/Docs/MindmapGenerator.php`、`app/Console/Commands/GenerateMindmapCommand.php`、`.agents/skills/update-mindmap/SKILL.md`、`docs/ctg1_mindmap.{md,html}`、`tests/Feature/GenerateMindmapCommandTest.php`。

### D-0049: MarketResearch Phase 1 として `market_research` ジャンル・専用抽出観点プロンプト・カテゴリ別鮮度・関係語彙を追加する（prompt_version v13）
- 日付 / 判断者: 2026-12-30 / human（10 件以上の市場候補比較・YouTube と Perplexity/Deep Research チャット中心・Phase 1 先行を承認）+ agent（設計・実装）
- 文脈: ソロプレナーの市場調査において、`ctg_1` の均一要約チャンク・概念ノード・エッジ修正の強みを活かすため、まずは既存テーブル構造を大きく変えずに市場調査データを高品質に蓄積できる土台を整える必要があった。
- 決定:
  1. **`Source::GENRES` に `market_research`（「市場調査」）と `Source::isMarketResearch()` を追加する。**
  2. **`resources/prompts/market_research_addon.md` を新設し、`VideoSummarizer` で `genre === 'market_research'` の場合のみ YouTube / Web / Chat の基本プロンプト末尾に結合する（`prompt_version = v13`）。** 優先 5 カテゴリ（`顧客ペイン`, `競合・代替手段`, `価格・支払意欲`, `市場トレンド・規制`, `獲得チャネル`）、複数市場比較用の `tags`（市場テーマ＋顧客セグメント）、Perplexity / Deep Research チャット貼り付け時の一次情報 vs AI 推測の区別を指示する。
  3. **`config/ctg.php` の `quality.category_stale_days` に市場調査 5 カテゴリの鮮度期限を追加する。** 変化の速い `競合・代替手段`・`価格・支払意欲` は 60 日、`市場トレンド・規制` は 90 日、`獲得チャネル` は 120 日、`顧客ペイン` は 180 日とする。
  4. **ノウハウ間の市場調査向け関係語彙 3 種（`solves_pain`, `competes_with`, `evidences_demand`）を `RelationTypeSeeder`・マイグレーション・`PolicyGate::KNOWHOW_PAIR_RELATIONS` に追加する。** 自動適用（`AUTO_RELATIONS`）には含めず `/review` に回すことで、ソロプレナー自身の市場判断を前例（`is_precedent = true`）として蓄積できるようにする。
- 却下した案: `video_summarizer.md` と `page_summarizer.md` の両方に市場調査指示を直接書き込む案（他ジャンルの動画・記事の抽出精度が偏り、重複管理になる）。最初から `research_themes` テーブルと `/research` 画面まで一括実装する案（まずは Phase 1 で実データを入れながら運用感を掴み、Phase 2 の比較画面設計に活かす）。新関係語彙を自動適用（P-004）に含める案（競合・需要の戦略判断は人間レビューを通して前例化する価値が高い）。
- 影響: `app/Models/Source.php`、`config/ctg.php`（`quality.category_stale_days`, `prompt_version=v13`）、`app/Services/ContextGraph/PolicyGate.php`、`database/seeders/RelationTypeSeeder.php`、`database/migrations/2026_12_30_000001_add_market_research_relation_types.php`、`resources/prompts/market_research_addon.md`、`app/Ai/Agents/VideoSummarizer.php`、`app/Jobs/Ingest/SummarizeJob.php`、`tests/Feature/SourceGenreTest.php`、`tests/Feature/MarketResearchPhase1Test.php`。
- 前例参照: D-0020（ノウハウ間関係語彙）、D-0037（チャット貼り付け）、D-0040（カテゴリ別鮮度）、D-0043（ジャンル分類）。

### D-0050: MarketResearch Phase 2 として `research_themes`・`MarketResearchService`・`/research` 専用画面を実装する（prompt_version v14）
- 日付 / 判断者: 2026-12-31 / human（`market_research_plan.md` Phase 2 を承認、10 件以上の市場候補比較が前提）+ agent（設計・実装）
- 文脈: Phase 1 で市場調査ソースの構造化抽出は整ったが、10 件以上の市場候補を横並びで比較し、どの市場に強いペイン・競合の隙・裏取り不足があるかを一覧・集計して Go/No-Go 判断する専用導線がなかった。
- 決定:
  1. **`research_themes` テーブルと `sources.research_theme_id`（nullable FK）を新設する。** 複数ソース（YouTube / Perplexity・Deep Research チャット等）を市場候補単位にまとめ、ステータス（`exploring / shortlisted / testing / go / dropped`）で管理できるようにする。
  2. **`App\Services\MarketResearch\MarketResearchService` を新設する。** 複数市場候補の横並び比較（根拠スコア 0〜100・ソース内訳・ペイン/競合/価格件数・矛盾数・未検証チャット件数）、テーマ別のペイン強度ランキング（独立ソース数＋裏付けエッジ数＋検証状態）、概念ノード別の競合・代替手段マトリクスを集計する。
  3. **`MarketBriefGenerator`（`resources/prompts/market_brief.md`, `prompt_version = v14`）で 5 項目構成の市場調査ブリーフ（反証・1 週間検証案・`go_signal` 付き）を生成し、`decision_traces`（`action = 'research.brief'`, `subject_type = 'research_theme'`）に追記保存する。** `AppServiceProvider` の MorphMap に `'research_theme' => ResearchTheme::class` を追加する。
  4. **`/research` 画面（`auth` 保護）とナビゲーション「市場調査」を追加する。** 未割当の市場調査ソースのワンクリック紐付け、比較テーブル、ペイン強度・競合マトリクス、ブリーフ生成と履歴閲覧を一画面で完結させる。
- 却下した案: タグ文字列のみで 10 件以上の市場候補をグルーピングする案（表記ゆれやステータス管理・最新ブリーフ履歴の紐付けが煩雑になる）。ブリーフを別テーブルに保存する案（既存の `decision_traces` 追記専用原則 D-0002 と統一した方が監査・履歴管理が一貫する）。
- 影響: `database/migrations/2026_12_31_000001_create_research_themes_table.php`、`app/Models/ResearchTheme.php`、`app/Models/Source.php`、`app/Providers/AppServiceProvider.php`、`app/Services/MarketResearch/MarketResearchService.php`、`app/Ai/Agents/MarketBriefGenerator.php`、`resources/prompts/market_brief.md`、`config/ctg.php`（`prompt_version=v14`）、`routes/web.php`、`resources/views/layouts/app.blade.php`、`resources/views/pages/⚡research.blade.php`、`tests/Feature/MarketResearchPhase2Test.php`。
- 前例参照: D-0002（追記のみ）、D-0040（品質・鮮度シグナル）、D-0042（履歴復元）、D-0049（MarketResearch Phase 1）。
