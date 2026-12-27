# ctg_1 構築手順書（Context Graph × YouTube ノウハウ蓄積システム）

対象環境: Windows 11 / WSL2 Ubuntu 26.04 / Docker（Laravel Sail）/ Laravel 13 / PostgreSQL + pgvector / Livewire / Apache2（WSL 側でリバースプロキシ）/ trace-mcp / Laravel Boost / Claude Code + VS Code

この手順書は **人間が行う作業【人間】** と **Claude Code（agent）が行う作業【agent】** に分かれています。
agent 側の詳細手順・完了条件はプロジェクト直下の `CLAUDE.md`、設計の中心は `contextGraph.md` にあります。

---

## 0. システム概要

### 0.1 何を作るか
ユーザーが YouTube の URL を入力すると、システムが

1. 動画のメタデータと字幕（文字起こし）を取得し
2. Gemini で日本語の要約と「ノウハウ（再利用できる知見）」を抽出し
3. 埋め込みベクトル（pgvector）と **コンテキストグラフ**（ノウハウ・概念・動画の関係 + 判断の記録）として PostgreSQL に保存し
4. 後から「意味検索」「関連ノウハウの辿り」「根拠付きの質問応答」ができる

Web アプリ（Laravel 13 + Livewire）です。

### 0.2 コンテキストグラフとは（参考動画の要点）
参考動画「Context Graphs: AI's Next Big Idea」（The AI Daily Brief, 2026-01-05）は、Foundation Capital の論考「AI's trillion-dollar opportunity: Context graphs」（2025-12-22）を解説したものです。要点は次のとおりです。

- 従来の記録システム（CRM・ERP・DWH）は「何が起きたか」は残すが「**なぜそう判断したか**」を残さない。
- コンテキストグラフは **判断の痕跡（decision traces）**、**例外処理**、**前例（precedent）**、**複数システムにまたがるシグナル**を記録し、過去の判断理由を説明可能・監査可能にする。
- エージェントは実行の流れの中にいるので、判断の瞬間にその文脈を一次記録として残せる。
- スキーマは事前に固定するより、**実際の利用から発見・成長させる**のがよい。

### 0.3 本システムへの適用（2 つのグラフ）
| グラフ | 置き場所 | 中身 | 誰が使う |
|---|---|---|---|
| **プロダクトのコンテキストグラフ** | PostgreSQL（pgvector） | 動画・字幕セグメント・要約・ノウハウ・概念・関係（エッジ）・**判断の記録（decision_traces）**・人間による修正（例外/前例） | アプリの利用者と、アプリ内の AI エージェント |
| **開発のコンテキストグラフ** | `~/.trace/index/`（trace-mcp の索引。リポジトリの外）+ `contextGraph.md` の開発判断ログ | コード構造の索引 + 「なぜこの設計にしたか」の記録 | Claude Code（開発 agent）と開発者 |

### 0.4 構成図

```
Windows 11 ブラウザ ── http://ctg1.localhost:8080 ──▶ [WSL Ubuntu 26.04]
                                                    Apache2 :8080 (reverse proxy。:80 は既存 Sail が使用、D-0011)
                                                       │
                                                       ▼ 127.0.0.1:8081
                                      ┌──────── Docker (Laravel Sail, project: ctg_1) ────────┐
                                      │ laravel.test : PHP 8.x + Laravel 13 + Livewire         │
                                      │                + yt-dlp + deno（字幕取得用）           │
                                      │ queue worker : php artisan queue:work（任意で常駐化）  │
                                      │ pgsql        : pgvector/pgvector:pg18（ホスト 5433）   │
                                      └────────────────────────────────────────────────────────┘
                     外部 API: Gemini（要約・抽出・判断・埋め込み。D-0016）
```

### 0.5 ポート方針（既存 Sail プロジェクトとの衝突回避）
| 用途 | ホスト側ポート |
|---|---|
| Apache2（WSL） | **8080**（:80 は既存 Sail が使用。D-0011） |
| ctg_1 アプリ（Sail） | **8081**（`APP_PORT`） |
| ctg_1 PostgreSQL | **5433**（`FORWARD_DB_PORT`） |
| Vite dev | **5174**（5173 は既存 Sail が使用） |

### 0.6 OKF（Open Knowledge Format）との併用方針（第 1〜4 段階実装済み）
ctg_1 に蓄積した知見や判断根拠を人間や複数の AI Agent（Claude Code、Codex 等）と共有・移植するための仕組みとして、**OKF（Open Knowledge Format、YAML frontmatter + Markdown）** を組み合わせる方針を採ります（`/sources/14` の検討内容、D-0038〜D-0041。詳細は `§12` および `docs/prodact_ctg.md` §8）。

- **DB を置き換えず併用する**: 既存の PostgreSQL・pgvector・ノード/エッジテーブルは廃止せず、整合性・履歴・集計・意味検索・関係性管理は DB 側が担い、OKF は可読性・共有・移植性の層を担います。
- **DB を正本として段階的に導入する**: 最初からファイル正本・双方向同期は行わず、既存システムを壊さない **OKF Export** から始め、Import・検証 → 品質・鮮度管理 → 予測と実績の比較による継続的学習へと 4 段階で拡張します。

---

## 1. 事前確認【人間】

PowerShell から WSL に入ります。

```powershell
PS C:\Users\user> wsl -d Ubuntu-26.04
```

```bash
cd /home/user

# Docker が使えるか（既存 Sail が動いている前提）
docker version
docker compose version
docker ps            # 既存コンテナとポートを確認

# 80 / 8081 / 5433 を誰が使っているか
sudo ss -ltnp | grep -E ':(80|8081|5433|5173)\s' || echo "空いています"

# Apache2 の状態
systemctl status apache2 --no-pager || sudo service apache2 status
```

> 既存の Sail プロジェクトがホストの 80 番を使っている場合は、Apache2 と衝突します。既存側の `.env` の `APP_PORT` を別番号にするか、既存側を `sail down` してから進めてください。

---

## 2. ホスト（WSL）ツールのインストール【人間】

### 2.1 基本パッケージ

```bash
sudo apt update
sudo apt install -y git curl unzip zip ca-certificates jq \
  php-cli php-mbstring php-xml php-curl php-zip php-intl php-bcmath php-pgsql \
  python3 python3-venv pipx
php -v        # 8.3 以上なら OK（Laravel 13 の最低要件は PHP 8.3）
```

> ホストの PHP は composer と `laravel new` 相当の作業のためだけに使います。アプリの実行は Sail コンテナ内の PHP です。

### 2.2 Composer

```bash
cd /tmp
php -r "copy('https://getcomposer.org/installer', 'composer-setup.php');"
php composer-setup.php
php -r "unlink('composer-setup.php');"
sudo mv composer.phar /usr/local/bin/composer
composer --version
cd /home/user
```

### 2.3 Node.js / npm（nvm 経由）

```bash
# nvm の最新バージョン番号は https://github.com/nvm-sh/nvm で確認して置き換えてください
curl -o- https://raw.githubusercontent.com/nvm-sh/nvm/v0.40.3/install.sh | bash
source ~/.bashrc
nvm install --lts
nvm use --lts
node -v && npm -v
```

### 2.4 trace-mcp（開発用のコード索引）

2.3 で入れた nvm の Node を使います（v22 以上。sudo は不要）。

```bash
echo 'export TRACE_MCP_TELEMETRY=off' >> ~/.bashrc   # 利用統計の送信を止める
source ~/.bashrc
npm install -g trace-mcp        # パッケージ名は trace-mcp。コマンド名は trace
trace --version
```

ここではインストールだけを行います。`trace init` をそのまま実行すると、既定で Max（第三者製の tweakcc を含む）になり、設定も WSL 側に書かれるため、Windows 側で動く Claude Code からは読まれません。プロジェクトへの登録は、Laravel の作成後に agent が行います（`CLAUDE.md` Phase 9、D-0033）。

### 2.5 Claude Code と VS Code

```bash
# Claude Code（ネイティブインストーラ）
curl -fsSL https://claude.ai/install.sh | bash
source ~/.bashrc
claude --version
```

VS Code（Windows 側）に次の拡張を入れておきます。

- **WSL**（Microsoft）
- **Claude Code**（Anthropic）

---

## 3. プロジェクトフォルダの作成と指示書の配置【人間】

```bash
cd /home/user
mkdir -p ctg_1/docs
cd ctg_1
```

この手順書と一緒に受け取った 3 ファイルを配置します（例: Windows の「ダウンロード」に保存した場合）。

```bash
cp /mnt/c/Users/user/Downloads/CLAUDE.md          /home/user/ctg_1/
cp /mnt/c/Users/user/Downloads/contextGraph.md    /home/user/ctg_1/
cp /mnt/c/Users/user/Downloads/SETUP_手順書.md    /home/user/ctg_1/docs/

ls -la /home/user/ctg_1 /home/user/ctg_1/docs
```

> `ctg_1` には **この 3 ファイル以外を置かない**でください。Laravel の作成は agent が一時ディレクトリで行い、ここへ合流させます（`CLAUDE.md` Phase 1）。

git を初期化しておきます。

```bash
git init
git add CLAUDE.md contextGraph.md docs/
git commit -m "docs: initial agent instructions and context graph design"
```

---

## 4. VS Code で開き、Claude Code に作業させる【人間 → agent】

```bash
cd /home/user/ctg_1
code .
```

VS Code（WSL 接続）で Claude Code パネルを開くか、ターミナルで `claude` を起動し、最初に次のように指示します。

```
CLAUDE.md と contextGraph.md を最初から最後まで読んでください。
読んだら Phase 1 から順に進め、各 Phase の完了条件を確認してから次へ進んでください。
sudo が必要な作業と API キーの入力は私が行うので、その時点で止めてコマンドを提示してください。
重要な設計判断をしたら contextGraph.md の「開発判断ログ」に追記してください。
```

agent が進める Phase（詳細は `CLAUDE.md`）:

| Phase | 内容 | 人間の関与 |
|---|---|---|
| 1 | Laravel 13 を一時ディレクトリで作成し `ctg_1` へ合流 | なし |
| 2 | Sail（pgsql）導入、pgvector イメージへ差し替え、yt-dlp/deno 追加、起動 | なし |
| 3 | Apache2 リバースプロキシ設定ファイルの作成 | **sudo で配置・有効化** |
| 4 | Laravel AI SDK・Livewire・Laravel Boost 導入 | **`.env` に API キーを記入**。Claude Code を開き直し、MCP サーバー `laravel-boost` を承認 |
| 5 | DB スキーマ（コンテキストグラフ）作成 | なし |
| 6 | 取り込みパイプライン（キュージョブ + AI エージェント） | なし |
| 7 | Livewire 画面 | なし |
| 8 | テスト（AI はフェイク） | なし |
| 9 | trace-mcp でコード索引を作成し、`.mcp.json` に登録 | **Claude Code を開き直し、MCP サーバー `trace` を承認** |

---

## 5. 人間が行う作業の詳細

### 5.1 Apache2 の設定（Phase 3 で agent が止まったら）

agent が `docker/apache/ctg1.conf` を作成します。内容は概ね次のとおりです。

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

有効化します。

```bash
sudo a2enmod proxy proxy_http headers
# :80 は既存 Sail が使用しているため、/etc/apache2/ports.conf を Listen 8080 にし、000-default を無効化する（D-0011）
sudo cp /home/user/ctg_1/docker/apache/ctg1.conf /etc/apache2/sites-available/ctg1.conf
sudo a2ensite ctg1
sudo apache2ctl configtest
sudo systemctl reload apache2 || sudo service apache2 reload
```

Windows のブラウザで `http://ctg1.localhost:8080` を開きます。Chrome / Edge は `*.localhost` を自動でループバックに解決します。開けない場合は、管理者権限のメモ帳で `C:\Windows\System32\drivers\etc\hosts` に次を追記してください。

```
127.0.0.1  ctg1.localhost
```

### 5.2 API キーの記入（Phase 4 で agent が止まったら）

**キーはチャットに貼らず**、エディタで `/home/user/ctg_1/.env` に直接書きます。

```ini
GEMINI_API_KEY=...                  # 要約・ノウハウ抽出・関係判定・埋め込み（必須。D-0016）
# OPENAI_API_KEY=...                # 字幕なし動画の音声文字起こしを使う場合のみ（CTG_ASR_FALLBACK、未実装）
```

> アプリの AI はすべて Gemini です。Claude は Claude Code（開発）専用で、アプリからは呼びません（D-0016）。埋め込みのモデルと次元数は `contextGraph.md` §8 を参照してください。次元数は **最初のマイグレーション前に決めて** ください（後から変えると全件再計算です）。

記入したら agent に「キーを入れました」と伝えます。

### 5.3 キューワーカー

取り込みはキュージョブで動きます。開発中は別ターミナルで次のコマンドを起動したままにします（agent が compose に常駐サービスを追加した場合は不要）。

```bash
cd /home/user/ctg_1
./vendor/bin/sail artisan queue:work --tries=3 --timeout=600
```

---

## 6. 動作確認【人間】

1. `http://ctg1.localhost:8080` を開く。
2. YouTube の URL（例: `https://www.youtube.com/watch?v=SVUymPVBvfo`）を入力して「取り込む」。
3. 状態が「待機中 → 字幕取得中 → 分割・埋め込み中 → 未分析」と進む。「未分析」になったら「分析する」を押すと、「待機中 → 要約中 → 関係付け中 → 完了」と進む。
   - Web サイトの URL も同じ欄に入力できる。ChatGPT や Claude などのチャットの URL を入力すると詳細ページに移るので、「本文を貼り付ける」に会話をコピーして貼り付ける。
4. 詳細ページで、日本語要約・ノウハウ一覧（タイムスタンプ付きリンク）・関連ノウハウ（エッジ）が表示される。
5. 「レビュー」画面に、AI が自動確定しなかった判断（重複・矛盾の疑い）が並ぶ。承認・却下・修正すると、**理由付きの人間の判断として記録され、次回以降の前例になる**。
6. 「質問」画面で質問すると、根拠のノウハウと動画の該当時刻へのリンク付きで回答される。

DB を直接確認する場合は次のとおりです。

```bash
./vendor/bin/sail psql
```

```sql
\dx                                   -- vector 拡張が入っているか
select status, count(*) from sources group by 1;
select relation, count(*) from graph_edges group by 1;
select action, actor_type, outcome, left(rationale, 60) from decision_traces order by id desc limit 10;
```

---

## 7. 日常の運用コマンド

```bash
cd /home/user/ctg_1
./vendor/bin/sail up -d          # 起動
./vendor/bin/sail down           # 停止
./vendor/bin/sail artisan migrate
./vendor/bin/sail npm run dev    # 画面開発時（Vite）
./vendor/bin/sail npm run build  # 本番相当ビルド
./vendor/bin/sail test           # テスト
./vendor/bin/sail artisan boost:update   # Laravel Boost のガイドラインとスキルを更新（パッケージ更新後）
./vendor/bin/sail artisan ctg:export-okf --all   # OKF v0.3 形式で出力（storage/app/private/okf/、D-0038）
./vendor/bin/sail artisan ctg:validate-okf storage/app/private/okf/  # OKF ファイルを検証（DB 無変更、D-0039）
./vendor/bin/sail artisan ctg:import-okf <path> --dry-run            # OKF の差分確認・取り込み（D-0039）
./vendor/bin/sail artisan ctg:quality-check [--filter=stale] [--json] # ノウハウの品質・鮮度チェック（D-0040）
./vendor/bin/sail artisan ctg:learning-report [--aspect=cost] [--json] # 予測と実績のキャリブレーション集計（D-0041）
trace index .                    # コード索引を手動で更新（通常は trace の起動中に自動で更新される）
```

`alias sail='./vendor/bin/sail'` を `~/.bashrc` に追加すると楽です。

---

## 8. トラブルシューティング

| 症状 | 確認・対処 |
|---|---|
| `sail up` でポート競合 | `.env` の `APP_PORT` / `FORWARD_DB_PORT` / `VITE_PORT` を変更 |
| `CREATE EXTENSION vector` が失敗 | `compose.yaml` の pgsql イメージが `pgvector/pgvector:pg18` になっているか確認。変更後は `sail down -v` でボリュームを作り直す（**DB データは消えます**） |
| 字幕が取れない | コンテナ内で `yt-dlp --version` を確認し、最新版に更新する。YouTube 側の仕様変更で JS ランタイム（deno）が必要になっている場合がある。字幕自体がない動画は音声文字起こし（任意機能）で対応 |
| `http://ctg1.localhost:8080` が 502 | `sail ps` で laravel.test が起動しているか、`curl -I http://127.0.0.1:8081` が応答するかを確認 |
| ページは出るが CSS/JS が無い | `sail npm run build`、または `sail npm run dev` を起動 |
| URL がすべて `http://localhost:8081` になる | `.env` の `APP_URL=http://ctg1.localhost:8080` と、`bootstrap/app.php` の trustProxies 設定を確認 |
| trace: command not found | `source ~/.bashrc` の後に `node -v` を確認する。nvm で Node を切り替えた場合は、その Node で `npm install -g trace-mcp` をやり直す |
| Claude Code に `trace` のツールが出ない | Claude Code を開き直して MCP サーバー `trace` を承認する。出ない場合は、WSL で `trace list` に `ctg_1` があるか、`.mcp.json` のディストリビューション名（`Ubuntu-26.04`）が合っているかを確認する |
| Claude Code に `laravel-boost` のツールが出ない | `sail ps` で laravel.test が起動しているか確認する（Boost はコンテナの中で動く）。起動した後に `/mcp reconnect laravel-boost` を実行するか、Claude Code を開き直して承認する |
| Boost の `search-docs` が「Error 400」になる | Laravel 側のサーバーの障害の可能性がある（導入時に発生）。時間をおいて試し、それまでは公式ドキュメントと `vendor/` のソースで確認する |
| キューが進まない | queue:work が動いているか、`storage/logs/laravel.log` と `failed_jobs` テーブルを確認 |

---

## 9. 注意事項

- YouTube の利用規約を守り、取得した字幕・要約は個人／社内のナレッジ用途に留めてください。
- `.env`（API キー）は git にコミットしないでください（Laravel の `.gitignore` で除外済み）。
- Laravel Boost の文書検索（`search-docs`）は、検索語と、使っているパッケージの名前・メジャーバージョンを Laravel のサーバーに送ります。
- trace-mcp の索引は手元（`~/.trace/index/`）に作られます。`.env` などの機密ファイルや DB のダンプは `.traceignore` で対象外にしてください。検索結果として返されたコードは、Claude Code を通じてモデルに送られます。
- trace-mcp の索引は主にコードが対象です。文書どうしの食い違いは検出しないので、設計を変えたときは `contextGraph.md` §9 と `docs/` を読み比べてください。
- 将来的に OKF（Open Knowledge Format）を導入する場合も、正本は PostgreSQL とします。OKF ファイル単体には外部キー制約やトランザクションが無いため、DB や Embedding との不整合を防ぐには必ず Laravel の検証・同期サービス層を通してください（詳細は `§12`）。
## 10. graphify から trace-mcp への移行

> ctg_1 では 2026-12-24 に実施済みです（`contextGraph.md` の D-0033、`codebase_analysis.md` の A-0001）。新しい環境では graphify を入れないので、前半の撤去は不要です。

### graphify の撤去
1. プロジェクトに追加した設定を外す（graphify claude install を実行したプロジェクトがある場合）

bash
graphify claude uninstall

graphify claude install は、CLAUDE.md へのルール追記と、settings.json への PreToolUse フック追加の2つを行います。上のコマンドでその両方を外せます。ctg_1 では Phase 9 で実行していたため、このコマンドで外しました。 pypi

2. Claude Code からスキルの登録を消す
graphify install は、スキルファイルを ~/.claude/skills/graphify/ にコピーし、~/.claude/CLAUDE.md に登録します。どちらも手で消します。 pypi

bash
rm -rf ~/.claude/skills/graphify
grep -n -i graphify ~/.claude/CLAUDE.md     # 該当する行を確認

~/.claude/CLAUDE.md をエディタで開き、graphify の項目と「/graphify と入力されたら…」という行を削除します。graphify 以外の記述が何もなければ、ファイルごと消して構いません。

3. 残ったフックがないか確認する

bash
grep -rn -i graphify ~/.claude/settings.json ~/.claude/settings.local.json 2>/dev/null
grep -rn -i graphify /path/to/各プロジェクト/.claude/ 2>/dev/null

何か表示されたら、そのフックの記述を削除してください。

4. パッケージを削除する

bash
pipx uninstall graphifyy        # パッケージ名は y が2つ
which graphify || echo "削除済み"

pipx ではなく uv で入れた場合は uv tool uninstall graphifyy です。

5. 生成されたファイルを消す（必要なら）

bash
rm -rf /path/to/各プロジェクト/graphify-out
rm -rf ~/.graphify               # graphify clone を使った場合の置き場

6. 確認する
Claude Code を開き直し、/graphify が候補に出てこなければ完了です。
### trace-mcp の導入

1. 前提を確認する

```bash
node -v                                      # v22 以上であること
cat /proc/sys/fs/inotify/max_user_watches    # 524288 以上なら変更不要
```

ネイティブモジュール（better-sqlite3 と @parcel/watcher）は、ctg_1 の環境ではビルド済みのものがそのまま動きました。読み込みに失敗する場合だけ `sudo apt install -y build-essential python3` を実行します。監視の上限が足りない場合だけ、次を実行します。

```bash
echo 'fs.inotify.max_user_watches=524288' | sudo tee /etc/sysctl.d/60-inotify.conf
sudo sysctl --system
```

2. 利用統計の送信を止めてから、インストールする（nvm の Node なので sudo は不要）

```bash
echo 'export TRACE_MCP_TELEMETRY=off' >> ~/.bashrc
source ~/.bashrc
npm install -g trace-mcp
trace --version
```

npm 12 では「install-scripts」の警告が出ますが、ctg_1 の環境では許可しなくても動作しました。

`~/.bashrc` の設定は、Claude Code から起動されたサーバーには届かないことがあります。設定ファイルでも止めておきます。

```bash
mkdir -p ~/.trace
[ -e ~/.trace/.config.json ] || echo '{ "telemetry": { "usage_ping": false } }' > ~/.trace/.config.json
```

すでにファイルがある場合は、`"telemetry"` の `"usage_ping"` を `false` にします。

3. 除外設定を置く（書式は `.gitignore` とほぼ同じ。リポジトリに `.traceignore` があれば不要）

```bash
cd /home/user/ctg_1
cat > .traceignore <<'EOF'
vendor/
node_modules/
storage/
public/build/
bootstrap/cache/

# Secrets and dumps
.env
.env.*
.envbak
!.env.example
*.dump
EOF
```

4. ランチャー（`~/.trace/bin/trace`）を作る

```bash
trace init --yes --mcp-client claude-code --scope project --skip-hooks --skip-claude-md --skip-app
```

- オプションなしの `trace init` や `trace init --yes` は使いません。既定が Max で、第三者製のパッチツール tweakcc が含まれます。
- Standard のフックも入れません。フックは WSL の `~/.claude/` に書かれ、Windows 側で動く Claude Code からは読まれないためです。使い方の案内は `CLAUDE.md` の「trace-mcp」節で行います。

5. `.mcp.json` を、Windows 側から起動できる形にする（手順 4 で書き換わった場合も、この内容に戻す）

```json
{
  "mcpServers": {
    "trace": {
      "type": "stdio",
      "command": "wsl.exe",
      "args": ["-d", "Ubuntu-26.04", "--cd", "/home/user/ctg_1", "--", "/home/user/.trace/bin/trace", "serve"]
    }
  }
}
```

6. ctg_1 を索引に登録する

```bash
cd /home/user/ctg_1
trace add
trace list      # ctg_1 が「DB: ok」で表示されること
```

`.trace-mcp/`（trace-mcp が作るローカルの状態）は `.gitignore` に入れておきます。

7. Claude Code を開き直し、MCP サーバー `trace` を承認する

## 11. Laravel Boost の導入（trace-mcp と併用）

> ctg_1 では 2026-12-24 に導入済みです（`codebase_analysis.md` の A-0003）。新しい環境では、Livewire を導入した後に行います（`CLAUDE.md` Phase 4）。

| 観点 | Laravel Boost | trace-mcp |
|---|---|---|
| 見ているもの | 動いているアプリ（DB・ログ・ブラウザのエラー） | ソースコードの構造（依存関係・呼び出し・影響範囲） |
| 書き方の指針 | ガイドラインとスキル（Laravel 13、Livewire、AI SDK など） | なし |
| 動く場所 | Sail のコンテナの中 | WSL |

1. インストールする

```bash
cd /home/user/ctg_1
./vendor/bin/sail composer require laravel/boost --dev
```

リポジトリを取得した環境では `composer.json` に入っているので、`./vendor/bin/sail composer install` だけで済みます。

2. `boost.json` を作る（git には含めないので、環境ごとに作る）

```json
{
    "agents": ["claude_code"],
    "cloud": false,
    "guidelines": true,
    "mcp": true,
    "nightwatch": false,
    "sail": true
}
```

3. ガイドラインとスキルを生成する

```bash
./vendor/bin/sail artisan boost:install --guidelines --skills --no-interaction
git diff CLAUDE.md      # 末尾の Boost のブロックの外側が変わっていないこと
```

> **注意:** CLAUDE.md の説明文に、Boost のブロックのタグ（`<laravel-boost-guidelines>`）をそのまま書かないでください。次に実行したとき、そこから末尾までの手書きのルールが消えます。

`--mcp` は付けません。生成される設定は、Windows 側の Claude Code からは起動できないためです。

4. `.mcp.json` の `mcpServers` に `laravel-boost` があることを確認する（`trace` と並べて書く）

```json
"laravel-boost": {
  "type": "stdio",
  "command": "wsl.exe",
  "args": ["-d", "Ubuntu-26.04", "--cd", "/home/user/ctg_1", "--", "./vendor/bin/sail", "artisan", "boost:mcp"]
}
```

5. `.gitignore` を確認する。除外するのは `boost.json` と `.claude/skills/` です。`CLAUDE.md` と `.mcp.json` は除外しません。

6. Claude Code を開き直して `laravel-boost` を承認し、`/mcp` だけを入力して接続を確認する

---

## 12. OKF（Open Knowledge Format）の段階的導入方針（第 1〜4 段階実装済み）

> `/sources/14` の検討内容に基づき、**第 1 段階（OKF Export、D-0038）・第 2 段階（OKF Import・検証、D-0039）・第 3 段階（品質・鮮度管理、D-0040）・第 4 段階（意思決定の学習、D-0041）のすべてを実装済み** です。テーブルやグラフとの対応の詳細は `docs/prodact_ctg.md` §8 を参照してください。

### 12.1 基本方針と役割分担
OKF（Open Knowledge Format、v0.3）は、YAML frontmatter と Markdown 本文で構成される「知識を記述・交換するためのオープン仕様」であり、**データベースの代替技術ではありません**。ctg_1 では既存の PostgreSQL・pgvector・ノード/エッジテーブルを置き換えずに併用し、次のように役割を分担します。

| 層 / 技術 | 担当する役割 |
|---|---|
| **PostgreSQL（正本）** | 整合性（外部キー制約・トランザクション）、履歴、集計、予測と実行結果の比較蓄積 |
| **pgvector** | 埋め込みベクトルによる高速な意味検索 |
| **ノード / エッジ・判断レイヤ** | 因果・関係性種別の厳密な管理、判断の痕跡（`decision_traces`）と前例の追跡 |
| **OKF（YAML + Markdown）** | 人間と複数 AI Agent（Claude Code、Codex 等）が直接参照できる可読性・共有・移植性 |

### 12.2 OKF v0.3 の活用とサービス層の必要性
- **検証・鮮度属性と独自拡張**: OKF v0.3 の標準属性（`sources`、`verified`、`stale_after` 等）で出典・検証状態・鮮度を表し、`x-ctg-` などの独自拡張プレフィックス（`x-` 項目）にリスク・コスト・期待効果や判断根拠・関係性種別を構造化して記述します。これにより、人間と AI 双方の可読性と DB 側でのパース・数値集計を両立させます。
- **検証・同期サービス層の設置**: ファイル単体では外部キー制約やトランザクションが無く、ファイル数の増加に伴う検索劣化、リンク不整合、Embedding の再生成漏れ、AI Agent の直接編集による不整合が起きやすくなります。そのため、Laravel 側に **解析・属性バリデーション・リンク検証・DB/Embedding 同期・Agent 書き換え管理** を担うサービス層を設けます。
- **モデル再学習に頼らない継続的学習**: リスク・コスト・期待効果の予測値と実際の実行結果を PostgreSQL 上で紐づけて比較・蓄積し、乖離をもとに外部知識（OKF / ノウハウ）と評価ルールを改善することで、LLM 自体の再学習を行わずに説明可能性を保った継続的学習を目指します。

### 12.3 段階的導入ロードマップ（4 段階）
最初から双方向同期やファイル正本化を行うと開発負担と不整合リスクが高まるため、既存の ctg_1 を壊さず検索性能も維持できる **「DB を正本として OKF に出力する方式」** から段階的に導入します。

| 段階 | 内容 | 狙い・主な構成要素 |
|---|---|---|
| **第 1 段階: OKF Export（実装済み・D-0038）** | PostgreSQL を正本としたまま、ノウハウ・要約・関係性・判断根拠を OKF（YAML + Markdown）へ出力する | `ctg:export-okf` コマンドと詳細画面の「OKF 出力 / ダウンロード」から `storage/app/private/okf/` へ出力（`.gitignore` 対象） |
| **第 2 段階: OKF Import・検証（実装済み・D-0039）** | OKF ファイルを取り込み、Laravel サービス層で解析・検証して DB に反映する | `App\Services\Okf\*`（`OkfParser` / `OkfValidator` / `OkfDiff` / `OkfImporter`）、`ctg:validate-okf` / `ctg:import-okf` コマンド、`/okf/import` 画面 |
| **第 3 段階: 品質・鮮度管理（実装済み・D-0040）** | OKF の `sources`・`verified`・`stale_after` 属性を運用に組み込む | `knowhows` の `verified_at` / `verified_by` / `stale_after`、`KnowledgeQualityService`、`ctg:quality-check`、`/quality` 画面、`/ask` プロンプト連携 |
| **第 4 段階: 意思決定の学習（実装済み・D-0041）** | 予測値（リスク・コスト・期待効果）と実行結果を DB で比較・蓄積する | `assessment_outcomes`、`DecisionLearningService`、`ImpactAssessmentService` への過去教訓の自動注入（v11）、`ctg:learning-report`、`/learning` 画面、OKF `x-ctg-assessments[*].outcomes` 出力 |

### 12.4 導入を進める際の注意
- **正本は常に PostgreSQL に置く**: 第 1〜2 段階を通じて、検索・集計・整合性チェックの基準は DB とし、OKF は交換・共有・編集インタフェースとして位置づけます。
- **実装時の手順**: 各段階を実装する際は `contextGraph.md` に詳細仕様（出力先ディレクトリ、YAML スキーマ、`x-ctg-` 項目の定義、Artisan コマンドやサービス層の構成）を追記し、開発判断ログ（D-番号）を残してからマイグレーション・サービス実装・テストを行います。
