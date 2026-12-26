# プロダクトのコンテキストグラフ 解説

> この文書は `contextGraph.md` §2 の図「プロダクトのコンテキストグラフ（PostgreSQL + pgvector）」を、テーブル・列・処理の流れに対応させて詳しく説明するものです。
> **仕様の正本は `contextGraph.md`** です。この文書と食い違う場合は `contextGraph.md` を優先し、この文書を直してください。
> 書いた時点（2026-12-20）では Phase 5（スキーマ）は未着手です。以下のテーブル名・列名は設計上のものです。

---

## 0. 対象の図

```
┌──────────────── プロダクトのコンテキストグラフ（PostgreSQL + pgvector）────────────────┐
│  [source]──has──▶[segment]            [knowhow]◀─extracted_from─[source]             │
│     │                                   │  ▲  ╲                                         │
│     └──summarized_as──▶[summary]        │  │   ╲─mentions──▶[concept]──related_to──▶[concept]
│                                         │  └──supports / contradicts / extends / duplicate_of──[knowhow]
│        すべてのエッジ ──decided_by──▶ [decision_trace] ◀──precedent_of── [decision_trace(human)]
└────────────────────────────────────────────────────────────────────────────────────────┘
```

この 1 枚の図は、次の 3 つの層を重ねたものです。

| 層 | 答える問い | 図の中の要素 | テーブル |
|---|---|---|---|
| 事実レイヤ（What） | 何があったか | `[source]` `[segment]` `[summary]` `[knowhow]` `[concept]` | `sources`, `transcript_segments`, `summaries`, `knowhows`, `concepts` |
| グラフレイヤ（関係） | 何と何がどう関係するか | `extracted_from` `summarized_as` `mentions` `related_to` `supports` など | `graph_edges`, `relation_types` |
| 判断レイヤ（Why） | なぜその関係を作った（作らなかった）か | `decided_by` `[decision_trace]` `precedent_of` `[decision_trace(human)]` | `decision_traces` |

普通のナレッジベースは上 2 層（事実と関係）だけを持ちます。ctg_1 は 3 層目の「判断の痕跡」を持つことで、**エッジ 1 本ごとに「誰が・何を根拠に・どのポリシーで決めたか」を辿れる**ようにし、さらに人間が直した判断を次の AI の判断に**前例**として渡します。これがコンテキストグラフと呼ぶ理由です（`contextGraph.md` §1）。

---

## 1. 図の矢印は 3 種類ある

図の矢印は見た目は同じですが、データベース上の実体は 3 種類に分かれます。実装やクエリを書くときに混同しないでください。

| 種類 | 図の矢印 | 実体 | 理由 |
|---|---|---|---|
| ① 外部キー（所有関係） | `has`（source → segment） | `transcript_segments.source_id` | 1 対多で、動画が消えればセグメントも消える（cascade）。関係について判断する余地がないため、エッジにしない |
| ② グラフのエッジ | `extracted_from` `summarized_as` `mentions` `related_to` `supports` `contradicts` `extends` `duplicate_of` | `graph_edges` の 1 行。種類は `relation_types.key` | 探索（再帰 CTE）の対象。AI または人間の判断で作られ、取り消される（`retracted`）ことがある |
| ③ 判断への参照 | `decided_by`、`precedent_of` | `graph_edges.decision_trace_id`、`decision_traces.parent_trace_id` と `is_precedent`、`decision_traces.inputs` 内の前例 ID | エッジではなく「エッジ（や判断）の出自」を指す。`relation_types` の語彙には含まれない |

`has` は `relation_types` に入っていません。`decided_by` と `precedent_of` も同様に語彙ではなく、列で表します。

---

## 2. ノード（事実レイヤ）

### 2.1 `[source]` — 取り込んだ出典（`sources`）

- `kind` で種類を分けます: `youtube`（動画）、`web`（Web ページ）、`chat`（LLM とのチャット）。Web ページは本文を取得し、チャットと読めないページは人間が本文を貼り付けます（P-011、D-0037）。以下の `video_id` と字幕の説明は動画の場合です。

- 1 本の YouTube 動画 = 1 行。`video_id` が一意キーで、`url` は `https://www.youtube.com/watch?v={video_id}` に正規化して保存します（`watch?v=` / `youtu.be` / `shorts` / `embed` / `live` の形を吸収）。
- `status` は取り込みパイプラインの進行を表します: `queued → fetching → segmenting → ready`（未分析）で取り込みが終わり、「分析する」を押すと `queued → summarizing → linking → done` と進みます（失敗時 `failed`、要確認時 `needs_review`）。
- `transcript_kind` は採用した字幕の種類（`manual` / `auto` / `asr` / `none`）、`language` は採用した言語です。どれを選んだかの理由は `transcript.select_track` の trace に残ります（ポリシー P-001）。
- 同じ `video_id` の再取り込みは明示指定したときだけ行います（P-008）。

グラフ上の役割: **出典**です。ノウハウや要約がどの動画から来たかを示す起点で、`extracted_from` と `summarized_as` の端点になります。

### 2.2 `[segment]` — 字幕のチャンク（`transcript_segments`）

- 字幕を 400〜700 トークン（日本語で 800〜1,400 字）ごとに区切ったもの。前後 1 文を重ねます（§4.3）。
- `start_sec` / `end_sec` を持ち、元動画の該当箇所へ `https://www.youtube.com/watch?v={video_id}&t={floor(start_sec)}s` でリンクできます。
- `embedding vector(1536)` に HNSW（cosine）インデックスを張り、質問応答で意味検索します。

グラフ上の役割: **根拠**です。ノウハウの `evidence`（`[{segment_id, start_sec, end_sec, quote_short}]`）やエッジの `evidence` がセグメントを指します。セグメント自体は `graph_edges` の端点にはならず（morph map の対象は `source, summary, knowhow, concept`）、根拠として JSON から参照されます。字幕の全文は UI に出さず、時刻リンクで元動画へ誘導します（P-007）。

### 2.3 `[summary]` — 要約（`summaries`）

- `tldr`（1〜2 文）、`body_md`（日本語 Markdown）、`key_points`（`[{text, start_sec}]`）。
- バージョン管理されます。`(source_id, version)` が一意で、現在の版は `is_current = true`。再取り込みや `prompt_version` の変更で版が上がります。
- `model` と `prompt_version` を持ち、どのモデル・どのプロンプトで作ったかが分かります。

### 2.4 `[knowhow]` — 再利用できる知見（`knowhows`）= グラフの主役

- 動画から抽出した「他の文脈でも使える知見」。1 動画あたり 3〜15 件（§4.4）。
- `title`（命令形・名詞句）、`body`（何を・いつ・なぜ・どうやって）、`category`、`tags`、`evidence`、`confidence`（抽出時の自己評価 0〜1）。
- `status`: `active`（通常）/ `merged`（他のノウハウに統合済み。`merged_into_id` が統合先）/ `rejected` / `needs_review`。
- `embedding` を持ち、関係付けの候補検索（類似度 0.75 以上、上位 8 件）と質問応答に使います。

グラフ上の役割: **ハブ**です。図でも `[knowhow]` に最も多くの矢印が集まっています。動画をまたいだ知見どうしの関係（補強・矛盾・発展・重複）がこのグラフの価値の中心です。

### 2.5 `[concept]` — 概念・ツール・人物など（`concepts`）

- `kind`: `concept, tool, person, organization, method`。
- `normalized_name` が一意キーです（小文字化・空白の正規化・表記ゆれの吸収をした後の名前）。「Laravel」「laravel」「ララベル」を同じ概念にまとめるかどうかは判断なので、`concept.resolve` の trace を残します。
- `aliases` に別名を保持します。

グラフ上の役割: **索引・橋渡し**です。直接は似ていない 2 つのノウハウでも、同じ概念に言及していれば `knowhow → concept ← knowhow` の 2 ホップでつながります。

---

## 3. エッジ（グラフレイヤ）

### 3.1 `graph_edges` の構造

| 列 | 意味 |
|---|---|
| `from_type, from_id` / `to_type, to_id` | 端点（ポリモーフィック。型名は `Relation::enforceMorphMap` で `source / summary / knowhow / concept` に固定） |
| `relation` | 関係の種類（`relation_types.key` への外部キー） |
| `weight` | 0〜1。類似度または判定の確信度 |
| `evidence` | 根拠のセグメント ID・時刻など |
| `decision_trace_id` | **このエッジを作った判断**（図の `decided_by`） |
| `status` | `active` / `retracted`（取り消し。行は消さない） |

一意制約は `(from_type, from_id, to_type, to_id, relation)` です。**無向の関係（`contradicts`, `related_to`）は `from_id < to_id` に正規化して 1 本だけ保存**します（`EdgeWriter` の責務）。A→B と B→A が両方できて件数が二重になるのを防ぐためです。

### 3.2 図に出てくる関係

| 図の矢印 | key | 日本語 | 向き | 端点 | 誰が作るか | 自動適用 |
|---|---|---|---|---|---|---|
| `[source]──summarized_as──▶[summary]` | `summarized_as` | 要約 | 有向 | source → summary | `SummarizeJob`（`summary.generate`） | する |
| `[knowhow]◀─extracted_from─[source]` | `extracted_from` | 抽出元 | 有向 | **knowhow → source** | `SummarizeJob`（`knowhow.extract`） | する |
| `[knowhow]─mentions──▶[concept]` | `mentions` | 言及 | 有向 | knowhow/source → concept | `SummarizeJob`（`knowhow_concepts` の出力） | する |
| `[concept]──related_to──▶[concept]` | `related_to` | 関連 | **無向** | concept ↔ concept | 概念の解決・関係付け | する |
| `supports` | `supports` | 補強する | 有向 | knowhow → knowhow | `KnowhowLinker`（`knowhow.link`） | 確信度 ≥ 0.80 なら（P-004） |
| `extends` | `extends` | 発展させる | 有向 | knowhow → knowhow | 同上 | 確信度 ≥ 0.80 なら（P-004） |
| `contradicts` | `contradicts` | 矛盾する | **無向** | knowhow ↔ knowhow | 同上 | **しない。必ずレビュー**（P-003） |
| `duplicate_of` | `duplicate_of` | 重複 | 有向 | knowhow → knowhow（**統合先**） | 同上（`knowhow.merge_proposal`） | **しない。レビュー**（P-002）。再取り込み前後の同じ動画の重複だけは条件付きで自動統合（P-010） |

注意点:

- 図では `[knowhow]◀─extracted_from─[source]` と矢印が source から knowhow へ向いて見えますが、語彙の定義（§3.2）では **`from = knowhow, to = source`**（「このノウハウの抽出元はこの動画」）です。保存時の向きは語彙の定義に従ってください。
- `mentions` は図では knowhow からだけ出ていますが、語彙上は source → concept も許されます。
- 図に描かれていない `core` 語彙もあります: `prerequisite_of`（knowhow/concept → knowhow、前提となる）と `example_of`（knowhow → concept、具体例である）。どちらも P-004 の自動適用の対象です。
- 図の `[knowhow]` の下から出る `└──supports / contradicts / extends / duplicate_of──[knowhow]` は「ノウハウどうしの関係」をまとめて描いたもので、相手は別の動画のノウハウにも、**同じ動画**のノウハウにもなります（当初は同じ動画を候補から除外していましたが、D-0027 で同じ動画も候補に含めるよう変えました。§4.5）。

### 3.3 育つスキーマ（`relation_types`）

関係の語彙は固定ではありません。

| status | 意味 |
|---|---|
| `core` | Seeder で投入した初期語彙（上の表の 10 種） |
| `proposed` | AI が既存の語彙で表せない関係を見つけ、`other:<名前>` として提案したもの |
| `accepted` | 人間が `/relations` 画面で採用したもの。以後、通常の語彙として使える |
| `rejected` | 人間が却下したもの |

AI が `other:<名前>` を返したときは、`relation_types` に `proposed` で登録し（`relation.propose` の trace、`proposed_by_trace_id` に紐付け）、**エッジはまだ作らずにレビューへ回します**（§4.5 手順 6）。使われ方からスキーマを見つける（emergent schema）ための仕組みです。

---

## 4. 判断の痕跡（判断レイヤ）

### 4.1 `すべてのエッジ ──decided_by──▶ [decision_trace]`

`graph_edges.decision_trace_id` が、そのエッジを作った判断を指します。エッジを見れば、次のことが分かります。

- **誰が**: `actor_type`（`agent / job / human / system`）と `actor_id`（エージェントのクラス名、ジョブ名、ユーザー ID）
- **何を見て**: `inputs`（候補の ID と類似度、参照したセグメント、**参照した前例の ID**）
- **どのルールで**: `policy_ids`（例: `["P-004"]`）
- **なぜ**: `rationale`（日本語で 200〜600 字目安）
- **どうなったか**: `outcome`（`applied / skipped / needs_review / approved / rejected / overridden`）、`confidence`
- **どのモデルで**: `model`, `prompt_version`

「すべてのエッジ」と書いてあるとおり、自動で作られた `extracted_from` や `mentions` も含めて、エッジは必ず判断に紐付けます。また、**エッジを作らなかった判断**（`none` と判定した、レビュー待ちにした）も trace は 1 件書きます。「つながっていない」ことにも理由が残ります。

trace を書く場所は `App\Services\ContextGraph\DecisionRecorder` に限定します（唯一の書き込み口）。

### 4.2 `[decision_trace]` は追記のみ

`decision_traces` は **更新も削除もしません**（モデルの `updating` / `deleting` イベントで例外を投げる）。判断を訂正するときは、新しい trace を `parent_trace_id` 付きで追加します。これにより、

- 「AI は最初こう判断し、人間がこう直した」という履歴がそのまま残る
- 監査のときに、ある時点での判断を再現できる

ようになります（D-0002）。

記録する `action` の一覧は `contextGraph.md` §3.3 にあります。図の範囲に関わるものは次のとおりです。

| action | 図のどこに対応するか |
|---|---|
| `summary.generate` | `summarized_as` エッジ |
| `knowhow.extract` | `extracted_from`、`mentions` エッジ（件数・除外したものの傾向を rationale に残す） |
| `concept.resolve` | `[concept]` の同一視（表記ゆれの統合） |
| `knowhow.link` | `supports / contradicts / extends` エッジ |
| `knowhow.merge_proposal` | `duplicate_of` エッジ |
| `relation.propose` | `relation_types` への `proposed` 登録 |
| `review.approve / review.reject / review.edit` | `[decision_trace(human)]` |

### 4.3 `[decision_trace] ◀──precedent_of── [decision_trace(human)]`

AI の判断が `needs_review` になると、`/review` 画面に出ます。人間は **承認 / 却下 / 関係を変更して承認** のいずれかを選び、**理由を 20 字以上で必ず入力**します（§4.6）。その裁定は新しい trace になります。

| 列 | 値 |
|---|---|
| `action` | `review.approve` / `review.reject` / `review.edit` |
| `actor_type` | `human` |
| `parent_trace_id` | 元の AI の trace の ID（図の矢印の向き: human → 元の判断） |
| `is_precedent` | `true`（人間の裁定は既定で前例） |
| `rationale` | 人間が入力した理由 |
| `embedding` | rationale と対象の要約から作った埋め込み（類似した前例の検索用） |

図の `precedent_of` は、この **「人間の裁定が、元の AI 判断に対する前例になる」** 関係を表します。そして前例は、それ以降の **別の** AI 判断の入力にもなります。

1. `LinkKnowhowsJob` が新しいノウハウ `k` について判定するとき、`decision_traces` から `action in (knowhow.link, review.*)` かつ `is_precedent = true` の trace を、`k` と候補の埋め込みで類似検索して上位 5 件取り出します（§4.5 手順 2）。
2. 前例を次の書式でプロンプトに入れます（§6、予算 3k トークン）。
   ```
   [前例 #123] 2026-12-20 人間が「却下」: AIは duplicate_of と判断(0.91)。
   理由: 「同じテーマだが、片方は小規模チーム向け、もう片方は大規模組織向けで手順が異なるため別物として扱う」
   ```
3. AI は判定結果に `used_precedent_ids` を返し、新しい trace の `inputs` に記録されます。
4. 前例と AI の結論が食い違う場合は、確信度にかかわらずレビューへ回します（P-005）。

つまり、**人間の修正 → 前例 → 次の AI 判断の入力 → その判断がまたレビューされる** というループで、グラフの判断の質が上がっていきます。人間の修正は、このシステムで最も価値の高いデータです（§1 原則 3）。

---

## 5. グラフが育つ流れ（具体例）

動画 A、動画 B の順に取り込む場合の例です。

### 動画 A を取り込む

| 手順 | ジョブ / エージェント | グラフに起きること | trace |
|---|---|---|---|
| 1 | URL 受付 | `sources` に A（`status=queued`） | `ingest.accept` |
| 2 | `FetchTranscriptJob` | A の字幕トラックを選ぶ（手動 ja を優先） | `transcript.select_track` |
| 3 | `SegmentAndEmbedJob` | `transcript_segments` を作り埋め込む（`has` = 外部キー） | — |
| | 「分析する」を押す | `status=ready`（未分析）から分析を始める | `analysis.accept` |
| 4 | `SummarizeJob`（`VideoSummarizer`） | `summaries` 1 件、`knowhows` K1〜K5、`concepts` C1〜C3。エッジ `A→Summary(summarized_as)`、`K1..K5→A(extracted_from)`、`K1→C1(mentions)` など | `summary.generate`、`knowhow.extract`（各エッジの `decision_trace_id` がこれを指す） |
| 5 | `LinkKnowhowsJob` | 候補が無い（他の動画が無い）ので、ノウハウ間のエッジは作られない | — |
| 6 | | `status=done` | |

### 動画 B を取り込む

手順 1〜4 は同じで、ノウハウ K6〜K9 ができます。手順 5 で動画をまたいだ関係ができます。

| 新ノウハウ | 候補（類似度） | AI の判定 | 適用ポリシー | 結果 |
|---|---|---|---|---|
| K6 | K2（0.83） | `supports`、確信度 0.86 | P-004（0.86 ≥ 0.80） | エッジ `K6→K2(supports)` を作成。trace `outcome=applied` |
| K7 | K3（0.92） | `duplicate_of`、確信度 0.91 | P-002（重複は自動適用しない） | エッジは作らない。trace `outcome=needs_review` |
| K8 | K1（0.78） | `contradicts`、確信度 0.84 | P-003（矛盾は自動適用しない） | エッジは作らない。trace `outcome=needs_review` |
| K9 | K4（0.76） | `other:前提条件が異なる` | §4.5 手順 6 | `relation_types` に `proposed` で登録（`relation.propose`）。レビューへ |

### 人間がレビューする

- K7 の重複判定を**却下**: 「同じテーマだが対象規模が違う」と理由を書く。→ `review.reject` の trace（`parent_trace_id` = K7 の AI 判断、`is_precedent=true`）。エッジは作られない。
  → 以後、似た「規模違い」のペアが来たとき、この裁定が前例としてプロンプトに入る。
- K8 の矛盾判定を**承認**: → `review.approve` の trace と、エッジ `K1↔K8(contradicts)`（無向なので `from_id < to_id` に正規化し、`K1→K8` で保存）。エッジの `decision_trace_id` は人間の trace を指す。
- もし重複を**承認**した場合は、統合元を `status=merged, merged_into_id=統合先` にし、統合元についていたエッジを統合先へ付け替えます。付け替え自体も trace に残します（§4.6）。

---

## 6. このグラフの使い方

### 6.1 画面

| 画面 | グラフのどこを使うか |
|---|---|
| `/sources/{source}` | source から出る `summarized_as`・`extracted_from`、ノウハウの関連エッジ。「なぜ？」で `decided_by` の trace を表示 |
| `/knowhows/{knowhow}` | 1〜2 ホップの近傍、根拠（segment への時刻リンク）、関連する判断履歴 |
| `/review` | `outcome=needs_review` の trace と、参照した前例 |
| `/relations` | `relation_types.status=proposed` の語彙 |
| `/ask` | 下記 6.3 |

### 6.2 探索（再帰 CTE）

グラフ専用 DB は使わず、PostgreSQL の再帰 CTE で辿ります（D-0001）。`contextGraph.md` §7 の SQL は、あるノウハウから `status='active'` のエッジを**向きを問わず** 2 ホップまで辿り、循環を除外します。実装は `App\Services\ContextGraph\GraphQuery` にまとめます。

よく使う問い合わせの例（考え方を示すもので、実装時は §7 と実際のスキーマに合わせてください）:

```sql
-- あるエッジは誰が、なぜ作ったか
SELECT e.relation, t.actor_type, t.actor_id, t.policy_ids, t.rationale, t.confidence
FROM graph_edges e
JOIN decision_traces t ON t.id = e.decision_trace_id
WHERE e.id = :edge_id;

-- AI の判断と、それに対する人間の裁定（前例）
SELECT ai.id AS ai_trace, ai.rationale AS ai_reason, ai.confidence,
       h.action AS human_action, h.rationale AS human_reason
FROM decision_traces ai
JOIN decision_traces h ON h.parent_trace_id = ai.id AND h.actor_type = 'human'
WHERE ai.action = 'knowhow.link';
```

### 6.3 質問応答（`/ask`）での使い方

1. 質問を埋め込み、`knowhows` と `transcript_segments` を意味検索する。
2. 上位のノウハウから 1〜2 ホップ展開する。**`contradicts` は必ず含める**（反対の意見を落とさないため）。
3. 関連する人間の裁定（前例）があれば「注意事項」として含める。
4. 回答には根拠 ID と動画の時刻リンクを必ず付ける。根拠が無ければ「保存済みのノウハウからは答えられない」と答える。
5. 使った根拠 ID を `answer.generate` の trace に記録する。質問応答自体も判断として残ります。

---

## 7. 設計上の決まりごと（まとめ）

| 決まりごと | 理由 | 出典 |
|---|---|---|
| グラフ DB を別に立てず、PostgreSQL + pgvector に一本化 | ベクトル検索とグラフ探索を 1 つのクエリで結合でき、運用対象が増えない | D-0001 |
| 事実（What）と判断（Why）を別テーブルに分け、エッジから判断へ辿れるようにする | 「なぜそうなっているか」を後から説明できるようにする | §1 原則 1 |
| 判断はその場で記録する（後からログを集計しない） | 判断に使った文脈（候補・類似度・前例）はその瞬間にしか分からない | §1 原則 2 |
| `decision_traces` は追記のみ | 履歴と監査可能性を保つ | D-0002 |
| 重複・矛盾は自動適用しない（再取り込み前後の重複は、人間の判断が付いていなければ自動で統合） | 誤った統合はデータを壊し、元に戻しにくい。再取り込みの重複は仕組み上必ず生じ、人間の裁定が定型文になるだけだから | D-0003、P-002、P-003、P-010、D-0031 |
| 人間の裁定には理由を必須にし、前例として再利用する | 人間の修正が最も価値の高いデータだから | §1 原則 3、§4.6 |
| 無向エッジは `from_id < to_id` に正規化 | 同じ関係の二重登録を防ぐ | §3.2 |
| 関係の語彙は `proposed` → 人間の採用で増やす | 実際の使われ方からスキーマを見つける | §1 原則 5 |
| 埋め込みは Gemini（gemini-embedding-2）、1536 次元 | pgvector の HNSW の上限（2000 次元）以内にするため | D-0014 |

---

## 付録: 図の要素とテーブル・列の対応表

| 図の要素 | テーブル / 列 |
|---|---|
| `[source]` | `sources` |
| `[segment]` | `transcript_segments` |
| `[summary]` | `summaries` |
| `[knowhow]` | `knowhows` |
| `[concept]` | `concepts` |
| `has` | `transcript_segments.source_id`（外部キー。エッジではない） |
| `summarized_as` / `extracted_from` / `mentions` / `related_to` / `supports` / `contradicts` / `extends` / `duplicate_of` | `graph_edges.relation`（語彙は `relation_types`） |
| `decided_by` | `graph_edges.decision_trace_id` |
| `[decision_trace]` | `decision_traces`（`actor_type` が agent / job / system） |
| `[decision_trace(human)]` | `decision_traces`（`actor_type=human, is_precedent=true`） |
| `precedent_of` | `decision_traces.parent_trace_id`（裁定 → 元の判断）と、後続の判断の `inputs` に入る前例 ID |
