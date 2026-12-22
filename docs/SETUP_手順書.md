# ctg_1 構築手順書（Context Graph × YouTube ノウハウ蓄積システム）

対象環境: Windows 11 / WSL2 Ubuntu 26.04 / Docker（Laravel Sail）/ Laravel 13 / PostgreSQL + pgvector / Livewire / Apache2（WSL 側でリバースプロキシ）/ graphify / Claude Code + VS Code

この手順書は **人間が行う作業【人間】** と **Claude Code（agent）が行う作業【agent】** に分かれています。
agent 側の詳細手順・完了条件はプロジェクト直下の `CLAUDE.md`、設計の中心は `contextGraph.md` にあります。

---

## 0. システム概要

### 0.1 何を作るか
ユーザーが YouTube の URL を入力すると、システムが

1. 動画のメタデータと字幕（文字起こし）を取得し
2. Claude で日本語の要約と「ノウハウ（再利用できる知見）」を抽出し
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
| **開発のコンテキストグラフ** | `graphify-out/`（graphify が生成）+ `contextGraph.md` の開発判断ログ | コード構造の知識グラフ + 「なぜこの設計にしたか」の記録 | Claude Code（開発 agent）と開発者 |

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

### 2.4 graphify（開発用コンテキストグラフ）

```bash
pipx ensurepath
source ~/.bashrc
pipx install graphifyy          # PyPI 名は graphifyy（y が 2 つ）。コマンド名は graphify
graphify install                # Claude Code に /graphify スキルを登録（~/.claude/skills/graphify/）
graphify --help
```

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
| 4 | Laravel AI SDK・Livewire 導入 | **`.env` に API キーを記入** |
| 5 | DB スキーマ（コンテキストグラフ）作成 | なし |
| 6 | 取り込みパイプライン（キュージョブ + AI エージェント） | なし |
| 7 | Livewire 画面 | なし |
| 8 | テスト（AI はフェイク） | なし |
| 9 | graphify で開発グラフを作成、`graphify claude install` | 任意で確認 |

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
3. ステータスが `queued → fetching → segmenting → summarizing → linking → done` と進む。
4. 動画詳細ページで、日本語要約・ノウハウ一覧（タイムスタンプ付きリンク）・関連ノウハウ（エッジ）が表示される。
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
# コード変更後の開発グラフ更新: Claude Code で「/graphify .」（キャッシュにより変更分だけ再処理）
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
| graphify: command not found | `pipx ensurepath` の後にシェルを開き直す |
| キューが進まない | queue:work が動いているか、`storage/logs/laravel.log` と `failed_jobs` テーブルを確認 |

---

## 9. 注意事項

- YouTube の利用規約を守り、取得した字幕・要約は個人／社内のナレッジ用途に留めてください。
- `.env`（API キー）は git にコミットしないでください（Laravel の `.gitignore` で除外済み）。
- graphify は文書や画像の解析にモデル API を使います。コードは tree-sitter でローカル解析されます。社外秘ファイルを含むフォルダで実行する前に、対象を確認してください。
