---
name: send-tunnel-url
description: >-
    WSL2 で稼働中の Cloudflare Quick Tunnel（cloudflared）の公開 URL を自動取得し、
    Gmail プラグイン経由で nisimo240@gmail.com へメール送信するスキル。
    「トンネルURLをメールして」「スマホにURLを送って」などの依頼時に使用する。
---

# send-tunnel-url

WSL2 上で動作している `cloudflared tunnel --url http://localhost:8081` の現在の公開 URL を自動取得し、Antigravity の **Gmail プラグイン**（`gmail` CLI）を使って `nisimo240@gmail.com` へ送信します。

## 手順

### 1. 稼働中の `cloudflared` から公開 URL を取得する
WSL2（`Ubuntu-26.04`）のメトリクスエンドポイント `http://127.0.0.1:20241/quicktunnel` から現在のホスト名を取得します（PowerShell から実行、サンドボックスでブロックされた場合は `BypassSandbox: true`）：

```powershell
wsl -d Ubuntu-26.04 -- bash -lc "curl -s --max-time 3 http://127.0.0.1:20241/quicktunnel"
```

レスポンス例：`{"hostname":"xxxx-xxxx.trycloudflare.com"}`
→ 公開 URL は `https://xxxx-xxxx.trycloudflare.com` になります。

※ 取得できない場合は `pgrep -af cloudflared` で起動有無を確認し、未起動ならユーザーに `cloudflared tunnel --url http://localhost:8081` の起動を案内してください。

### 2. メール本文ファイルを UTF-8 で一時作成する
Windows 環境の `gmail` CLI 制約（複数行の `--body` は途中で切れる）に従い、会話の `scratch/` ディレクトリに UTF-8 で Markdown ファイル（例: `tunnel_url_email.md`）を作成します：

```markdown
ctg_1 の現在の公開 URL です。スマホからそのままアクセスできます。

- **トップ**: https://<hostname>
- **市場調査**: https://<hostname>/research
- **メンテ**: https://<hostname>/maintenance
```

### 3. Gmail プラグインで送信する
送信先・件名・URL をユーザーに確認したうえで（またはユーザーが明示的に送信を指示している場合はそのまま）、`gmail` CLI で送信します：

```powershell
gmail mutate send --to nisimo240@gmail.com --subject "ctg_1 外部アクセスURL (Cloudflare Tunnel)" --md --body-file "<scratch_dir>\tunnel_url_email.md"
```

権限エラーが出た場合は、エラー出力の指示どおり `ask_custom_permission` で `gmail.send({"id":"*"})` を取得してから再実行してください。
