# Graph Report - ctg_1  (2026-12-22)

## Corpus Check
- 162 files · ~50,554 words
- Verdict: corpus is large enough that graph structure adds value.
- Unclassified: 36 file(s) not represented in the graph (top: (none) 13, .conf 8, .ini 7)

## Summary
- 1052 nodes · 2041 edges · 117 communities (39 shown, 78 thin omitted)
- Extraction: 96% EXTRACTED · 4% INFERRED · 0% AMBIGUOUS · INFERRED: 76 edges (avg confidence: 0.86)
- Token cost: 0 input · 0 output

## Graph Freshness
- Built from commit: `707bef54`
- Run `git rev-parse HEAD` and compare to check if the graph is stale.
- Run `graphify update .` after code changes (no API cost).

## Community Hubs (Navigation)
- 取り込みパイプライン（ジョブ連鎖）
- Eloquent モデルとエッジ
- Sail compose 設定
- Artisan コマンドと質問応答
- URL 正規化・VTT 解析とテスト
- AI エージェント群
- PolicyGate と手動リンクテスト
- 構築手順と作業ルール（文書）
- yt-dlp クライアント
- 影響予想サービス
- TestCase
- npm / Vite 設定
- 判断の痕跡（不変）と前例検索
- Knowhow
- 概念解決と判断記録
- 再帰 CTE グラフ探索
- Fortify 設定
- グラフ層スキーマ（文書）
- パスワード処理
- 関係付け・前例・補正（文書）
- users / jobs マイグレーション
- PrecedentFinder
- 影響予想サービス内部
- ReviewService.php
- 表示ヘルパー Display
- 自動適用ポリシー P-002〜P-010（文書）
- 事実層スキーマと要約（文書）
- DatabaseSeeder.php
- グラフ保存テスト
- User
- 取り込みパイプライン設計（文書）
- composer 開発依存
- ユーザー作成
- サービスプロバイダ
- アプリ起動設定
- composer メタ情報
- composer スクリプト
- sources / relation_types マイグレーション
- decision_traces / graph_edges マイグレーション
- 関係付けジョブのテスト
- 影響予想ジョブ
- 費用・リスク・利益予想（文書）
- ユーザーファクトリ
- composer 設定
- composer 本番依存
- コンテキストグラフの概念（文書）
- 再取り込み自動統合のテスト
- レビュー画面
- 質問応答と画面（文書）
- AI 会話テーブル
- assessments への source 追加
- レビュー絞り込みのテスト
- composer オートロード
- cache マイグレーション
- 二要素認証カラム
- パスキー
- 予想の指示カラム
- transcript_segments マイグレーション
- summaries マイグレーション
- knowhows マイグレーション
- concepts マイグレーション
- assessments マイグレーション
- ノウハウ詳細画面
- 予想パネル部品
- ノウハウ一覧画面
- composer 開発オートロード
- composer extra
- 小グループ 80
- 小グループ 83
- 小グループ 91
- 小グループ 92
- 小グループ 93
- 小グループ 110

## God Nodes (most connected - your core abstractions)
1. `DecisionTrace` - 64 edges
2. `Source` - 59 edges
3. `Knowhow` - 52 edges
4. `User` - 46 edges
5. `DecisionRecorder` - 33 edges
6. `TestCase` - 26 edges
7. `LinkKnowhowsJob` - 24 edges
8. `ReviewService` - 24 edges
9. `ImpactAssessmentService` - 24 edges
10. `GraphEdge` - 22 edges

## Surprising Connections (you probably didn't know these)
- `参考動画「Context Graphs: AI's Next Big Idea」（The AI Daily Brief, 2026-01-05）` --semantically_similar_to--> `Context Graphs: AI's Next Big Idea / Foundation Capital 論考`  [INFERRED] [semantically similar]
  docs/SETUP_手順書.md → contextGraph.md
- `knowhow_linker プロンプト（ノウハウ間の関係判定）` --implements--> `KnowhowLinker エージェント（関係付け = 中核）`  [INFERRED]
  resources/prompts/knowhow_linker.md → contextGraph.md
- `グラフが育つ流れ（動画 A・B の具体例）` --conceptually_related_to--> `D-0027 同じ動画のノウハウどうしも関係付け候補に（v6）`  [AMBIGUOUS]
  docs/prodact_ctg.md → contextGraph.md
- `ノウハウの条件（根拠あり・再利用可・宣伝除外・3〜15 件）` --conceptually_related_to--> `knowhows テーブル（グラフの主要ノード）`  [INFERRED]
  resources/prompts/video_summarizer.md → contextGraph.md
- `knowledge_answerer プロンプト（根拠付き質問応答）` --implements--> `P-007 引用は 100 字以内`  [INFERRED]
  resources/prompts/knowledge_answerer.md → contextGraph.md

## Import Cycles
- None detected.

## Hyperedges (group relationships)
- **取り込みパイプラインのジョブ連鎖** — contextgraph_fetchtranscriptjob, contextgraph_segmentandembedjob, contextgraph_summarizejob, contextgraph_linkknowhowsjob [EXTRACTED 1.00]
- **関係付けの自動適用ポリシー群（PolicyGate）** — contextgraph_p_002, contextgraph_p_003, contextgraph_p_004, contextgraph_p_005, contextgraph_p_010 [EXTRACTED 1.00]
- **人間の裁定 → 前例 → 次の AI 判断のループ** — contextgraph_review, contextgraph_decision_traces, contextgraph_precedentfinder, contextgraph_knowhowlinker, contextgraph_p_005 [INFERRED 0.85]

## Communities (117 total, 78 thin omitted)

### Community 0 - "取り込みパイプライン（ジョブ連鎖）"
Cohesion: 0.06
Nodes (16): IngestYoutubeUrl, IngestStep, FetchTranscriptJob, {closure#2}(), {closure#3}(), {closure#7}(), {closure#9}(), LinkKnowhowsJob (+8 more)

### Community 1 - "Eloquent モデルとエッジ"
Cohesion: 0.06
Nodes (9): {closure#3}(), {closure#5}(), Concept, HasEmbedding, GraphEdge, RelationType, Summary, TranscriptSegment (+1 more)

### Community 2 - "Sail compose 設定"
Cohesion: 0.04
Nodes (48): WWWGROUP, args, context, dockerfile, IGNITION_LOCAL_SITES_PATH, LARAVEL_SAIL, PGPASSWORD, POSTGRES_DB (+40 more)

### Community 3 - "Artisan コマンドと質問応答"
Cohesion: 0.10
Nodes (9): IngestCommand, LinkCommand, {closure#1}(), {closure#2}(), {closure#4}(), ReembedCommand, {closure#4}(), {closure#2}() (+1 more)

### Community 4 - "URL 正規化・VTT 解析とテスト"
Cohesion: 0.10
Nodes (6): VttParser, ConceptResolverNormalizeTest, ExampleTest, PolicyGateTest, UrlNormalizerTest, VttParserTest

### Community 5 - "AI エージェント群"
Cohesion: 0.13
Nodes (7): ImpactAssessor, KnowhowLinker, KnowledgeAnswerer, VideoSummarizer, PromptLibrary, {closure#10}(), {closure#3}()

### Community 6 - "PolicyGate と手動リンクテスト"
Cohesion: 0.15
Nodes (9): {closure#1}(), PolicyGate, {closure#2}(), {closure#3}(), {closure#4}(), {closure#5}(), {closure#6}(), {closure#7}() (+1 more)

### Community 7 - "構築手順と作業ルール（文書）"
Cohesion: 0.10
Nodes (14): CLAUDE.md — ctg_1 agent 作業指示書, Laravel Sail（Docker 実行環境, compose project ctg_1）, Phase 9: 開発用コンテキストグラフ（graphify）, Phase 1〜9 構築計画, 必須テスト（UrlNormalizer, VttParser, PolicyGate, EdgeWriter, DecisionTrace 不変性 等）, contextGraph.md — 設計書兼開発判断ログ（仕様の正本）, 埋め込み設定（Gemini gemini-embedding-2, 1536 次元）, Apache2 リバースプロキシ設定（人間の sudo） (+6 more)

### Community 8 - "yt-dlp クライアント"
Cohesion: 0.11
Nodes (6): SubtitleTrackSelector, YtDlpClient, {closure#1}(), {closure#2}(), {closure#3}(), YtDlpClientTest

### Community 10 - "TestCase"
Cohesion: 0.08
Nodes (7): RelationTypeSeeder, EdgeExplanationTest, ExampleTest, HomeThumbnailTest, IngestYoutubeUrlTest, SourceAssessmentTest, TestCase

### Community 11 - "npm / Vite 設定"
Cohesion: 0.13
Nodes (20): devDependencies, concurrently@^10.0.3, laravel-vite-plugin@^3.1, tailwindcss@^4.0.0, @tailwindcss/vite@^4.0.0, vite@^8.0.0, optionalDependencies, @laravel/multiplex@^0.4.1 (+12 more)

### Community 12 - "判断の痕跡（不変）と前例検索"
Cohesion: 0.16
Nodes (4): ImmutableDecisionTraceException, {closure#1}(), {closure#2}(), DecisionTrace

### Community 13 - "Knowhow"
Cohesion: 0.09
Nodes (6): {closure#6}(), {closure#7}(), Knowhow, ReingestPair, ReviewReasonTemplateTest, ReviewRulingTest

### Community 14 - "概念解決と判断記録"
Cohesion: 0.19
Nodes (5): {closure#1}(), ConceptResolver, DecisionRecorder, EdgeWriter, RelationVocabulary

### Community 16 - "Fortify 設定"
Cohesion: 0.19
Nodes (4): {closure#4}(), {closure#5}(), {closure#6}(), {closure#7}()

### Community 17 - "グラフ層スキーマ（文書）"
Cohesion: 0.20
Nodes (11): concepts テーブル, decision_traces テーブル（追記のみ）, Emergent schema（育つスキーマ）, graph_edges テーブル（ポリモーフィックなエッジ）, GraphQuery（再帰 CTE グラフ探索）, PrecedentFinder（前例検索）, relation_types テーブル（関係の語彙）, プロダクトのコンテキストグラフ 解説 (+3 more)

### Community 18 - "パスワード処理"
Cohesion: 0.18
Nodes (3): PasswordValidationRules, ResetUserPassword, UpdateUserPassword

### Community 20 - "関係付け・前例・補正（文書）"
Cohesion: 0.22
Nodes (9): Exception（例外 = needs_review）, KnowhowLinker エージェント（関係付け = 中核）, LinkKnowhowsJob, Precedent（前例, is_precedent）, コンテキスト組み立て（プロンプト予算）, ReingestPair（再取り込み前後の判定）, レビュー（人間による例外処理, /review）, ReviewService（裁定・エッジ作成・統合） (+1 more)

### Community 21 - "users / jobs マイグレーション"
Cohesion: 0.23
Nodes (6): {closure#1}(), {closure#2}(), {closure#3}(), {closure#1}(), {closure#2}(), {closure#3}()

### Community 22 - "PrecedentFinder"
Cohesion: 0.21
Nodes (4): AskService, {closure#3}(), {closure#4}(), PrecedentFinder

### Community 23 - "影響予想サービス内部"
Cohesion: 0.18
Nodes (3): {closure#3}(), {closure#6}(), {closure#7}()

### Community 24 - "ReviewService.php"
Cohesion: 0.11
Nodes (5): {closure#1}(), {closure#2}(), {closure#3}(), {closure#4}(), {closure#5}()

### Community 26 - "自動適用ポリシー P-002〜P-010（文書）"
Cohesion: 0.23
Nodes (4): PolicyGate（P-002〜P-005, P-010 判定）, グラフが育つ流れ（動画 A・B の具体例）, direction（new_to_candidate / candidate_to_new）, knowhow_linker プロンプト（ノウハウ間の関係判定）

### Community 27 - "事実層スキーマと要約（文書）"
Cohesion: 0.26
Nodes (10): knowhows テーブル（グラフの主要ノード）, プロダクトのコンテキストグラフ（PostgreSQL + pgvector）, sources テーブル, summaries テーブル（バージョン管理）, SummarizeJob, transcript_segments テーブル, VideoSummarizer エージェント（要約・抽出）, knowhow はグラフのハブ (+2 more)

### Community 31 - "取り込みパイプライン設計（文書）"
Cohesion: 0.20
Nodes (8): 取り込みパイプライン構成（Jobs/Agents/Services 配置）, DecisionRecorder（唯一の decision_traces 書き込み口）, Embedder（埋め込み生成の集約）, FetchTranscriptJob, 取り込みパイプライン（Bus::chain）, SegmentAndEmbedJob, SubtitleTrackSelector（P-001 の実装）, yt-dlp による字幕取得

### Community 32 - "composer 開発依存"
Cohesion: 0.20
Nodes (10): require-dev, fakerphp/faker, fruitcake/laravel-debugbar, laravel/pail, laravel/pao, laravel/pint, laravel/sail, mockery/mockery (+2 more)

### Community 35 - "アプリ起動設定"
Cohesion: 0.28
Nodes (3): {closure#1}(), {closure#3}(), {closure#4}()

### Community 36 - "composer メタ情報"
Cohesion: 0.22
Nodes (8): description, keywords, license, minimum-stability, name, prefer-stable, $schema, type

### Community 37 - "composer スクリプト"
Cohesion: 0.22
Nodes (9): scripts, dev, post-autoload-dump, post-create-project-cmd, post-root-package-install, post-update-cmd, pre-package-uninstall, setup (+1 more)

### Community 45 - "費用・リスク・利益予想（文書）"
Cohesion: 0.46
Nodes (5): assessments テーブル（費用・リスク・利益の予想）, ImpactAssessor エージェント, basis 規則（video / web / inference）, impact_assessor プロンプト（レビュー用の費用・リスク・利益見積もり）, impact_assessor_source プロンプト（動画単位の見積もり）

### Community 47 - "composer 設定"
Cohesion: 0.29
Nodes (7): pestphp/pest-plugin, php-http/discovery, config, allow-plugins, optimize-autoloader, preferred-install, sort-packages

### Community 48 - "composer 本番依存"
Cohesion: 0.29
Nodes (7): require, laravel/ai, laravel/fortify, laravel/framework, laravel/tinker, livewire/livewire, php

### Community 49 - "コンテキストグラフの概念（文書）"
Cohesion: 0.33
Nodes (7): コンテキストグラフ（事実 + 関係 + 判断の痕跡 + 前例）, Decision trace（判断の痕跡）, 開発判断ログ（Development Decision Traces, §9）, 開発のコンテキストグラフ（graphify-out + 開発判断ログ）, Context Graphs: AI's Next Big Idea / Foundation Capital 論考, 参考動画「Context Graphs: AI's Next Big Idea」（The AI Daily Brief, 2026-01-05）, システム概要（URL → 字幕 → 要約・ノウハウ → コンテキストグラフ）

### Community 53 - "レビュー画面"
Cohesion: 0.33
Nodes (5): cancelEdit, correct, partials.assessment-panel, rule, startEdit

### Community 54 - "質問応答と画面（文書）"
Cohesion: 0.33
Nodes (5): Livewire 画面（/, /sources, /knowhows, /review, /relations, /ask, /graph）, 質問応答（Ask）, KnowledgeAnswerer エージェント, coverage（full / partial / none）, knowledge_answerer プロンプト（根拠付き質問応答）

### Community 56 - "assessments への source 追加"
Cohesion: 0.33
Nodes (3): {closure#1}(), {closure#2}(), {closure#3}()

### Community 59 - "composer オートロード"
Cohesion: 0.40
Nodes (5): autoload, psr-4, App\\, Database\\Factories\\, Database\\Seeders\\

### Community 77 - "composer 開発オートロード"
Cohesion: 0.67
Nodes (3): autoload-dev, psr-4, Tests\\

### Community 78 - "composer extra"
Cohesion: 0.67
Nodes (3): extra, laravel, dont-discover

## Ambiguous Edges - Review These
- `グラフが育つ流れ（動画 A・B の具体例）` → `D-0027 同じ動画のノウハウどうしも関係付け候補に（v6）`  [AMBIGUOUS]
  docs/prodact_ctg.md · relation: conceptually_related_to
- `Apache2 リバースプロキシ設定（人間の sudo）` → `D-0011 Apache2 は :8080 で待ち受ける`  [AMBIGUOUS]
  docs/SETUP_手順書.md · relation: conceptually_related_to
- `API キーの記入（.env, チャットに貼らない）` → `D-0016 アプリの AI は Gemini、Claude は開発専用`  [AMBIGUOUS]
  docs/SETUP_手順書.md · relation: conceptually_related_to

## Knowledge Gaps
- **24 isolated node(s):** `cancelEdit`, `correct`, `partials.assessment-panel`, `rule`, `startEdit` (+19 more)
  These have ≤1 connection - possible missing edges or undocumented components. (Counts symbols only; 378 node(s) total have ≤1 connection when file, concept and rationale nodes are included.)
- **78 thin communities (<3 nodes) omitted from report** — run `graphify query` to explore isolated nodes.

## Suggested Questions
_Questions this graph is uniquely positioned to answer:_

- **Why does `DecisionTrace` connect `判断の痕跡（不変）と前例検索` to `取り込みパイプライン（ジョブ連鎖）`, `Eloquent モデルとエッジ`, `Artisan コマンドと質問応答`, `AI エージェント群`, `PolicyGate と手動リンクテスト`, `影響予想サービス`, `TestCase`, `Knowhow`, `概念解決と判断記録`, `再帰 CTE グラフ探索`, `PrecedentFinder`, `影響予想サービス内部`, `ReviewService.php`, `グラフ保存テスト`, `User`, `レビュー絞り込みのテスト`?**
  _High betweenness centrality (0.088) - this node is a cross-community bridge._
- **What connects `cancelEdit`, `correct`, `partials.assessment-panel` to the rest of the system?**
  _24 weakly-connected nodes found - possible documentation gaps or missing edges._
- **Should `取り込みパイプライン（ジョブ連鎖）` be split into smaller, more focused modules?**
  _Cohesion score 0.05860805860805861 - nodes in this community are weakly interconnected._
- **Why does `User` connect `User` to `取り込みパイプライン（ジョブ連鎖）`, `AI エージェント群`, `PolicyGate と手動リンクテスト`, `影響予想サービス`, `TestCase`, `Knowhow`, `概念解決と判断記録`, `パスワード処理`, `PrecedentFinder`, `影響予想サービス内部`, `ReviewService.php`, `DatabaseSeeder.php`, `ユーザー作成`, `サービスプロバイダ`, `ユーザーファクトリ`, `レビュー絞り込みのテスト`?**
  _High betweenness centrality (0.084) - this node is a cross-community bridge._
- **Should `Eloquent モデルとエッジ` be split into smaller, more focused modules?**
  _Cohesion score 0.058469945355191254 - nodes in this community are weakly interconnected._

### Low-confidence Hints
_AMBIGUOUS edges — the extractor was unsure. Verify before acting on these._

- **What is the exact relationship between `グラフが育つ流れ（動画 A・B の具体例）` and `D-0027 同じ動画のノウハウどうしも関係付け候補に（v6）`?**
  _Edge tagged AMBIGUOUS (relation: conceptually_related_to) - confidence is low._
- **What is the exact relationship between `Apache2 リバースプロキシ設定（人間の sudo）` and `D-0011 Apache2 は :8080 で待ち受ける`?**
  _Edge tagged AMBIGUOUS (relation: conceptually_related_to) - confidence is low._