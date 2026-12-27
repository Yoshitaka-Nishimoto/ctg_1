# CLAUDE.md — ctg_1（YouTube ノウハウ × コンテキストグラフ）

## このプロジェクトについて
YouTube 動画の字幕、Web ページの本文、LLM のチャット（貼り付け）を取り込み（D-0037）、Gemini（Laravel AI SDK 経由）で日本語の要約とノウハウを抽出し、PostgreSQL（pgvector）上の **コンテキストグラフ**（事実 + 関係 + 判断の痕跡 + 人間の前例）として保存する Laravel 13 + Livewire アプリです。
**設計の正本は `contextGraph.md`** です。作業開始時と、スキーマ・ジョブ・プロンプトに触れる前に必ず読んでください。人間向けの全体手順は `docs/SETUP_手順書.md` にあります。

## 環境（事実）
- Windows 11 → WSL2 Ubuntu 26.04。プロジェクトパス: `/home/user/ctg_1`
- ホストにある: git, php-cli, composer, node/npm（nvm）, pipx, trace-mcp（nvm の Node にグローバル）, docker, apache2
- アプリの実行環境: **Laravel Sail（Docker）**。compose プロジェクト名は `ctg_1`
- ポート: アプリ `APP_PORT=8081` / DB `FORWARD_DB_PORT=5433` / Vite `5174`（5173 は既存 Sail が使用） / Apache2 は WSL の `:8080` → `127.0.0.1:8081` へのリバースプロキシ（:80 は既存 Sail が使用。D-0011）。URL は `http://ctg1.localhost:8080`
- 同じマシンに **既存の Sail プロジェクト** がある。そのコンテナ・ボリューム・ネットワークには触れないこと

## 作業ルール
1. **Phase 順に進める。** 各 Phase の「完了条件」をコマンドで確認してから次へ進み、`## 進捗` のチェックを更新する。
2. Sail の導入後は、PHP / artisan / composer / npm を **`./vendor/bin/sail ...` 経由** で実行する（ホストの php は Phase 1 だけで使う）。
3. **sudo が必要な操作は自分で実行しない。** コマンドを提示して止まり、人間に依頼する。
4. **API キーを尋ねたり、チャットに出力したりしない。** `.env` のキー名だけを用意し、人間に「`.env` に記入してください」と依頼して止まる。`.env` を表示するときは値をマスクする。
5. `.env`、`storage/app/private/yt/` 以下の取得データ、`.trace-mcp/` はコミットしない。
6. **破壊的な操作**（`sail down -v`、`migrate:fresh`、ボリューム削除、`git reset --hard`、既存 Sail への操作）は、実行前に人間の確認を取る。Laravel Boost のツールや `artisan tinker` で DB のデータを変える場合も同じ。
7. Laravel AI SDK・Livewire・pgvector の API は**推測で書かない。** `vendor/` のソースと公式ドキュメント（laravel.com/docs/13.x/ai-sdk など）で確認してから書く。Boost の `search-docs` とスキル（`ai-sdk-development` など）も使ってよいが、`search-docs` が使えないときも確認を省かない。
8. 設計判断・ライブラリ選定・ポリシー変更・想定外の回避策は、判断ログに追記する（理由と却下した案を必ず書く）。**アプリの設計判断は `contextGraph.md` §9「開発判断ログ」（D-番号）**、**コード索引や開発ツールの判断は `codebase_analysis.md`（A-番号）** に書く。コーディング規約は `.ai/rules` に置く（記録先の一覧は `contextGraph.md` §2.1）。D-番号の次は **D-0041** から始める（D-0034 と D-0035 は A-0001 と A-0002 に移した欠番。再利用しない）。
8. 設計判断・ライブラリ選定・ポリシー変更・想定外の回避策は、判断ログに追記する（理由と却下した案を必ず書く）。**アプリの設計判断は `contextGraph.md` §9「開発判断ログ」（D-番号）**、**コード索引や開発ツールの判断は `codebase_analysis.md`（A-番号）** に書く。コーディング規約は `.ai/rules` に置く（記録先の一覧は `contextGraph.md` §2.1）。D-番号の次は **D-0042** から始める（D-0034 と D-0035 は A-0001 と A-0002 に移した欠番。再利用しない）。
9. コード構造を調べるときは、grep やファイル全体の読み込みより先に trace-mcp（MCP サーバー `trace`、D-0033・A-0001）を使う。使い分けは末尾の「trace-mcp」節に従う。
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

- `.gitignore` に `.trace-mcp/` と `storage/app/private/yt/` を追記する。
- Laravel のスケルトンが独自の `CLAUDE.md` や `AGENTS.md` を生成した場合は、この CLAUDE.md を上書きさせず、必要な内容だけをこのファイル末尾の「付録」に統合する。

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
6. Livewire の導入後に、Laravel Boost を開発用に導入する（A-0003。Boost は `composer.json` を見てスキルを選ぶため、この順にする）。
   ```bash
   ./vendor/bin/sail composer require laravel/boost --dev
   # boost.json を docs/SETUP_手順書.md §11 の内容で作ってから実行する
   ./vendor/bin/sail artisan boost:install --guidelines --skills --no-interaction
   ```
   - `--mcp` は付けない。生成される設定は WSL 用で、Windows 側の Claude Code から起動できない。`.mcp.json` に `wsl.exe` 経由の `laravel-boost` を手で書く。
   - 実行後に `git diff CLAUDE.md` で、末尾の Boost の自動生成ブロックの外側が変わっていないことを確認する。

**完了条件**: `./vendor/bin/sail artisan tinker --execute="echo count(Str::of('テスト')->toEmbeddings());"` の結果が `EMBEDDING_DIMENSIONS` と一致すること（戻り値の型が配列でなければ、SDK の実装に合わせて確認方法を調整する）。既定のテキストプロバイダ（Gemini）への短いプロンプトが応答を返すこと。Claude Code の `/mcp` で `laravel-boost` が接続済みになること。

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
  Actions/IngestUrl.php                    # 動画・Web ページ・チャットの受付（D-0037 で IngestYoutubeUrl から改名）
  Actions/AnalyzeSource.php                # 分析の開始（D-0036）
```

- エージェントは `sail artisan make:agent` で作成し、SDK の構造化出力の仕組み（vendor のコードで確認）で §4.4 / §4.5 のスキーマを定義する。プロンプトは `resources/prompts/*.md` に置き、`prompt_version` を持たせる。
- ジョブは `Bus::chain([...])` で連結し、各ジョブの開始時に `sources.status` を更新する。失敗時は `status=failed` と `error` を保存する。
- **AI が判断するすべての箇所で `DecisionRecorder` を呼ぶ**（§3.3 の action 一覧）。エッジ作成時は trace の ID を `graph_edges.decision_trace_id` に入れる。
- ポリシー判定（P-002〜P-005）は `App\Services\ContextGraph\PolicyGate` に集約し、単体テストを書く。

**完了条件**: `sail artisan ctg:ingest "https://www.youtube.com/watch?v=SVUymPVBvfo"`（作成する Artisan コマンド）で取り込み、`status=ready` になったら `sail artisan ctg:analyze <source ID>` を実行して（D-0036）、キュー処理後に `sources.status=done`、summaries 1 件、knowhows 3 件以上、decision_traces に `transcript.select_track`, `summary.generate`, `knowhow.extract` が記録されること。2 本目の関連動画を入れたとき、`knowhow.link` の trace が作られること。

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
- 必須テスト: `UrlNormalizer`、`VttParser`（重複行除去）、`PolicyGate`（P-002〜P-005）、`EdgeWriter`（無向の正規化と一意性）、`DecisionTrace` の不変性、`IngestUrl` の重複スキップ、レビュー裁定によるエッジ作成・統合の付け替え。
- `YtDlpClient` は `Process::fake()` でテストする。

**完了条件**: `./vendor/bin/sail test` がすべて成功すること。

## Phase 9: 開発用コード索引（trace-mcp）
当初は graphify を使っていたが、trace-mcp に置き換えた（A-0001）。
1. WSL で `npm install -g trace-mcp` を実行し、利用統計を止める（`~/.bashrc` の `TRACE_MCP_TELEMETRY=off` と `~/.trace/.config.json` の `"telemetry": { "usage_ping": false }`）。
2. `trace init --yes --mcp-client claude-code --scope project --skip-hooks --skip-claude-md --skip-app` でランチャー（`~/.trace/bin/trace`）を作る。オプションなしの `--yes` は Max（tweakcc あり）になるので使わない。`.mcp.json` は、Windows 側の Claude Code から起動できるように `wsl.exe` 経由にする（D-0033）。
3. `.traceignore` を置き、`trace add` で登録する。

**完了条件**: `trace list` に `ctg_1` が表示され、Claude Code で MCP サーバー `trace` のツールが応答すること。

## よく使うコマンド
```bash
./vendor/bin/sail up -d / down
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan queue:work --tries=3 --timeout=600   # 通常は queue サービスが常駐（D-0019）
./vendor/bin/sail artisan queue:restart                        # PHP を変更したらワーカーに再読み込みさせる
./vendor/bin/sail artisan ctg:ingest "<URL>"                      # 字幕・Web ページの本文の取り込みまで
./vendor/bin/sail artisan ctg:analyze <source ID>                   # 要約・ノウハウ抽出・関係付け（D-0036）
./vendor/bin/sail artisan ctg:link <source ID> | --all              # 関係付けだけを再実行（判定済みの組は飛ばす。D-0027）
./vendor/bin/sail artisan ctg:export-okf --all | --source=<id> | --knowhow=<id>  # OKF v0.3 形式で出力（D-0038）
./vendor/bin/sail artisan ctg:validate-okf <path>                                # OKF ファイルを検証（DB 無変更、D-0039）
./vendor/bin/sail artisan ctg:import-okf <path> --dry-run                        # OKF ファイルの差分確認・取り込み（D-0039）
./vendor/bin/sail artisan ctg:quality-check [--filter=stale] [--json]            # ノウハウの品質・鮮度チェック（D-0040）
./vendor/bin/sail artisan ctg:learning-report [--aspect=cost] [--json]           # 予測と実績のキャリブレーション集計（D-0041）
./vendor/bin/sail npm run dev | build
./vendor/bin/sail test
./vendor/bin/sail psql
./vendor/bin/sail artisan boost:update                         # Boost のガイドラインとスキルを更新（パッケージ更新後）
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
- [x] Phase 9 trace-mcp（graphify から移行。A-0001）

## 付録
<!-- Laravel Boost などが追記するルールはこの下に置く -->
- Laravel 13 のスケルトンが生成した `CLAUDE.md` / `AGENTS.md` は、Laravel Boost の導入を促すブートストラップ文だけだったため取り込んでいない（D-0008）。Boost はその後 A-0003 で導入した。
- ホストの php には xml/dom 拡張が無く、`php artisan` が動かない。Sail が起動していないときに artisan / composer が必要な場合は、`laravelsail/php84-composer` コンテナで実行する（D-0005）。
- `./vendor/bin/sail psql` は追加の引数（`-c` など）を無視する。SQL を 1 行で実行するときは `docker compose exec -T pgsql psql -U sail -d ctg_1 -c "..."` を使う。

## trace-mcp

コード索引は `~/.trace/index/` にあり、MCP サーバー `trace` から使う（ツール名は `mcp__trace__*`）。

- シンボルを探す: `search`。ファイルの構成を見る: `get_outline`。1 つのシンボルの本文を読む: `get_symbol`。
- 使用箇所・呼び出し関係: `find_usages` / `get_call_graph`。変更の影響範囲: `get_change_impact`。
- 作業に必要な文脈をまとめて取る: `get_task_context` / `get_feature_context`。
- 索引に入っているのは主に PHP・Blade などのコード。`contextGraph.md` や `docs/` などの文書、文字列そのものの検索、編集直前の確認には Read / Grep を使う。
- `get_change_impact` のテストの対応付け（`affectedTests`、`untested`）は当てにしない。`tests/` があっても 0 件と出ることがあるため、関連テストは `tests/` を直接調べる。
- 索引はサーバーの起動中、ファイル監視で更新される。古いと思われるときは `wsl.exe -d Ubuntu-26.04 --cd /home/user/ctg_1 -- /home/user/.trace/bin/trace index .` を実行する（Git Bash では `MSYS_NO_PATHCONV=1` を付ける）。
- 判断の記録先は `contextGraph.md` §9 と `codebase_analysis.md` だけとする（使い分けはルール 8）。trace の `remember_decision` は使わない。
- 頼み方の例と、`/trace:state`・`/trace:debug` の使い分けは `codebase_analysis.md` の A-0002 にある。

## Laravel Boost

動いているアプリ（DB・ログ・ブラウザのエラー）を見る MCP サーバー `laravel-boost` と、Laravel の書き方の指針（A-0003）。

- 使い分け: 動いているアプリの状態は Boost、コードの構造と影響範囲は trace-mcp。
  - 例: 「vector 列が実際にあるか」「直近のエラーは何か」→ `database-schema` / `database-query` / `last-error` / `read-log-entries` / `browser-logs`
  - 例: 「`DecisionRecorder` を変えるとどこに影響するか」→ trace の `find_usages` / `get_change_impact`
- **このファイルの末尾にある Boost のブロックは自動生成なので、手で編集しない。** `boost:install` / `boost:update` のたびに置き換わる。プロジェクトのルールはブロックの外（前）に書く。
- **ブロックの開始タグ・終了タグの文字列を、このファイルの説明文に書かない。** Boost は最初に見つけた開始タグから終了タグまでを丸ごと置き換えるため、間にある手書きのルールが消える（A-0003）。実行後は必ず `git diff CLAUDE.md` を確認する。
- **ブロックの内容がこのファイルの手書きのルールと食い違うときは、手書きのルールを優先する。**
  - 「Boost のツールをファイルの読み込みより優先」は、アプリの状態の確認に当てはめる。コード構造はルール 9 に従う。
  - 「文書は明示的に頼まれたときだけ作る」は新しい文書のこと。ルール 8 の判断ログの追記は、頼まれなくても行う。
- `database-query` は読み取り専用（書き込みは DB 側でも拒否される）。任意の PHP を実行する Boost の Tinker ツールは既定で無効。有効にしない。
- `search-docs` は、検索語と、使っているパッケージの名前・メジャーバージョンを Laravel のサーバーに送る。検索語に機密情報や個人情報を入れない。
- `record-rule`（`.ai/rules` への記録）は、人間が規約として残すよう頼んだときだけ使う。`.ai/rules` はコミットする。
- `CLAUDE.md` と `.mcp.json` は git に含める（Boost の公式ページは除外してもよいとしているが、ここでは手書きの正本）。`boost.json` と `.claude/skills/` は生成物なので除外する。

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.6. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `vendor/bin/sail composer show --direct` to list direct dependencies with versions, or `vendor/bin/sail composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `vendor/bin/sail npm run build` or ask the user to run `vendor/bin/sail npm run dev` or `vendor/bin/sail composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `vendor/bin/sail artisan route:list`). Use `vendor/bin/sail artisan list` to discover available commands and `vendor/bin/sail artisan [command] --help` to check parameters.
- Inspect routes with `vendor/bin/sail artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `vendor/bin/sail artisan config:show app.name`, `vendor/bin/sail artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `vendor/bin/sail artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `vendor/bin/sail artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== sail rules ===

# Laravel Sail

- This project runs inside Laravel Sail's Docker containers. You MUST execute all commands through Sail.
- Start services using `vendor/bin/sail up -d` and stop them with `vendor/bin/sail stop`.
- Open the application in the browser by running `vendor/bin/sail open`.
- Always prefix PHP, Artisan, Composer, and Node commands with `vendor/bin/sail`. Examples:
    - Run Artisan Commands: `vendor/bin/sail artisan migrate`
    - Install Composer packages: `vendor/bin/sail composer install`
    - Execute Node commands: `vendor/bin/sail npm run dev`
    - Execute PHP scripts: `vendor/bin/sail php [script]`
- View all available Sail commands by running `vendor/bin/sail` without arguments.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `vendor/bin/sail artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `vendor/bin/sail artisan list` and check their parameters with `vendor/bin/sail artisan [command] --help`.
- If you're creating a generic PHP class, use `vendor/bin/sail artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `vendor/bin/sail artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `vendor/bin/sail artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== laravel/v13 rules ===

# Laravel 13

- Use `search-docs` for version-specific Laravel documentation and code examples before changes that depend on Laravel APIs or behavior.
- This project uses the streamlined Laravel 11+ structure: register middleware, exceptions, and routing in `bootstrap/app.php` and service providers in `bootstrap/providers.php`. There is no `app/Http/Kernel.php` or `app/Console/Kernel.php`, and commands in `app/Console/Commands/` auto-register.

## Database

- When modifying a column, the migration must include all of the attributes that were previously defined on the column. Otherwise, they will be dropped and lost.

- Laravel allows limiting eagerly loaded records natively, without external packages: `$query->latest()->limit(10);`.

### Models

- Casts can and likely should be set in a `casts()` method on a model rather than the `$casts` property. Follow existing conventions from other models.

=== livewire/core rules ===

# Livewire

- Livewire allows you to build dynamic, reactive interfaces in PHP without writing JavaScript.
- You can use Alpine.js for client-side interactions instead of JavaScript frameworks.
- Keep state server-side so the UI reflects it. Validate and authorize in actions as you would in HTTP requests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/sail bin pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/sail bin pint --test --format agent`, simply run `vendor/bin/sail bin pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `vendor/bin/sail artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `vendor/bin/sail artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/sail bin phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
