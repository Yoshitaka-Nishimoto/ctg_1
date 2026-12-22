# CLAUDE.md — ctg_1（YouTube ノウハウ × コンテキストグラフ）

## このプロジェクトについて
YouTube の URL から字幕を取得し、Gemini（Laravel AI SDK 経由）で日本語の要約とノウハウを抽出し、PostgreSQL（pgvector）上の **コンテキストグラフ**（事実 + 関係 + 判断の痕跡 + 人間の前例）として保存する Laravel 13 + Livewire アプリです。
**設計の正本は `contextGraph.md`** です。作業開始時と、スキーマ・ジョブ・プロンプトに触れる前に必ず読んでください。人間向けの全体手順は `docs/SETUP_手順書.md` にあります。

## 環境（事実）
- Windows 11 → WSL2 Ubuntu 26.04。プロジェクトパス: `/home/user/ctg_1`
- ホストにある: git, php-cli, composer, node/npm（nvm）, pipx, graphify, docker, apache2
- アプリの実行環境: **Laravel Sail（Docker）**。compose プロジェクト名は `ctg_1`
- ポート: アプリ `APP_PORT=8081` / DB `FORWARD_DB_PORT=5433` / Vite `5174`（5173 は既存 Sail が使用） / Apache2 は WSL の `:8080` → `127.0.0.1:8081` へのリバースプロキシ（:80 は既存 Sail が使用。D-0011）。URL は `http://ctg1.localhost:8080`
- 同じマシンに **既存の Sail プロジェクト** がある。そのコンテナ・ボリューム・ネットワークには触れないこと

## 作業ルール
1. **Phase 順に進める。** 各 Phase の「完了条件」をコマンドで確認してから次へ進み、`## 進捗` のチェックを更新する。
2. Sail の導入後は、PHP / artisan / composer / npm を **`./vendor/bin/sail ...` 経由** で実行する（ホストの php は Phase 1 だけで使う）。
3. **sudo が必要な操作は自分で実行しない。** コマンドを提示して止まり、人間に依頼する。
4. **API キーを尋ねたり、チャットに出力したりしない。** `.env` のキー名だけを用意し、人間に「`.env` に記入してください」と依頼して止まる。`.env` を表示するときは値をマスクする。
5. `.env`、`storage/app/private/yt/` 以下の取得データ、`graphify-out/cache/` はコミットしない。
6. **破壊的な操作**（`sail down -v`、`migrate:fresh`、ボリューム削除、`git reset --hard`、既存 Sail への操作）は、実行前に人間の確認を取る。
7. Laravel AI SDK・Livewire・pgvector の API は**推測で書かない。** `vendor/` のソースと公式ドキュメント（laravel.com/docs/13.x/ai-sdk など）で確認してから書く。
8. 設計判断・ライブラリ選定・ポリシー変更・想定外の回避策は、**`contextGraph.md` §9「開発判断ログ」に追記**する（理由と却下した案を必ず書く）。
9. コード構造を調べるときは、grep より先にグラフを使う（末尾の「graphify」節のコマンド。`graphify query` / `explain` / `def` / `callers` など）。`graphify-out/GRAPH_REPORT.md` は全体の構造を見直すときに読む。Claude Code が Windows 側で動いているときは、graphify を `wsl.exe -d Ubuntu-26.04 --cd /home/user/ctg_1 -- graphify ...` で実行する（Git Bash では `MSYS_NO_PATHCONV=1` を付ける。D-0032）。
10. 小さな単位でコミットする（Conventional Commits、例: `feat(ingest): add FetchTranscriptJob`）。
11. UI 文言・要約・ノウハウ・判断理由は日本語。コードの識別子とコメントは英語でよい。

## Phase 1: Laravel 13 プロジェクトの作成
`ctg_1` には既に `CLAUDE.md`, `contextGraph.md`, `docs/`, `.git/` があるため、一時ディレクトリで作成してから合流させる。

```bash
cd /home/user
rm -rf /tmp/ctg_1_src
composer create-project laravel/laravel /tmp/ctg_1_src "^13.0"
rsync -a --ignore-existing /tmp/ctg_1_src/ /home/user/ctg_1/
rm -rf /tmp/ctg_1_src
cd /home/user/ctg_1
php artisan --version
```

- `.gitignore` に `graphify-out/cache/` と `storage/app/private/yt/` を追記する。
- Laravel が独自の `CLAUDE.md` や `AGENTS.md` を生成した場合（Boost 等）は、この CLAUDE.md を上書きさせず、必要な内容だけをこのファイル末尾の「付録」に統合する。

**完了条件**: `php artisan --version` が `Laravel Framework 13.x` を表示し、`CLAUDE.md` と `contextGraph.md` が元の内容のままであること。

## Phase 2: Sail + PostgreSQL（pgvector）+ 字幕取得ツール
```bash
cd /home/user/ctg_1
php artisan sail:install --with=pgsql
php artisan sail:publish          # docker/<php版>/Dockerfile を編集可能にする
```

1. `.env` を設定する:
   ```ini
   APP_NAME=ctg_1
   APP_URL=http://ctg1.localhost:8080
   APP_PORT=8081
   FORWARD_DB_PORT=5433
   DB_CONNECTION=pgsql
   DB_HOST=pgsql
   DB_PORT=5432
   DB_DATABASE=ctg_1
   DB_USERNAME=sail
   DB_PASSWORD=password
   QUEUE_CONNECTION=database
   ```
2. `compose.yaml` の pgsql サービスの **`image:` 行だけ** を `pgvector/pgvector:pg18` に変更する（Sail が生成したボリュームのマウント先・環境変数・healthcheck はそのまま）。Sail の既定が pg17 系なら `pgvector/pgvector:pg17` にして、メジャーバージョンを合わせる。
3. `compose.yaml` で `laravel.test` が参照している `docker/<php版>/Dockerfile` に、字幕取得用ツールを追加する（`apt-get` のレイヤの後ろ）:
   ```dockerfile
   # yt-dlp (standalone binary) and deno (JS runtime used by yt-dlp for YouTube)
   RUN curl -fsSL https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp_linux -o /usr/local/bin/yt-dlp \
       && chmod a+rx /usr/local/bin/yt-dlp \
       && curl -fsSL https://github.com/denoland/deno/releases/latest/download/deno-x86_64-unknown-linux-gnu.zip -o /tmp/deno.zip \
       && unzip -o /tmp/deno.zip -d /usr/local/bin && chmod a+rx /usr/local/bin/deno && rm /tmp/deno.zip
   ```
4. ビルドして起動する:
   ```bash
   ./vendor/bin/sail build --no-cache
   ./vendor/bin/sail up -d
   ./vendor/bin/sail ps
   ./vendor/bin/sail exec laravel.test yt-dlp --version
   ./vendor/bin/sail exec laravel.test deno --version
   ./vendor/bin/sail psql -c "CREATE EXTENSION IF NOT EXISTS vector; SELECT extversion FROM pg_extension WHERE extname='vector';"
   ./vendor/bin/sail artisan migrate
   ```
5. （任意）キューワーカーを常駐させる場合は、`compose.yaml` に `laravel.test` と同じ build/image/volumes/networks を使う `queue` サービスを追加し、`command: php artisan queue:work --tries=3 --timeout=600` とする。追加したら D-XXXX を記録する。

**完了条件**: `curl -I http://127.0.0.1:8081` が 200 を返し、`vector` 拡張のバージョンが表示され、`yt-dlp` と `deno` のバージョンが表示されること。

## Phase 3: Apache2 リバースプロキシ（【人間】の sudo が必要）
1. `docker/apache/ctg1.conf` を作成する:
   ```apache
   <VirtualHost *:8080>
       ServerName ctg1.localhost
       ProxyPreserveHost On
       ProxyPass        / http://127.0.0.1:8081/
       ProxyPassReverse / http://127.0.0.1:8081/
       RequestHeader set X-Forwarded-Proto "http"
       ErrorLog  ${APACHE_LOG_DIR}/ctg1_error.log
       CustomLog ${APACHE_LOG_DIR}/ctg1_access.log combined
   </VirtualHost>
   ```
2. `bootstrap/app.php` の `withMiddleware` に `$middleware->trustProxies(at: '*');` を追加する（開発環境用。D-XXXX に記録）。
3. **ここで止まり**、人間に次のコマンドの実行を依頼する:
   ```bash
   sudo a2enmod proxy proxy_http headers
   sudo cp /home/user/ctg_1/docker/apache/ctg1.conf /etc/apache2/sites-available/ctg1.conf
   sudo a2ensite ctg1
   sudo apache2ctl configtest && (sudo systemctl reload apache2 || sudo service apache2 reload)
   ```

**完了条件**: `curl -I -H "Host: ctg1.localhost" http://127.0.0.1:8080/` が Laravel から 200 を返すこと（人間の実行後に確認する）。

## Phase 4: Laravel AI SDK と Livewire
```bash
./vendor/bin/sail composer require laravel/ai livewire/livewire
./vendor/bin/sail artisan vendor:publish --provider="Laravel\Ai\AiServiceProvider"
./vendor/bin/sail artisan migrate
./vendor/bin/sail npm install
./vendor/bin/sail npm run build
```

1. `config/ai.php` を読み、既定のテキストプロバイダを `.env` の `AI_TEXT_PROVIDER`（gemini。D-0016）、埋め込みを `.env` の `EMBEDDING_PROVIDER` にする方法を確認して設定する。キャッシュ（`ai.caching.embeddings.cache`）を有効にする。
2. `config/ctg.php` を作成する（`contextGraph.md` §5 と §8 の値。`embedding.provider/model/dimensions`、`summary_model`、`fast_model`、`dup_review_threshold`、`auto_link_confidence`、`candidate_min_similarity`、`asr_fallback_enabled`、`prompt_version`）。
3. `.env.example` と `.env` に次のキー名を追加する（値は空のまま）:
   ```ini
   GEMINI_API_KEY=
   AI_TEXT_PROVIDER=gemini
   AI_SUMMARY_MODEL=gemini-4-hydrogen
   AI_FAST_MODEL=gemini-3.1-flash-lite
   EMBEDDING_PROVIDER=gemini
   EMBEDDING_MODEL=gemini-embedding-2
   EMBEDDING_DIMENSIONS=1536
   CTG_ASR_FALLBACK=false
   ```
4. Livewire のバージョンを `composer show livewire/livewire` で確認し、そのバージョンのコンポーネント規約（ファイル配置・`make:livewire` の出力形式）に従う。レイアウトは Tailwind（Laravel 既定の Vite 設定）を使う。
5. **ここで止まり**、人間に「`.env` に `GEMINI_API_KEY` を記入し、`EMBEDDING_MODEL` と `EMBEDDING_DIMENSIONS` を決めてください（`contextGraph.md` §8）」と依頼する。Claude は Claude Code（開発）専用で、アプリからは呼ばない（D-0016）。

**完了条件**: `./vendor/bin/sail artisan tinker --execute="echo count(Str::of('テスト')->toEmbeddings());"` の結果が `EMBEDDING_DIMENSIONS` と一致すること（戻り値の型が配列でなければ、SDK の実装に合わせて確認方法を調整する）。既定のテキストプロバイダ（Gemini）への短いプロンプトが応答を返すこと。

## Phase 5: スキーマ（コンテキストグラフ）
`contextGraph.md` §3 のとおりに作成する。

- マイグレーション: `sources`, `transcript_segments`, `summaries`, `knowhows`, `concepts`, `relation_types`, `graph_edges`, `decision_traces`。最初のマイグレーションで `Schema::ensureVectorExtensionExists();` を呼ぶ。vector 列は `$table->vector('embedding', dimensions: config('ctg.embedding.dimensions'))->index()`（HNSW / cosine）。nullable にする列は §3 に従う。
- モデル: vector 列は `AsVector` キャストを使う。`Relation::enforceMorphMap(['source'=>..., 'summary'=>..., 'knowhow'=>..., 'concept'=>..., 'user'=>...])` を `AppServiceProvider` に登録する。
- `DecisionTrace` モデルは更新・削除を禁止する（`updating` / `deleting` イベントで例外を投げる）。
- `RelationTypeSeeder` で §3.2 の初期語彙を `core` として投入する。
- Artisan コマンド `ctg:reembed {--table=}` を用意する（次元数変更時の再計算用）。

**完了条件**: `sail artisan migrate:status` がすべて Ran、`sail artisan db:seed --class=RelationTypeSeeder` が成功し、`\d knowhows` に vector 列と HNSW インデックスが見えること。

## Phase 6: 取り込みパイプライン
配置の目安:

```
app/
  Ai/Agents/VideoSummarizer.php      # 構造化出力（contextGraph.md §4.4）
  Ai/Agents/KnowhowLinker.php        # 構造化出力（§4.5）
  Ai/Agents/KnowledgeAnswerer.php    # 質問応答（§4.7）
  Jobs/Ingest/FetchTranscriptJob.php
  Jobs/Ingest/SegmentAndEmbedJob.php
  Jobs/Ingest/SummarizeJob.php
  Jobs/Ingest/LinkKnowhowsJob.php
  Services/Youtube/UrlNormalizer.php       # watch?v= / youtu.be / shorts / embed / live に対応
  Services/Youtube/YtDlpClient.php         # Process で実行。引数は配列で渡す
  Services/Youtube/VttParser.php           # 自動字幕の重複行を除去
  Services/ContextGraph/DecisionRecorder.php   # 唯一の decision_traces 書き込み口
  Services/ContextGraph/PrecedentFinder.php
  Services/ContextGraph/GraphQuery.php         # §7 の再帰 CTE
  Services/ContextGraph/EdgeWriter.php         # 無向エッジの正規化・重複防止
  Actions/IngestYoutubeUrl.php
```

- エージェントは `sail artisan make:agent` で作成し、SDK の構造化出力の仕組み（vendor のコードで確認）で §4.4 / §4.5 のスキーマを定義する。プロンプトは `resources/prompts/*.md` に置き、`prompt_version` を持たせる。
- ジョブは `Bus::chain([...])` で連結し、各ジョブの開始時に `sources.status` を更新する。失敗時は `status=failed` と `error` を保存する。
- **AI が判断するすべての箇所で `DecisionRecorder` を呼ぶ**（§3.3 の action 一覧）。エッジ作成時は trace の ID を `graph_edges.decision_trace_id` に入れる。
- ポリシー判定（P-002〜P-005）は `App\Services\ContextGraph\PolicyGate` に集約し、単体テストを書く。

**完了条件**: `sail artisan ctg:ingest "https://www.youtube.com/watch?v=SVUymPVBvfo"`（作成する Artisan コマンド）で、キュー処理後に `sources.status=done`、summaries 1 件、knowhows 3 件以上、decision_traces に `transcript.select_track`, `summary.generate`, `knowhow.extract` が記録されること。2 本目の関連動画を入れたとき、`knowhow.link` の trace が作られること。

## Phase 7: Livewire 画面
| パス | 内容 |
|---|---|
| `/` | URL 入力フォーム + 取り込み一覧（ステータスは `wire:poll` で更新） |
| `/sources/{source}` | 要約、key_points（時刻リンク）、ノウハウ一覧、関連エッジ（関係名・相手・「なぜ？」で trace を表示） |
| `/knowhows` | 意味検索（`whereVectorSimilarTo`）+ カテゴリ・タグで絞り込み |
| `/knowhows/{knowhow}` | 詳細、根拠（動画の該当時刻へのリンク）、1〜2 ホップの近傍、関連する判断履歴 |
| `/review` | `needs_review` の判断一覧。承認・却下・関係変更。**理由の入力必須**（§4.6） |
| `/relations` | `proposed` の関係語彙の採用・却下 |
| `/ask` | 質問応答（根拠リンク付き）（§4.7） |
| `/graph` | （任意）近傍グラフの可視化。npm で cytoscape 等を導入する場合は D-XXXX に記録 |

- 動画リンクは `https://www.youtube.com/watch?v={video_id}&t={秒}s`。
- 認証は当面なし（ローカル開発用）。追加する場合は Breeze/Starter Kit の選定を D-XXXX に記録する。

**完了条件**: `http://ctg1.localhost:8080` から URL を投入し、詳細ページ、レビューでの裁定（理由付き）、質問応答までをブラウザで一通り操作できること。裁定後、`decision_traces` に `actor_type=human, is_precedent=true` の行が増えること。

## Phase 8: テスト
- Pest（または PHPUnit）で、AI 呼び出しは SDK のフェイク（`Agent::fake()`、埋め込みのフェイクなど。名前は vendor で確認）を使い、外部通信をしない。
- 必須テスト: `UrlNormalizer`、`VttParser`（重複行除去）、`PolicyGate`（P-002〜P-005）、`EdgeWriter`（無向の正規化と一意性）、`DecisionTrace` の不変性、`IngestYoutubeUrl` の重複スキップ、レビュー裁定によるエッジ作成・統合の付け替え。
- `YtDlpClient` は `Process::fake()` でテストする。

**完了条件**: `./vendor/bin/sail test` がすべて成功すること。

## Phase 9: 開発用コンテキストグラフ（graphify）
1. Claude Code で `/graphify .` を実行する（`vendor/`, `node_modules/`, `storage/`, `public/build/` は対象外にする。graphify の除外オプション、または `.graphifyignore` 等の仕組みを `graphify --help` で確認する）。
2. 生成された `graphify-out/GRAPH_REPORT.md` を読み、中心ノード（god nodes）が `contextGraph.md` の設計と合っているかを確認する。ズレがあれば D-XXXX に記録する。
3. `graphify claude install` を実行する（このファイルに graphify のルールが追記され、PreToolUse フックが設定される）。追記された内容がこのファイルのルールと矛盾しないかを確認する。
4. 以後、コードを変更したら `graphify update .`（AST のみ、無料）で、文書（`contextGraph.md` など）を大きく変えたら `/graphify . --update` で更新する（D-0032）。

**完了条件**: `graphify-out/graph.json` と `GRAPH_REPORT.md` が存在し、`.gitignore` で `graphify-out/cache/` が除外されていること。

## よく使うコマンド
```bash
./vendor/bin/sail up -d / down
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan queue:work --tries=3 --timeout=600   # 通常は queue サービスが常駐（D-0019）
./vendor/bin/sail artisan queue:restart                        # PHP を変更したらワーカーに再読み込みさせる
./vendor/bin/sail artisan ctg:ingest "<YouTube URL>"
./vendor/bin/sail artisan ctg:link <source ID> | --all              # 関係付けだけを再実行（判定済みの組は飛ばす。D-0027）
./vendor/bin/sail npm run dev | build
./vendor/bin/sail test
./vendor/bin/sail psql
```

## 進捗
- [x] Phase 1 Laravel 13 作成
- [x] Phase 2 Sail + pgvector + yt-dlp/deno
- [x] Phase 3 Apache2 リバースプロキシ（人間の sudo 待ち）
- [x] Phase 4 AI SDK + Livewire（人間のキー記入待ち）
- [x] Phase 5 スキーマ
- [x] Phase 6 取り込みパイプライン
- [ ] Phase 7 Livewire 画面（実装済み・人間のブラウザ確認待ち）
- [x] Phase 8 テスト
- [x] Phase 9 graphify

## 付録
<!-- Laravel Boost や graphify が追記するルールはこの下に置く -->
- Laravel 13 のスケルトンが生成した `CLAUDE.md` / `AGENTS.md` は、Laravel Boost の導入を促すブートストラップ文だけだったため取り込んでいない。Boost は導入していない（D-0008）。
- ホストの php には xml/dom 拡張が無く、`php artisan` が動かない。Sail が起動していないときに artisan / composer が必要な場合は、`laravelsail/php84-composer` コンテナで実行する（D-0005）。
- `./vendor/bin/sail psql` は追加の引数（`-c` など）を無視する。SQL を 1 行で実行するときは `docker compose exec -T pgsql psql -U sail -d ctg_1 -c "..."` を使う。

## graphify

This project has a knowledge graph at graphify-out/ with god nodes, community structure, and cross-file relationships.

Rules:
- When graphify-out/graph.json exists, use the graph before your first grep, search or source-file read for a codebase question, and put this rule in every subagent prompt that explores code. For a precise structural lookup, run a terse `file:line` command — `graphify def NAME`, `graphify callers NAME` / `graphify callees NAME` (add `--depth 3` for callers of callers), `graphify chain FROM TO`, `graphify importers FILE`, `graphify tests NAME`, or `graphify outline FILE`; `callers` already cross-checks with rg, so do not grep again to confirm. Use `graphify query "<question>"` for a broad question about how a feature spans files. Read raw files only for the lines these commands point to. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. When the answer is under a Markdown heading, `graphify section "<heading>"` prints that section's text, so the .md need not be opened. These return a scoped subgraph, usually much smaller than GRAPH_REPORT.md or raw grep output.
- If graphify-out/wiki/index.md exists, use it for broad navigation instead of raw source browsing.
- Read graphify-out/GRAPH_REPORT.md only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).
- A committed graphify-out/graph.json is rewritten whole on every build, so a large diff to it in a pull request is expected. Do not flag it as churn or suggest skipping the graph rebuild or its hooks.
