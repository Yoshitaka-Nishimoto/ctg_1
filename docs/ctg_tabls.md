# `ctg_1` データベース テーブル定義書

- **DBMS**: PostgreSQL 18 + `pgvector` 拡張（`vector(1536)`・HNSW コサイン類似度インデックス）
- **データベース名**: `ctg_1`（スキーマ: `public`）
- **対象**: 全 24 テーブル（アプリ固有 12 / 認証 4 / フレームワーク基盤 8）
- **関連図**: [ctg_er_diagram.md](ctg_er_diagram.md)（ER 図・外部キー一覧）

---

## テーブル一覧

### A. アプリ固有（コンテキストグラフ・評価・AI 運用）
| テーブル名 | レイヤ | 概要 |
|---|---|---|
| [`sources`](#1-sources) | 事実 | 取り込んだ YouTube 動画・Web ページ・LLM チャット |
| [`transcript_segments`](#2-transcript_segments) | 事実 | 字幕または本文を時間／段落で分割したチャンク＋埋め込み |
| [`summaries`](#3-summaries) | 事実 | 出典の版管理付き要約（`is_current` は出典ごとに最大 1 件） |
| [`knowhows`](#4-knowhows) | 事実 | 抽出された再利用可能なノウハウ（品質・鮮度・図解・埋め込み付き） |
| [`concepts`](#5-concepts) | 事実 | 抽出された概念・ツール・人物・組織・手法 |
| [`relation_types`](#6-relation_types) | 関係 | ノード間関係の語彙定義（`core` / `accepted` / `proposed` / `rejected`） |
| [`graph_edges`](#7-graph_edges) | 関係 | ポリモーフィックな有向／無向グラフエッジ |
| [`decision_traces`](#8-decision_traces) | 判断 | AI・ジョブ・人間の全判断履歴（**追記専用・更新/削除禁止**） |
| [`assessments`](#9-assessments) | 予想 | 費用・リスク・利益の予想（レビュー項目または出典単位） |
| [`assessment_outcomes`](#10-assessment_outcomes) | 学習 | 予想に対する実行結果・乖離・教訓（次回予想へ注入） |
| [`ai_usage_logs`](#11-ai_usage_logs) | AI 運用 | Laravel AI SDK 呼び出しのトークン・推定費用・成否ログ |
| [`ai_settings`](#12-ai_settings) | AI 運用 | 画面から切り替えたテキストモデル等の実行時設定 |

### B. 認証・ユーザー管理
| テーブル名 | 概要 |
|---|---|
| [`users`](#13-users) | ログインユーザー（Fortify 2FA 列含む） |
| [`passkeys`](#14-passkeys) | WebAuthn パスキー資格情報 |
| [`password_reset_tokens`](#15-password_reset_tokens) | パスワード再設定トークン |
| [`sessions`](#16-sessions) | DB セッションストア |

### C. フレームワーク・基盤
| テーブル名 | 概要 |
|---|---|
| [`agent_conversations`](#17-agent_conversations) | Laravel AI SDK 会話ヘッダ |
| [`agent_conversation_messages`](#18-agent_conversation_messages) | Laravel AI SDK 会話メッセージ |
| [`jobs`](#19-jobs) | キュー待機中ジョブ |
| [`job_batches`](#20-job_batches) | Laravel ジョブバッチ管理 |
| [`failed_jobs`](#21-failed_jobs) | 失敗ジョブ記録 |
| [`cache` / `cache_locks` / `migrations`](#22-cache--cache_locks--migrations) | キャッシュ・ロック・マイグレーション履歴 |

---

## A. アプリ固有テーブル詳細

### 1. `sources`
取り込んだ出典（YouTube 動画・Web ページ・LLM チャット）を管理する。

| カラム名 | 型 | NULL | デフォルト | キー / 制約 | 説明 |
|---|---|---|---|---|---|
| `id` | `bigint` | NO | sequence | PK | 出典 ID |
| `url` | `text` | NO | — | UNIQUE | 正規化済み URL |
| `video_id` | `varchar(32)` | YES | — | UNIQUE | YouTube 動画 ID（Web / Chat は `NULL`） |
| `kind` | `varchar(16)` | NO | `'youtube'` | INDEX | 種別（`youtube` / `web` / `chat`） |
| `genre` | `varchar(32)` | YES | — | INDEX | ジャンル（`ai` / `video` / `investment` / `health` / `food` / `table_tennis` / `other`、`NULL` は選択無し） |
| `title` | `text` | YES | — | — | タイトル |
| `channel` | `text` | YES | — | — | チャンネル名 / サイト名 / チャットサービス名 |
| `channel_id` | `text` | YES | — | — | YouTube チャンネル ID |
| `published_at` | `timestamptz` | YES | — | — | 公開日時 |
| `duration_sec` | `integer` | YES | — | — | 動画の尺（秒） |
| `language` | `varchar(16)` | YES | — | — | 取得した字幕の言語コード（例: `ja`, `en`） |
| `transcript_kind` | `varchar(16)` | YES | — | — | 取得方式（`manual` / `auto` / `asr` / `none` / `page` / `pasted`） |
| `pasted_text` | `text` | YES | — | — | 人間が貼り付けた本文・文字起こし |
| `status` | `varchar(24)` | NO | `'queued'` | INDEX | 処理状態（`queued` / `fetching` / `segmenting` / `ready` / `summarizing` / `linking` / `done` / `failed` / `needs_review` / `needs_text`） |
| `error` | `text` | YES | — | — | エラー・停止メッセージ |
| `metadata` | `jsonb` | NO | `'{}'` | — | 説明文・タグ・チャプター・`image_url`（`og:image`）等の付帯情報 |
| `submitted_by` | `bigint` | YES | — | FK → `users.id` (`SET NULL`) | 取り込みを実行したユーザー ID |
| `created_at` | `timestamp` | YES | — | — | 作成日時 |
| `updated_at` | `timestamp` | YES | — | — | 更新日時 |

---

### 2. `transcript_segments`
字幕または本文を時間／段落単位でチャンク化し、意味検索用の埋め込みを保持する。

| カラム名 | 型 | NULL | デフォルト | キー / 制約 | 説明 |
|---|---|---|---|---|---|
| `id` | `bigint` | NO | sequence | PK | セグメント ID |
| `source_id` | `bigint` | NO | — | FK → `sources.id` (`CASCADE`), UNIQUE(`source_id`,`seq`) | 所属出典 ID |
| `seq` | `integer` | NO | — | UNIQUE(`source_id`,`seq`) | 出典内の連番（0 始まり） |
| `start_sec` | `numeric` | NO | — | — | 開始位置（動画は秒、Web/チャット/貼り付け本文は段落番号） |
| `end_sec` | `numeric` | NO | — | — | 終了位置（秒または段落番号） |
| `text` | `text` | NO | — | — | チャンク本文 |
| `token_estimate` | `integer` | NO | `0` | — | 推定トークン数 |
| `embedding` | `vector(1536)` | YES | — | HNSW (`vector_cosine_ops`) | セグメント本文の埋め込みベクトル |
| `created_at` | `timestamp` | YES | — | — | 作成日時 |
| `updated_at` | `timestamp` | YES | — | — | 更新日時 |

---

### 3. `summaries`
出典の要約（再分析のたびに `version` を増やして履歴保持）。

| カラム名 | 型 | NULL | デフォルト | キー / 制約 | 説明 |
|---|---|---|---|---|---|
| `id` | `bigint` | NO | sequence | PK | 要約 ID |
| `source_id` | `bigint` | NO | — | FK → `sources.id` (`CASCADE`), UNIQUE(`source_id`,`version`) | 対象出典 ID |
| `version` | `integer` | NO | — | UNIQUE(`source_id`,`version`) | 要約の版番号（1, 2, ...） |
| `tldr` | `text` | NO | — | — | 1〜2 文の短い要約 |
| `body_md` | `text` | NO | — | — | Markdown 本文（見出し・箇条書き・表・Mermaid 図解対応） |
| `key_points` | `jsonb` | NO | `'[]'` | — | 重要な論点配列（`[{text, start_sec}]`） |
| `model` | `varchar(100)` | YES | — | — | 生成に使用した AI モデル名 |
| `prompt_version` | `varchar(32)` | YES | — | — | 使用したプロンプト版（例: `v12`） |
| `is_current` | `boolean` | NO | `false` | 部分 UNIQUE(`source_id`) WHERE `is_current` | 現行版フラグ（出典ごとに最大 1 件のみ `true`） |
| `created_at` | `timestamp` | YES | — | — | 作成日時 |
| `updated_at` | `timestamp` | YES | — | — | 更新日時 |

---

### 4. `knowhows`
出典から抽出した再利用可能なノウハウ（コンテキストグラフの主ノード）。

| カラム名 | 型 | NULL | デフォルト | キー / 制約 | 説明 |
|---|---|---|---|---|---|
| `id` | `bigint` | NO | sequence | PK | ノウハウ ID |
| `source_id` | `bigint` | NO | — | FK → `sources.id` | 抽出元の出典 ID |
| `title` | `varchar(200)` | NO | — | — | ノウハウのタイトル |
| `body` | `text` | NO | — | — | ノウハウの説明本文（Markdown 箇条書き・表対応） |
| `diagram_mermaid` | `text` | YES | — | — | 構造・フローを図解する Mermaid コード（D-0045） |
| `visual_path` | `varchar(255)` | YES | — | — | オンデマンド生成した AI 図解画像の `local` ディスクパス（D-0045） |
| `visual_generated_at` | `timestamptz` | YES | — | — | AI 図解画像の生成日時 |
| `category` | `varchar(64)` | NO | — | INDEX | カテゴリ（設計・運用・AI活用・ツール・ビジネス・学習法 等） |
| `tags` | `jsonb` | NO | `'[]'` | — | タグ文字列の配列 |
| `evidence` | `jsonb` | NO | `'[]'` | — | 根拠配列（`[{segment_id, start_sec, end_sec, quote_short}]`、P-007） |
| `confidence` | `real` | YES | — | — | AI 抽出時の確信度（0.0〜1.0） |
| `status` | `varchar(16)` | NO | `'active'` | INDEX | 状態（`active` / `merged` / `rejected` / `needs_review`） |
| `merged_into_id` | `bigint` | YES | — | FK → `knowhows.id` (`SET NULL`) | 重複統合先のノウハウ ID（`status = 'merged'` 時） |
| `embedding` | `vector(1536)` | YES | — | HNSW (`vector_cosine_ops`) | タイトル＋本文の埋め込みベクトル |
| `verified_at` | `timestamptz` | YES | — | INDEX | 人間が検証済みにした日時（`NULL` は未検証、D-0040） |
| `verified_by` | `bigint` | YES | — | FK → `users.id` (`SET NULL`) | 検証したユーザー ID |
| `stale_after` | `date` | YES | — | INDEX | 鮮度期限日（`NULL` 時はカテゴリ既定日数で算出） |
| `created_at` | `timestamp` | YES | — | — | 作成日時 |
| `updated_at` | `timestamp` | YES | — | — | 更新日時 |

---

### 5. `concepts`
ノウハウや出典に登場する重要な概念・ツール・人物・組織・手法。

| カラム名 | 型 | NULL | デフォルト | キー / 制約 | 説明 |
|---|---|---|---|---|---|
| `id` | `bigint` | NO | sequence | PK | 概念 ID |
| `name` | `varchar(200)` | NO | — | — | 表示名（例: `PostgreSQL`, `OKF`） |
| `normalized_name` | `varchar(200)` | NO | — | UNIQUE | NFKC 正規化済みキー（表記揺れ防止） |
| `kind` | `varchar(32)` | NO | `'concept'` | — | 種別（`concept` / `tool` / `person` / `organization` / `method`） |
| `description` | `text` | YES | — | — | 日本語の 1 文説明 |
| `aliases` | `jsonb` | NO | `'[]'` | — | 別名・表記揺れリスト |
| `embedding` | `vector(1536)` | YES | — | HNSW (`vector_cosine_ops`) | 概念の埋め込みベクトル |
| `created_at` | `timestamp` | YES | — | — | 作成日時 |
| `updated_at` | `timestamp` | YES | — | — | 更新日時 |

---

### 6. `relation_types`
グラフエッジで使用できる関係語彙のマスター（創発的語彙を含む）。

| カラム名 | 型 | NULL | デフォルト | キー / 制約 | 説明 |
|---|---|---|---|---|---|
| `key` | `varchar(48)` | NO | — | PK | 関係キー（例: `supports`, `contradicts`, `duplicate_of`, `extends`） |
| `label_ja` | `varchar(100)` | NO | — | — | 日本語表示名（例: `補強する`, `矛盾する`） |
| `directed` | `boolean` | NO | `true` | — | 有向（`true`）か無向（`false`）か |
| `status` | `varchar(16)` | NO | `'proposed'` | INDEX | 状態（`core` / `accepted` / `proposed` / `rejected`） |
| `proposed_by_trace_id` | `bigint` | YES | — | FK → `decision_traces.id` | 新語彙を提案した判断トレース ID |
| `usage_count` | `integer` | NO | `0` | — | エッジでの利用回数 |
| `created_at` | `timestamp` | YES | — | — | 作成日時 |
| `updated_at` | `timestamp` | YES | — | — | 更新日時 |

---

### 7. `graph_edges`
ノード（`source` / `summary` / `knowhow` / `concept`）間の関係エッジ。

| カラム名 | 型 | NULL | デフォルト | キー / 制約 | 説明 |
|---|---|---|---|---|---|
| `id` | `bigint` | NO | sequence | PK | エッジ ID |
| `from_type` | `varchar(32)` | NO | — | UNIQUE(`from_type`,`from_id`,`to_type`,`to_id`,`relation`) | 始点ノード種別（MorphMap 名） |
| `from_id` | `bigint` | NO | — | UNIQUE（同上） | 始点ノード ID |
| `to_type` | `varchar(32)` | NO | — | INDEX(`to_type`,`to_id`), UNIQUE（同上） | 終点ノード種別 |
| `to_id` | `bigint` | NO | — | INDEX(`to_type`,`to_id`), UNIQUE（同上） | 終点ノード ID |
| `relation` | `varchar(48)` | NO | — | FK → `relation_types.key`, INDEX(`relation`,`status`) | 関係種別キー |
| `weight` | `real` | NO | `1` | — | 関係の重み・確信度 |
| `evidence` | `jsonb` | NO | `'{}'` | — | エッジの根拠メタデータ |
| `decision_trace_id` | `bigint` | YES | — | FK → `decision_traces.id` | このエッジを作成／再有効化した判断トレース ID |
| `status` | `varchar(16)` | NO | `'active'` | INDEX(`relation`,`status`) | 状態（`active` / `retracted`） |
| `created_at` | `timestamp` | YES | — | — | 作成日時 |
| `updated_at` | `timestamp` | YES | — | — | 更新日時 |

---

### 8. `decision_traces`
AI・ジョブ・人間の全判断理由（Why）を記録する **追記専用（不変）テーブル**（更新・削除はモデルイベントで禁止）。

| カラム名 | 型 | NULL | デフォルト | キー / 制約 | 説明 |
|---|---|---|---|---|---|
| `id` | `bigint` | NO | sequence | PK | 判断トレース ID |
| `action` | `varchar(48)` | NO | — | INDEX | 行動種別（`ingest.accept`, `summary.generate`, `knowhow.extract`, `knowhow.link`, `review.approve`, `answer.generate`, `okf.import`, `knowhow.verify`, `outcome.record`, `knowhow.generate_visual` 等） |
| `actor_type` | `varchar(16)` | NO | — | — | 実行者種別（`agent` / `job` / `human` / `system`） |
| `actor_id` | `varchar(100)` | YES | — | — | 実行者識別子（クラス名・ユーザー ID 等） |
| `subject_type` | `varchar(255)` | YES | — | INDEX(`subject_type`,`subject_id`) | 判断対象ノード種別（`answer.generate` 等は `NULL`） |
| `subject_id` | `bigint` | YES | — | INDEX(`subject_type`,`subject_id`) | 判断対象ノード ID |
| `inputs` | `jsonb` | NO | `'{}'` | — | 判断時の入力・根拠・パラメータ（`answer.generate` では質問・回答本文・注意事項も格納） |
| `policy_ids` | `jsonb` | NO | `'[]'` | — | 適用ポリシー ID 配列（例: `["P-002","P-006"]`） |
| `rationale` | `text` | NO | — | — | 日本語の判断理由 |
| `outcome` | `varchar(32)` | NO | — | INDEX | 結果（`applied` / `skipped` / `needs_review` / `approved` / `rejected` / `overridden`） |
| `confidence` | `real` | YES | — | — | 判断の確信度 |
| `model` | `varchar(100)` | YES | — | — | 使用した AI モデル名 |
| `prompt_version` | `varchar(32)` | YES | — | — | プロンプトバージョン |
| `parent_trace_id` | `bigint` | YES | — | FK → `decision_traces.id` | 親判断 ID（人間裁定→AI 判断、修正裁定→元裁定を連鎖） |
| `is_precedent` | `boolean` | NO | `false` | INDEX | 前例フラグ（`true` は今後の AI 判断で類似検索される） |
| `embedding` | `vector(1536)` | YES | — | HNSW (`vector_cosine_ops`) | 前例検索用の埋め込みベクトル（`is_precedent = true` 時） |
| `created_at` | `timestamptz` | NO | `CURRENT_TIMESTAMP` | — | 記録日時（追記専用のため `updated_at` なし） |

---

### 9. `assessments`
レビュー項目または出典全体に対する「費用・リスク・利益」の予想（Gemini + Web 検索）。

| カラム名 | 型 | NULL | デフォルト | キー / 制約 | 説明 |
|---|---|---|---|---|---|
| `id` | `bigint` | NO | sequence | PK | 予想 ID |
| `review_trace_id` | `bigint` | YES | — | FK → `decision_traces.id`, INDEX(`review_trace_id`,`aspect`) | 対象レビュー判断 ID（出典単位の予想時は `NULL`） |
| `source_id` | `bigint` | YES | — | FK → `sources.id`, INDEX(`source_id`,`aspect`) | 対象出典 ID（レビュー単位の予想時は `NULL`） |
| `aspect` | `varchar(16)` | NO | — | INDEX | 観点（`cost` / `risk` / `benefit`） |
| `instruction` | `text` | YES | — | — | 人間が添えた前提条件・追加指示 |
| `status` | `varchar(16)` | NO | `'running'` | — | 状態（`running` / `done` / `failed`） |
| `summary` | `text` | YES | — | — | 予想の要約 |
| `items` | `jsonb` | NO | `'[]'` | — | 根拠付き項目配列（`text`, `estimate`, `basis`, `segment_id`, `source_url`） |
| `web_sources` | `jsonb` | NO | `'[]'` | — | Web 検索で参照した URL・タイトル配列 |
| `error` | `text` | YES | — | — | 失敗時のエラー内容 |
| `decision_trace_id` | `bigint` | YES | — | FK → `decision_traces.id` | 予想生成の判断トレース ID |
| `requested_by` | `bigint` | YES | — | FK → `users.id` | 予想を依頼したユーザー ID |
| `created_at` | `timestamp` | YES | — | — | 作成日時 |
| `updated_at` | `timestamp` | YES | — | — | 更新日時 |

---

### 10. `assessment_outcomes`
完了済み予想（`assessments`）に対する実行結果と教訓の記録（意思決定の学習、D-0041）。

| カラム名 | 型 | NULL | デフォルト | キー / 制約 | 説明 |
|---|---|---|---|---|---|
| `id` | `bigint` | NO | sequence | PK | 実績 ID |
| `assessment_id` | `bigint` | NO | — | FK → `assessments.id` (`CASCADE`), INDEX(`assessment_id`,`observed_at`) | 対象の予想 ID |
| `verdict` | `varchar(16)` | NO | — | INDEX | 定性評価（`better` / `as_expected` / `worse` / `inconclusive`） |
| `predicted_value` | `numeric` | YES | — | — | 予測数値（任意） |
| `actual_value` | `numeric` | YES | — | — | 実績数値（任意） |
| `unit` | `varchar(32)` | YES | — | — | 数値の単位（例: `円/月`, `時間`） |
| `variance_pct` | `real` | YES | — | — | 予測との乖離率（%）自動算出値 |
| `actual_summary` | `text` | NO | — | — | 実際に起きた結果の要約 |
| `lessons` | `text` | NO | — | — | 次回予想へ活かす教訓（10 字以上） |
| `observed_at` | `date` | NO | — | INDEX(`assessment_id`,`observed_at`) | 観測日 |
| `decision_trace_id` | `bigint` | YES | — | FK → `decision_traces.id` | `outcome.record` 前例トレース ID |
| `recorded_by` | `bigint` | YES | — | FK → `users.id` (`SET NULL`) | 記録したユーザー ID |
| `created_at` | `timestamp` | YES | — | — | 作成日時 |
| `updated_at` | `timestamp` | YES | — | — | 更新日時 |

---

### 11. `ai_usage_logs`
Laravel AI SDK イベントから自動収集する API 使用量ログ（追記専用、D-0044）。

| カラム名 | 型 | NULL | デフォルト | キー / 制約 | 説明 |
|---|---|---|---|---|---|
| `id` | `bigint` | NO | sequence | PK | ログ ID |
| `provider` | `varchar(48)` | NO | — | — | AI プロバイダ（例: `gemini`） |
| `model` | `varchar(120)` | NO | — | — | 使用モデル名 |
| `feature` | `varchar(64)` | NO | — | INDEX | 機能区分（`summarize` / `link` / `ask` / `assessment` / `embedding` / `visual` / `other`） |
| `input_tokens` | `integer` | NO | `0` | — | 入力トークン数 |
| `output_tokens` | `integer` | NO | `0` | — | 出力トークン数 |
| `estimated_cost` | `numeric` | YES | — | — | 推定費用（USD、`config/ai_usage.php` 単価より算出） |
| `succeeded` | `boolean` | NO | `true` | — | 成功フラグ |
| `error_message` | `text` | YES | — | — | 失敗時のエラーメッセージ |
| `created_at` | `timestamptz` | NO | `CURRENT_TIMESTAMP` | INDEX | 呼び出し日時 |

---

### 12. `ai_settings`
`/ai-usage` 画面から切り替えたテキストモデル等の実行時設定（D-0044）。

| カラム名 | 型 | NULL | デフォルト | キー / 制約 | 説明 |
|---|---|---|---|---|---|
| `key` | `varchar(64)` | NO | — | PK | 設定キー（`summary_model`, `fast_model`） |
| `value` | `text` | YES | — | — | 設定値（モデル名） |
| `updated_by` | `bigint` | YES | — | FK → `users.id` (`SET NULL`) | 最終更新ユーザー ID |
| `created_at` | `timestamp` | YES | — | — | 作成日時 |
| `updated_at` | `timestamp` | YES | — | — | 更新日時 |

---

## B. 認証・ユーザー管理テーブル

### 13. `users`
| カラム名 | 型 | NULL | デフォルト | キー / 制約 | 説明 |
|---|---|---|---|---|---|
| `id` | `bigint` | NO | sequence | PK | ユーザー ID |
| `name` | `varchar(255)` | NO | — | — | 表示名 |
| `email` | `varchar(255)` | NO | — | UNIQUE | メールアドレス |
| `email_verified_at` | `timestamp` | YES | — | — | メール確認日時 |
| `password` | `varchar(255)` | NO | — | — | パスワードハッシュ |
| `remember_token` | `varchar(100)` | YES | — | — | ログイン維持トークン |
| `two_factor_secret` | `text` | YES | — | — | Fortify 2FA シークレット（現在無効） |
| `two_factor_recovery_codes` | `text` | YES | — | — | Fortify 2FA リカバリーコード |
| `two_factor_confirmed_at` | `timestamp` | YES | — | — | 2FA 有効化日時 |
| `created_at` / `updated_at` | `timestamp` | YES | — | — | 作成・更新日時 |

### 14. `passkeys`
| カラム名 | 型 | NULL | デフォルト | キー / 制約 | 説明 |
|---|---|---|---|---|---|
| `id` | `bigint` | NO | sequence | PK | パスキー ID |
| `user_id` | `bigint` | NO | — | FK → `users.id` (`CASCADE`), INDEX | 所有ユーザー ID |
| `name` | `varchar(255)` | NO | — | — | デバイス表示名 |
| `credential_id` | `varchar(255)` | NO | — | UNIQUE | WebAuthn 資格情報 ID |
| `credential` | `json` | NO | — | — | 公開鍵等の資格情報データ |
| `last_used_at` / `created_at` / `updated_at` | `timestamp` | YES | — | — | 最終利用・作成・更新日時 |

### 15. `password_reset_tokens`
| カラム名 | 型 | NULL | キー / 制約 | 説明 |
|---|---|---|---|---|
| `email` | `varchar(255)` | NO | PK | 対象メールアドレス |
| `token` | `varchar(255)` | NO | — | 再設定トークンハッシュ |
| `created_at` | `timestamp` | YES | — | 発行日時 |

### 16. `sessions`
| カラム名 | 型 | NULL | キー / 制約 | 説明 |
|---|---|---|---|---|
| `id` | `varchar(255)` | NO | PK | セッション ID |
| `user_id` | `bigint` | YES | INDEX | ログイン中ユーザー ID |
| `ip_address` | `varchar(45)` | YES | — | クライアント IP |
| `user_agent` | `text` | YES | — | ブラウザ User-Agent |
| `payload` | `text` | NO | — | シリアライズ済みセッションデータ |
| `last_activity` | `integer` | NO | INDEX | 最終アクセス UNIX 時刻 |

---

## C. フレームワーク・基盤テーブル

### 17. `agent_conversations`
Laravel AI SDK の会話セッションヘッダ（`id: varchar(36) PK`, `participant_type`, `participant_id`, `title`, `created_at`, `updated_at`）。

### 18. `agent_conversation_messages`
Laravel AI SDK の会話メッセージ（`id: varchar(36) PK`, `conversation_id`, `participant_type`, `participant_id`, `agent`, `role`, `content`, `attachments`, `steps`, `usage`, `meta`, `status`, `created_at`, `updated_at`）。

### 19. `jobs`
Laravel データベースキュー（`id PK`, `queue INDEX`, `payload`, `attempts`, `reserved_at`, `available_at`, `created_at`）。

### 20. `job_batches`
Laravel バッチジョブ管理（`id PK`, `name`, `total_jobs`, `pending_jobs`, `failed_jobs`, `failed_job_ids`, `options`, `cancelled_at`, `created_at`, `finished_at`）。

### 21. `failed_jobs`
失敗したキュー実行記録（`id PK`, `uuid UNIQUE`, `connection`, `queue`, `payload`, `exception`, `failed_at`）。

### 22. `cache` / `cache_locks` / `migrations`
- `cache`: Laravel キャッシュストア（`key PK`, `value`, `expiration INDEX`）— 埋め込みキャッシュ等に使用
- `cache_locks`: 分散ロック（`key PK`, `owner`, `expiration INDEX`）
- `migrations`: 適用済みマイグレーション履歴（`id PK`, `migration`, `batch`）
