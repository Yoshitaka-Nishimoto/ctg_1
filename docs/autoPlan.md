# LINE Messaging API × スマホ版 Antigravity 自動化設計書（案）

- **作成日**: 2026-12-31
- **対象事業**: フリーランス市場調査代行事業（ソロプレナー運営）
- **基盤アプリ**: `ctg_1`（Laravel 13 / PostgreSQL + pgvector / `MarketResearch` モジュール）
- **ステータス**: 設計案（Draft）

---

## 1. 目的と基本方針

ソロプレナーが市場調査代行事業を 1 人で回す際、調査実務（`ctg_1`）以外の **事務作業（ヒアリング・進捗連絡・契約/取引条件明示・インボイス請求・補助金証憑管理・リピート案内）** が最大のボトルネックになる。

本設計では、すでに保有している **LINE 公式アカウント（Messaging API）** と **スマホ版 Antigravity** を `ctg_1` に接続し、以下を実現する。

1. **客先との接点を LINE に集約**: 問い合わせ・ヒアリング・進捗通知・納品案内・リマインドを自動化。
2. **運営者（自分）はスマホ中心で判断だけ行う**: 新規案件・AI 分析完了・納期/入金アラートを自分の LINE へ通知し、外出先からスマホ版 Antigravity で調査指示・レビュー・送付承認を行う。
3. **金銭・法務の最終送信は必ず人間承認（Human-in-the-Loop）**: 見積書・取引条件書・適格請求書（インボイス）・最終納品は AI/システムがドラフトを作成し、運営者が承認した後にのみ客先へ送信する（`ctg_1` の `decision_traces` 原則に準拠）。

---

## 2. システム全体構成

### 2.1 アーキテクチャ図

```mermaid
flowchart LR
    C["客先<br/>(LINE アプリ)"] <--> LP["LINE Platform<br/>(Messaging API)"]
    O["運営者<br/>(LINE + スマホ版 Antigravity)"] <--> LP
    O -->|"調査指示・承認"| CTG

    LP <-->|"HTTPS Webhook / Push"| CF["Cloudflare Tunnel<br/>(テスト: trycloudflare.com<br/>本番: 独自ドメイン)"]
    CF <--> CTG["ctg_1 (Laravel 13 / WSL2 Sail)<br/>・LINE Webhook / 通知サービス<br/>・MarketResearch (/research)<br/>・帳票/インボイス生成<br/>・Scheduler / Queue Worker"]
    CTG <--> DB[("PostgreSQL + pgvector<br/>research_themes / research_orders<br/>line_contacts / decision_traces")]
```

### 2.2 外部公開の運用方針（ポート開放・`nip.io` 不要）
LINE Messaging API の Webhook は **有効な SSL 証明書を持つ HTTPS（ポート 443）の公開 URL** が必須のため、ローカル IP（`192.168.0.7.nip.io`）ではなく **Cloudflare Tunnel** を採用する。

| フェーズ | 公開方式 | 特徴 |
|---|---|---|
| **開発・疎通テスト** | `cloudflared tunnel --url http://localhost:8081` | 無料・登録不要・即座に HTTPS URL を発行。`Ctrl+C` で即時停止可能 |
| **本番・常時運用** | Cloudflare Named Tunnel ＋ 独自ドメイン（例: `api.example.com`） | 固定 URL・自動 HTTPS・自宅ルーターのポート開放不要・無料枠で運用可能 |

---

## 3. 自動化する事務作業と業務フロー

### 3.1 エンドツーエンド業務フロー

```mermaid
sequenceDiagram
    participant Client as 客先 (LINE)
    participant CTG as ctg_1 (Webhook/Queue)
    participant Op as 運営者 (LINE / Antigravityスマホ)

    Client->>CTG: 1. 問い合わせ・ヒアリング回答
    CTG->>Op: 2. 新規案件通知（要約・希望納期・予算）
    Op->>CTG: 3. スマホから見積・取引条件書を承認
    CTG->>Client: 4. 見積書・取引条件書（フリーランス新法対応）送付
    Client->>CTG: 5. 発注確定メッセージ
    CTG->>CTG: 6. research_themes 自動作成・調査開始
    CTG->>Client: 7. 進捗自動通知（受注完了 / 中間報告）
    CTG->>Op: 8. AI 調査・ブリーフ生成完了通知
    Op->>CTG: 9. スマホ版 Antigravity で確認・納品承認
    CTG->>Client: 10. 調査レポート・納品書を送付
    Client->>CTG: 11. 検収完了
    Op->>CTG: 12. 適格請求書（インボイス）発行承認
    CTG->>Client: 13. インボイス送付（支払期日前リマインド付）
```

### 3.2 4 つの自動化領域

#### 領域 A: 問い合わせ・一次ヒアリング・案件登録
- LINE リッチメニューから「市場調査の相談」を選ぶと、必要な 5 項目（① 調査したい市場/テーマ、② 想定ターゲット、③ 知りたいこと、④ 希望納期、⑤ 補助金利用の有無）を順に回収。
- 回収完了時に `research_orders` と `research_themes`（ステータス `exploring`）を自動作成し、運営者 LINE へプッシュ通知。

#### 領域 B: ステータス連動の自動通知（客先 / 運営者）
| トリガー | 客先 LINE への通知 | 運営者 LINE への通知 |
|---|---|---|
| 新規問い合わせ受信 | 受付完了メッセージ | 要約・顧客名・希望納期を即時通知 |
| 受注確定（`ordered`） | 受注完了・取引条件書・スケジュール案内 | 案件開始確認 |
| 調査進行中（`researching`） | 中間ステータス通知（任意 ON/OFF） | `ctg_1` の分析完了・`/review` 未裁定件数通知 |
| 納期 3 日前（日次バッチ） | — | 納期アラート（残日数・進捗ステータス） |
| 納品完了（`delivered`） | レポート閲覧/DL リンク・検収依頼 | 納品記録完了 |
| 支払期日 2 日前 / 超過 | 支払期日のご案内（超過時は丁寧なリマインド） | 未入金アラート |

#### 領域 C: フリーランス新法・インボイス・電子帳簿保存法対応
- **取引条件の明示（フリーランス新法）**: 受注確定時に業務内容・報酬額・支払期日（受領から 60 日以内）・納品方法を記載した取引条件書 PDF を自動生成。
- **インボイス（適格請求書）**: 検収完了後、登録番号（`T` + 13 桁）・取引年月日・品目・税率ごとの対価/消費税額・振込先を自動埋め込みした PDF を生成（または freee / マネーフォワード / Misoca API 連携）。運営者がスマホで確認・承認ボタンを押すと客先へ送付。
- **電子帳簿保存法**: 発行・受領 PDF を `storage/app/private/billing/YYYY/YYYYMMDD_{顧客名}_{金額}_{種別}.pdf` 形式で自動保存し、検索要件（日付・金額・取引先）を DB に保持。

#### 領域 D: 補助金チェック ＆ 60 日後の定点観測リピート
- **補助金利用案件**: `subsidy_name`（例: 小規模事業者持続化補助金）・`subsidy_grant_date`（交付決定日）・`subsidy_deadline`（実績報告締切）を管理し、「交付決定日より前の発注日になっていないか」「見積・発注・納品・請求・振込の金額が一致しているか」を自動チェック。締切 30/14/3 日前に運営者 LINE へ警告。
- **60 日後のリピート案内**: `ctg_1` の鮮度管理（D-0049: `競合・代替手段`・`価格・支払意欲` は 60 日で鮮度切れ）と連動し、納品から 60 日後に運営者 LINE へ「〇〇社様の市場データ鮮度切れ → 定点観測アップデート提案ドラフト」を通知。

---

## 4. データモデル設計（案）

既存の `research_themes`・`decision_traces` に追加する 3 テーブル構成。

```mermaid
erDiagram
    line_contacts ||--o{ research_orders : "orders"
    research_themes ||--o| research_orders : "linked_theme"
    line_contacts ||--o{ line_messages : "messages"
    research_orders ||--o{ line_messages : "related_messages"

    line_contacts {
        bigint id PK
        varchar line_user_id UK
        varchar role "client | operator"
        varchar display_name
        varchar company_name
        varchar email
        varchar conversation_state
        jsonb draft_inquiry
    }

    research_orders {
        bigint id PK
        bigint line_contact_id FK
        bigint research_theme_id FK
        varchar order_code UK
        varchar status "inquiry|quoted|ordered|researching|delivered|invoiced|paid"
        integer fee_yen
        integer tax_rate "10"
        date due_date
        varchar subsidy_name
        date subsidy_grant_date
        date subsidy_deadline
        varchar invoice_number
        timestamptz invoiced_at
        date payment_due_date
        timestamptz paid_at
    }

    line_messages {
        bigint id PK
        bigint line_contact_id FK
        bigint research_order_id FK
        varchar direction "in | out"
        varchar message_type
        jsonb payload
        varchar line_message_id
        timestamptz created_at
    }
```

- `decision_traces` には `action` として `line.notify` / `order.status_change` / `invoice.issue` を追記記録し、いつ・なぜ通知や請求を行ったかの監査ログを残す。

---

## 5. Laravel 実装設計（`ctg_1` への組み込み）

### 5.1 環境変数（`.env` / `config/line.php`）
```env
LINE_CHANNEL_SECRET=
LINE_CHANNEL_ACCESS_TOKEN=
LINE_OPERATOR_USER_ID=          # 運営者自身の LINE userId（アラート送信先）
INVOICE_REGISTRATION_NUMBER=    # 適格請求書発行事業者登録番号 (T + 13桁)
INVOICE_ISSUER_NAME=
INVOICE_BANK_INFO=
```

### 5.2 ルート・クラス構成
| 種別 | パス / クラス名 | 役割 |
|---|---|---|
| Webhook ルート | `POST /api/line/webhook` | CSRF 除外。署名検証後に `ProcessLineWebhookJob` を即時ディスパッチして HTTP 200 返却 |
| Middleware | `App\Http\Middleware\VerifyLineSignature` | `hash_hmac('sha256', $body, $secret, true)` の Base64 と `X-Line-Signature` を `hash_equals()` で検証 |
| API クライアント | `App\Services\Line\LineMessagingClient` | Reply API / Push API / Flex Message 送信、`line_messages` への記録 |
| 自動化サービス | `App\Services\Line\LineAutomationService` | ヒアリング対話状態遷移、運営者/客先ステータス通知 |
| 帳票サービス | `App\Services\Billing\InvoiceDocumentService` | 見積書・取引条件書・納品書・適格請求書（インボイス）PDF 生成と電帳法準拠保存 |
| 定期バッチ | `App\Console\Commands\SendOrderAlertsCommand` | 納期 3 日前・支払期日 2 日前・補助金締切・納品 60 日後リピート通知（毎日 09:00 実行） |
| 管理画面 | `resources/views/pages/⚡orders.blade.php` (`/orders`) | 案件一覧・承認ボタン（見積送付 / 納品 / インボイス発行 / 入金消込）・LINE 履歴閲覧 |

---

## 6. セキュリティ・運用ガードレール

1. **Webhook 署名検証の徹底**: `X-Line-Signature` が不一致のリクエストは即座に `401` で拒否し、処理しない。
2. **Webhook の即時応答（非同期キュー）**: LINE Platform はタイムアウトが厳しいため、Webhook コントローラ内では重い処理（AI 呼び出し・PDF 生成）を行わず、既存の Sail `queue` ワーカーへジョブを投げる。
3. **誤送信防止（承認ゲート）**: 客先への見積・納品・請求書送信は、必ず運営者の明示操作（`/orders` の承認ボタン、または運営者 LINE からの確認コマンド）を必須にする。
4. **個人情報の分離**: 客先の氏名・連絡先・契約金額は `line_contacts` / `research_orders` に隔離し、AI 要約や `knowhows`・OKF エクスポートには混入させない。
5. **送信失敗のリトライとログ**: LINE API のレート制限・一時エラー時は Laravel Queue の指数バックオフで再試行し、全送受信を `line_messages` に残す。

---

## 7. 段階的実装ロードマップ

| Phase | スコープ | 目安 | ゴール |
|---|---|---|---|
| **Phase A** | LINE Webhook 疎通 ＋ 運営者通知 | 1 日 | Cloudflare Tunnel 経由で Webhook 検証通過。自分の LINE に `ctg_1` からテスト通知・分析完了通知が届く |
| **Phase B** | 顧客ヒアリング ＋ `research_orders` ＋ 進捗通知 | 2〜3 日 | 客先 LINE からの問い合わせ → 自動ヒアリング → `/research` テーマ生成 → ステータス連動の客先/運営者通知 |
| **Phase C** | 取引条件書・インボイス半自動発行 ＋ 入金管理 | 2〜3 日 | `/orders` からスマホ承認で取引条件書・適格請求書 PDF を生成＆送付、支払期日リマインド自動化 |
| **Phase D** | 補助金チェック ＋ 60 日後リピート自動化 | 1〜2 日 | 補助金証憑の整合チェック・締切通知、60 日後の鮮度切れ連動リピート提案通知 |

---

## 8. 実装前に確認したい項目

1. **インボイス発行方式**: `ctg_1` 内で PDF を直接生成したいですか？それとも既存の会計ソフト（freee / マネーフォワード / Misoca 等）の API と連携したいですか？
2. **Phase A の着手**: まず **Phase A（`config/line.php` + 署名検証付き `/api/line/webhook` + 運営者 LINE テスト送信コマンド）** から実装して、Cloudflare Tunnel で疎通確認しますか？
