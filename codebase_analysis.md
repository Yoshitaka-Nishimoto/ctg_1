### A-0001: graphify を撤去し、開発用のコード索引を trace-mcp に一本化する（D-0032 を置き換え）
- 日付 / 判断者: 2026-12-24 / human（撤去の決定）+ Claude（実施）
- 文脈: D-0033 で trace-mcp を導入したあと、graphify と併存していた。同じ目的の案内が 2 つあると、どちらを先に使うかが矛盾する。人間が一本化を指示した。
- 決定:
  1. graphify の本体（pipx の `graphifyy`）、WSL の `~/.claude/skills/graphify/` と `~/.claude/CLAUDE.md`（graphify の記述だけだった）、`graphify-out/`、`.graphifyignore`、`.claude/settings.json`（graphify のフックだけだった）を削除した。
  2. CLAUDE.md の環境・ルール 5・ルール 9・Phase 1・Phase 9・進捗・末尾の節を trace-mcp 用に書き換えた。
  3. trace-mcp の誘導はプロジェクトの CLAUDE.md の節だけで行い、ガードフックは入れない（D-0033 の決定 4 を確定）。
  4. アプリの設計判断は `contextGraph.md` §9（D-番号）、コード索引や開発ツールの判断は本ファイル（A-番号）に記録し、trace の `remember_decision` は使わない。
- 却下した案: 併用する案（案内が矛盾し、索引を 2 つ保守することになる）。
- 影響: 上記のファイルと §2 の図、`.gitignore`、`docs/SETUP_手順書.md`（§10 は実際に行った移行手順に合わせた）。graphify で得ていた文書からの意味抽出（D-0032 の結果 3 のような、文書の食い違いの検出）はなくなる。過去のグラフは git の履歴（707bef5）に残る。

### A-0002: trace-mcp と `/trace:state`・`/trace:debug` の使い方を決める
- 日付 / 判断者: 2026-12-24 / human（使い方を記録する指示）+ Claude（動作確認と使い分けの案）
- 文脈: A-0001 で trace-mcp に一本化し、Claude Code から MCP サーバー `trace` に接続できた。trace-mcp はツールのほかに、`/trace:...` で呼ぶプロンプト（定型の依頼文を Claude に送るショートカット）を提供する。3.48.1 で実際に試したところ、プロンプトによって役に立つ度合いが違ったため、使い分けを決めておく。
- 決定:
  1. **ふだんは普通の言葉で頼む。** クラス名・メソッド名を入れる（日本語の「レビュー 承認」で検索すると 0 件だった）。

     | 知りたいこと | 使うツール | 頼み方の例 |
     |---|---|---|
     | 場所を探す | `search` | 「trace で DecisionRecorder を検索して」 |
     | ファイルの構成 | `get_outline` | 「ReviewService.php の構成を見せて」 |
     | 1 つの処理の中身 | `get_symbol` | 「EdgeWriter の中身を見せて」 |
     | 使われている場所 | `find_usages` | 「PolicyGate を使っている場所を調べて」 |
     | 呼び出し関係 | `get_call_graph` | 「LinkKnowhowsJob の handle の呼び出し関係を調べて」 |
     | 変更の影響 | `get_change_impact` | 「DecisionTrace を変えたときの影響を調べて」（テストの対応付けは当てにしない） |

  2. **接続の確認は `/mcp` だけを入力する。** 後ろに文章を付けるとエラーになる。一覧での名前は `trace-mcp` ではなく `trace`。`.mcp.json` を変えたときは、新しい会話を開く。
  3. **プロンプトの引数は空白で区切られる。** 1 つの引数の中には空白を入れず、「、」などでつなぐ（引用符で囲めるかは公式ドキュメントに記載がない）。
  4. **`/trace:state` は、何段階もある作業や、会話をまたぐ作業に使う。** 1 回で終わる小さな修正には使わない。
     - 書式: `/trace:state <目標> [作業ID] [手順をカンマ区切りで]`
     - 例: `/trace:state レビュー画面の絞り込みを改善する review-filter 調査,実装,テスト`
     - 作業 ID は省略できるが、後から呼び出せるように付ける。
     - 開始後の頼み方: 「review-filter の state を読んで続きから進めて」「before-refactor という名前でチェックポイントを保存して」「この方法は失敗と記録して、before-refactor に戻して」「state の一覧を見せて」。
     - 戻るのは作業の記録だけで、コードは戻らない。大きな変更の前には git でコミットする。
     - 記録は `~/.trace/state.db`（手元だけ。git に入らない）に残る。作業の進み具合だけを書き、判断は `contextGraph.md` §9 か本ファイルに書く（A-0001 の決定 4）。
  5. **`/trace:debug` は当面使わず、普通の言葉で頼む。**
     - 書式: `/trace:debug <不具合の説明> [ルート]`
     - 例: `/trace:debug レビューで承認してもエッジが作成されない /review`
     - 理由: 本来は関連コードと呼び出し関係を添えて調査を頼む機能だが、3.48.1 では何も付かない。検索結果は `items` に入るのに、`debug` が `symbols` を読むため（trace-mcp 側の不具合）。
     - 代わりの頼み方: 「レビューで承認してもエッジが作成されません。trace で ReviewService と EdgeWriter の呼び出し関係を調べて、原因を特定してください。修正はまだしないでください。」
     - trace-mcp を更新したら試し直し、関連コードが付くようになっていれば、この決定を見直す。
- 却下した案: 不具合の調査を `/trace:debug` から始める案（関連コードが付かず、普通に頼むのと変わらない）。すべての作業で `/trace:state` を使う案（小さな修正では記録の手間のほうが大きい）。設計判断も state に残す案（手元にしか残らず、記録先が分かれる）。
- 影響: 本項目のみ。コードと設定の変更はない。

### A-0003: Laravel Boost を trace-mcp と併用して導入する（D-0008 の「導入しない」を置き換え）
- 日付 / 判断者: 2026-12-24 / human（採用と役割分担の方針）+ Claude（導入方法と動作確認）
- 文脈: 人間が、Boost（動いているアプリを見る）と trace-mcp（コードの構造を見る）は機能がほとんど重ならず補い合うと判断し、併用を指示した。D-0008 では CLAUDE.md が上書きされることを心配して導入しなかったが、現在の Boost は `<laravel-boost-guidelines>` ブロックの中だけを書き換える。
- 確認した結果（laravel/boost 2.11.2）:
  1. CLAUDE.md の手書き部分は変わらず、末尾にブロックが追加された。テストは 92 件すべて成功した。
  2. `database-query` は読み取り専用。`DELETE` は事前に拒否され、`SELECT nextval(...)` も DB の読み取り専用トランザクションで拒否された。任意の PHP を実行する Tinker ツールは既定で無効。
  3. Laravel AI SDK のガイドラインは Boost 本体にはないが、`laravel/ai` にスキル `ai-sdk-development` が同梱されていて、Boost がインストールした。`laravel/fortify` のスキルも同様。
  4. テストは PHPUnit なので、`pest-testing` ではなく `testing-best-practices` が入った。
  5. **CLAUDE.md の説明文に開始タグの文字列を書くと、手書きのルールが消える。** 導入作業中に、説明文に書いたタグから末尾の終了タグまでが置き換わり、Phase 5 以降が消えた（コミット前に気づき、控えから復元した）。Boost が最初に見つけた開始タグから置き換えるため。CLAUDE.md にはタグの文字列を書かず、実行後に差分を確認する。
  6. `search-docs` は、導入時点では Laravel 側のサーバーが HTTP 500 を返し、使えなかった（Boost を通さず直接送っても同じ）。
- 決定:
  1. 開発用の依存（`--dev`）として入れ、`boost:install --guidelines --skills` でガイドラインとスキルだけを生成する。Laravel Cloud のスキルは使わないので外す（`boost.json` の `cloud: false`）。
  2. MCP サーバーは `.mcp.json` に `laravel-boost` として登録し、`wsl.exe` 経由で `./vendor/bin/sail artisan boost:mcp` を起動する（D-0033 と同じ理由。DB はコンテナの中にあるので Sail を通す）。
  3. `CLAUDE.md` と `.mcp.json` は git に含める。生成物の `boost.json` と `.claude/skills/` は除外し、`boost.json` の内容は `docs/SETUP_手順書.md` §11 に書いておく。
  4. 記録先の役割分担は `contextGraph.md` §2.1 のとおりとする。
  5. ブロックの内容と手書きのルールが食い違うときは、手書きのルールを優先する。CLAUDE.md の「API を推測で書かない」ルールは残す。
- 却下した案: `claude mcp add -s local ... ./vendor/bin/sail artisan boost:mcp` で登録する案（Windows 側の Claude Code から Linux のスクリプトを起動できず、設定も個人の環境にしか残らない）。`boost:install --mcp` に任せる案（同じ理由で起動できない設定になる）。CLAUDE.md を git から除外する案（手書きの正本が履歴から外れる）。Tinker ツールを有効にする案（確認なしにデータを変えられる）。
- 影響: `composer.json`・`composer.lock`、`.mcp.json`、`.gitignore`、`CLAUDE.md`、`contextGraph.md`（§2.1、D-0008 の追記）、`docs/SETUP_手順書.md`。ローカル環境の画面には、ブラウザのエラーを `storage/logs/browser.log` に記録するスクリプトが入る（`.env` の `BOOST_BROWSER_LOGS_WATCHER=false` で止められる）。
