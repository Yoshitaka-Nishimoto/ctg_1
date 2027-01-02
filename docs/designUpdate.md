# `ctg_1` デザイン変更案（`designUpdate.md`）

- **作成日**: 2027-01-01
- **参考出典**: `/sources/43`「AIでのデザイン性を格段に上げる裏技７選！」（いまにゅのAIプログラミング塾 / ノウハウ `#255`〜`#262`）
- **対象**: `ctg_1`（Laravel 13 + Livewire + Tailwind CSS v4 / PC・スマホ両対応）

---

## 1. 出典（`/sources/43`）から取り入れる 7 つの原則

| # | 原則（裏技） | `ctg_1` への適用方針 |
|---|---|---|
| 1 | **モデル・ツールの分離**（`#255`, `#256`） | UI 案の探索はデザイン特化ツール/モデル（Gemini 3 / Google Stitch / v0）、Laravel・Livewire 実装はコード特化側で分離する。管理画面系は **shadcn/ui 系の制約あるコンポーネント規約** で統一する |
| 2 | **AI っぽい要素の明示的禁止**（`#257`） | 絵文字・過剰アイコン・グラデーション・不要アニメーション・英語圏既定フォント・多色使い（3 色超）・Mermaid 既定の紫を明示的に禁止リスト化する |
| 3 | **デザインシステム名の指定**（`#258`） | **Linear / Notion ライクな静謐なナレッジツール** ＋ **Apple Human Interface Guidelines（HIG）** の余白・視線誘導ルールを基準に統一する |
| 4 | **参考デザインのトンマナ参照**（`#259`） | Mobbin / Dribbble 等の参考スクショを使う場合も、レイアウトの丸パクリを避け「配色・余白比率・文字階層」のみを抽出する |
| 5 | **デザイン仕様の YAML 定義**（`#260`） | 配色・フォント・余白・禁止事項を **YAML 仕様** として正本化し、AI が新画面を追加してもトンマナがブレないようにする |
| 6 | **発散と収束（数の暴力）**（`#261`） | いきなり本番 Blade を書き換えず、主要画面の案を複数パターン発散させて比較・選定してから収束する |
| 7 | **ラフからディテールへ段階確定**（`#262`） | **モノクロ・ワイヤーフレーム（情報設計）→ 配色・タイポグラフィ → 共通コンポーネント化 → 全画面展開** の順で手戻りを防ぐ |

---

## 2. 現行 `ctg_1` UI の診断（改善ポイント）

現在の `ctg_1`（`/sources/43` 実画面を含む）は機能密度が高く実用的だが、7 つの原則に照らすと次の 5 点に明確な伸びしろがある。

1. **ヘッダナビの過密（10 項目横並び）**
   - 上部 1 行に 10 個のリンク＋バッジ＋ユーザー名＋ログアウトが並んでおり、PC 幅でも視線が散り、スマホ表示（Cloudflare Tunnel 経由）で折り返し・誤タップが起きやすい。
2. **英語圏既定フォント（`Instrument Sans`）の日本語フォールバック**
   - 日本語メインの知識管理ツールにもかかわらず、日本語フォント（`Noto Sans JP` 等）が明示指定されておらず、環境ごとに見出しと本文の太さ・文字詰めがばらつく。
3. **アクセント色の分散と Mermaid 既定の「AI っぽい紫」**
   - `zinc` ベースに対し `sky`（リンク・予想ボタン）・`amber`（レビュー・警告）・`rose`（タイムスタンプ・エラー）・`emerald`（成功）が同じ強さで混在し、さらに Mermaid 図がデフォルトの紫（`#ececff`）で描画されている。
4. **縦長 1 カラムの単調さ（情報階層の弱さ）**
   - `/sources/43` のような詳細画面が `max-w-5xl` の縦 1 列（約 3,800px）に同質の白カードで並ぶため、「今すぐ判断すべき情報（TL;DR・レビュー待ち・予想）」と「参照用データ（ノウハウ詳細・根拠）」のメリハリが弱い。
5. **UI コンポーネントの非統一**
   - ボタン・バッジ・カード・タブの Tailwind クラスが各 `⚡*.blade.php` に直書きされており、画面ごとに微妙な余白や角丸のブレが起きやすい。

---

## 3. `ctg_1` デザイン仕様（YAML 正本案 / 裏技 5）

今後 AI に画面生成・修正を依頼する際の基準となるトークン定義案（実装時は `docs/design_tokens.yaml` として独立ファイル化し、プロンプトから参照させる）。

```yaml
design_system:
  name: "ctg_1 Quiet Knowledge Workspace"
  reference_systems:
    - "Apple Human Interface Guidelines (clarity, deference, depth)"
    - "Linear / Notion (low-noise monochrome workspace for dense Japanese text)"
  component_style: "shadcn/ui-inspired flat bordered surfaces"

forbidden_elements:
  - "絵文字の装飾利用（見出し・ボタン・カード内）"
  - "背景グラデーション・派手なドロップシャドウ"
  - "意味のないホバー拡大・バウンス等の過剰アニメーション"
  - "Mermaid デフォルトの紫テーマ（#ececff）"
  - "英語圏デフォルトフォントのみ（Inter / Arial / Instrument Sans 単独）"
  - "1 画面内での 4 色以上の強調色混在"

typography:
  sans_ja: '"Noto Sans JP", "Hiragino Kaku Gothic ProN", "Yu Gothic", sans-serif'
  mono: '"JetBrains Mono", ui-monospace, SFMono-Regular, monospace'
  line_height:
    heading: 1.35
    body_ja: 1.75
  scale:
    page_title: "22px / font-semibold / tracking-tight"
    section_title: "16px / font-semibold"
    body: "14px〜15px"
    meta_badge: "12px"

palette:
  # 3 色ルール: ベース(Neutral) + プライマリアクセント(1色) + 意味色(Semanticは控えめに)
  light:
    canvas: "#FAFAFA"        # 全体背景 (zinc-50)
    surface: "#FFFFFF"       # カード面
    surface_subtle: "#F4F4F5" # 補助面 (zinc-100)
    border: "#E4E4E7"        # 1px 罫線 (zinc-200)
    text_primary: "#18181B"  # 本文 (zinc-900)
    text_secondary: "#52525B" # 補助 (zinc-600)
    text_muted: "#71717A"    # メタ情報 (zinc-500)
    accent: "#0F172A"        # プライマリボタン (slate-900)
    link: "#0369A1"          # リンク統一色 (sky-700)
  dark:
    canvas: "#09090B"
    surface: "#111113"
    surface_subtle: "#18181B"
    border: "#27272A"
    text_primary: "#F4F4F5"
    text_secondary: "#A1A1AA"
    accent: "#F4F4F5"
    link: "#38BDF8"
  semantic:
    # 面積を最小限（小さなドット・薄い枠・文字色）に抑え、全面塗りを避ける
    success: "emerald (検証済み・Go)"
    warning: "amber (レビュー待ち・未検証チャット)"
    danger: "rose (矛盾・鮮度切れ・エラー)"

layout:
  desktop: "左固定サイドバー (220px) + メイン領域 (max-w-6xl)"
  mobile: "上部コンパクトバー + 下部/ドロワーナビゲーション"
  card_radius: "10px (rounded-xl よりやや引き締めた rounded-lg 統一)"
  section_gap: "24px"

mermaid_theme:
  theme: "base"
  themeVariables:
    primaryColor: "#F4F4F5"
    primaryBorderColor: "#A1A1AA"
    primaryTextColor: "#18181B"
    lineColor: "#71717A"
    secondaryColor: "#FFFFFF"
    tertiaryColor: "#FAFAFA"
```

---

## 4. 主要画面の具体的なデザイン変更案

### 4.1 共通レイアウト・ナビゲーション（[app.blade.php](file://///wsl.localhost/Ubuntu-26.04/home/user/ctg_1/resources/views/layouts/app.blade.php)）
- **PC（`lg:` 以上）**: 上部 10 項目の横並びを廃止し、**左サイドバー（220px）** に 3 グループで整理する：
  - **収集・検索**: 取り込み（`/`）・ノウハウ（`/knowhows`）・質問（`/ask`）
  - **意思決定・市場**: 市場調査（`/research`）・レビュー（`/review` + バッジ）・学習・実績（`/learning`）
  - **管理**: 品質・鮮度（`/quality` + バッジ）・関係語彙（`/relations`）・AI使用量（`/ai-usage`）・メンテ（`/maintenance` + OKF 差分バッジ）
- **スマホ（`< lg`）**: 上部に「`ctg_1`＋メニュー開閉ボタン」、よく使う 4 画面（取り込み・市場調査・質問・メンテ）を下部固定バーに配置し、Antigravity スマホ版と併用しやすい片手操作にする。

### 4.2 出典詳細画面（`/sources/{id}` 例: `/sources/43`）
- **2 カラム構成（PC）**:
  - **左メイン（約 68%）**: 要約（TL;DR を左アクセント線付きコールアウトで強調）・重要論点・抽出ノウハウ一覧
  - **右スティッキーサイド（約 32%）**: 動画サムネイル・分析ステータス・ジャンル変更・OKF 出力・レビュー待ちアラート・費用/リスク/利益予想パネル
- これにより、現在の 3,800px 縦長スクロールを大幅に短縮し、記事を読みながら横で予想や OKF 操作ができる。

### 4.3 市場調査画面（`/research`）
- 10 件以上の市場候補を比較するテーブルは、**根拠スコアを横ミニバー＋数値** で視認性を高め、未検証チャット・矛盾の警告を控えめなドットバッジに統一。
- 詳細パネルはタブ（`概要・ソース` / `ペイン・競合` / `市場調査ブリーフ`）で切り替え、1 画面の情報過多を防ぐ。

### 4.4 Mermaid 図解のテーマ統一
- [app.blade.php](file://///wsl.localhost/Ubuntu-26.04/home/user/ctg_1/resources/views/layouts/app.blade.php) の `mermaid.initialize()` でデフォルトの紫テーマを廃止し、上記 YAML の `mermaid_theme`（モノクロ＋ニュートラルグレー枠）を適用する。これだけで「AI っぽさ」が大きく減る。

### 4.5 共通 Blade コンポーネント化（shadcn/ui 方針）
各ページに直書きしている UI パーツを `resources/views/components/ui/` に切り出し、全画面の見た目を自動統一する：
- `<x-ui.card>` / `<x-ui.button variant="primary|secondary|ghost|danger">` / `<x-ui.badge tone="neutral|success|warning|danger">` / `<x-ui.section-header>`

---

## 5. 段階的な進め方（裏技 6・7 に沿った安全ロードマップ）

いきなり全画面を作り直さず、手戻りを防ぐ 4 段階で進める。

| Phase | 内容 | 目的・成果物 |
|---|---|---|
| **Step 1: 仕様確定 & 即効改善** | `docs/design_tokens.yaml` 作成、`Noto Sans JP` 読み込み、Mermaid 紫テーマのモノクロ化 | 既存レイアウトを壊さず「フォント」と「AI っぽい紫」を即日解消 |
| **Step 2: ワイヤーフレーム比較（発散→収束）** | 共通レイアウト（左サイドバー）と `/sources/{id}` 2 カラムのモノクロ試作を 2〜3 案比較して決定 | 装飾前に情報設計とスマホ操作性を確定 |
| **Step 3: 共通コンポーネント導入** | `resources/views/components/ui/`（card / button / badge / tabs）を作成し、レイアウト・`/maintenance`・`/research` に適用 | 今後の新画面でもデザインが崩れない土台を構築 |
| **Step 4: 全画面展開 & 仕上げ** | `/`・`/sources/{id}`・`/knowhows/{id}`・`/review`・`/ask` へ順次展開、ライト/ダーク両モード＋スマホ実機確認 | アプリ全体の統一感と視認性を完成 |

---

## 6. 次に決めること

1. **Step 1（即効改善：日本語フォント `Noto Sans JP` 適用 ＋ Mermaid の脱・紫テーマ化 ＋ `docs/design_tokens.yaml` 作成）** からすぐ着手するか？
2. **共通レイアウト**: PC は「左固定サイドバー」への切り替えで進めてよいか？（スマホはドロワー＋下部バー）
3. **優先して綺麗にしたい画面**: `/sources/{id}`・`/research`・`/`（取り込み一覧）のうち、最初に重点刷新したい画面はどれか？
