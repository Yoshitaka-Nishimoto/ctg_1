#!/usr/bin/env bash
# ctg_1 Cloudflare Quick Tunnel launcher with automatic LINE Messaging API push notification.
# Usage:
#   ./scripts/tunnel.sh                  # Start cloudflared (if not running) and push URL to LINE
#   ./scripts/tunnel.sh --push-only      # Push currently running tunnel URL to LINE without starting
#   ./scripts/tunnel.sh --url=https://... --push-only

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
ENV_FILE="${PROJECT_DIR}/.env"
TARGET_URL="${CTG_TUNNEL_TARGET_URL:-http://localhost:8081}"
METRICS_ADDR="${CTG_TUNNEL_METRICS_ADDRESS:-127.0.0.1:20241}"
METRICS_URL="http://${METRICS_ADDR}/quicktunnel"

PUSH_ONLY=0
EXPLICIT_URL=""

for arg in "$@"; do
    case "$arg" in
        --push-only) PUSH_ONLY=1 ;;
        --url=*) EXPLICIT_URL="${arg#*=}" ;;
        *) echo "Unknown option: $arg" >&2; exit 1 ;;
    esac
done

# Read key=value safely from .env without executing arbitrary shell code
read_env() {
    local key="$1"
    if [[ ! -f "$ENV_FILE" ]]; then
        return 0
    fi
    local line
    line="$(grep -E "^${key}=" "$ENV_FILE" | tail -n 1 || true)"
    line="${line#*=}"
    line="${line%\"}"
    line="${line#\"}"
    line="${line%\'}"
    line="${line#\'}"
    printf '%s' "$line"
}

LINE_TOKEN="${LINE_CHANNEL_ACCESS_TOKEN:-$(read_env LINE_CHANNEL_ACCESS_TOKEN)}"
LINE_TO="${LINE_OPERATOR_USER_ID:-$(read_env LINE_OPERATOR_USER_ID)}"

fetch_quicktunnel_url() {
    local json hostname
    json="$(curl -s --max-time 2 "$METRICS_URL" 2>/dev/null || true)"
    hostname="$(printf '%s' "$json" | sed -n 's/.*"hostname":"\([^"]*\)".*/\1/p')"
    if [[ -n "$hostname" ]]; then
        printf 'https://%s' "$hostname"
    fi
}

push_to_line() {
    local url="$1"
    if [[ -z "$LINE_TOKEN" || -z "$LINE_TO" ]]; then
        echo "[WARN] LINE_CHANNEL_ACCESS_TOKEN または LINE_OPERATOR_USER_ID が .env に未設定のため、LINE 通知をスキップしました。" >&2
        return 0
    fi

    local text payload http_code
    text="ctg_1 の現在の公開 URL です。スマホからそのままアクセスできます。

- トップ: ${url}
- 市場調査: ${url}/research
- メンテ: ${url}/maintenance"

    payload="$(php -r 'echo json_encode(["to" => $argv[1], "messages" => [["type" => "text", "text" => $argv[2]]]], JSON_UNESCAPED_UNICODE);' "$LINE_TO" "$text" 2>/dev/null || python3 -c 'import json,sys; print(json.dumps({"to":sys.argv[1],"messages":[{"type":"text","text":sys.argv[2]}]}, ensure_ascii=False))' "$LINE_TO" "$text")"

    http_code="$(curl -s -o /tmp/line_push_resp.json -w '%{http_code}' \
        -X POST 'https://api.line.me/v2/bot/message/push' \
        -H "Authorization: Bearer ${LINE_TOKEN}" \
        -H 'Content-Type: application/json' \
        -d "$payload")"

    if [[ "$http_code" -ge 200 && "$http_code" -lt 300 ]]; then
        echo "[OK] LINE へ公開 URL をプッシュ通知しました: ${url}"
    else
        echo "[ERROR] LINE 送信に失敗しました (HTTP ${http_code}): $(cat /tmp/line_push_resp.json 2>/dev/null)" >&2
        return 1
    fi
}

if [[ "$PUSH_ONLY" -eq 1 ]]; then
    URL="${EXPLICIT_URL:-$(fetch_quicktunnel_url)}"
    if [[ -z "$URL" ]]; then
        echo "[ERROR] 稼働中の cloudflared URL を取得できませんでした。--url= を指定するか tunnel.sh を起動してください。" >&2
        exit 1
    fi
    push_to_line "$URL"
    exit 0
fi

# Check if cloudflared is already running
EXISTING_URL="$(fetch_quicktunnel_url)"
if [[ -n "$EXISTING_URL" ]]; then
    echo "[INFO] すでに起動中のトンネルを検出しました: ${EXISTING_URL}"
    push_to_line "$EXISTING_URL"
    exit 0
fi

CLOUDFLARED_BIN="$(command -v cloudflared || true)"
if [[ -z "$CLOUDFLARED_BIN" && -x "${PROJECT_DIR}/storage/app/private/bin/cloudflared" ]]; then
    CLOUDFLARED_BIN="${PROJECT_DIR}/storage/app/private/bin/cloudflared"
fi
if [[ -z "$CLOUDFLARED_BIN" ]]; then
    echo "[ERROR] cloudflared コマンドが見つかりません。" >&2
    exit 1
fi

mkdir -p "${PROJECT_DIR}/storage/app/private/tunnel"
LOG_FILE="${PROJECT_DIR}/storage/app/private/tunnel/cloudflared.log"
PID_FILE="${PROJECT_DIR}/storage/app/private/tunnel/cloudflared.pid"

echo "[INFO] cloudflared を起動しています (${TARGET_URL} / metrics: ${METRICS_ADDR})..."
nohup "$CLOUDFLARED_BIN" tunnel --url "$TARGET_URL" --metrics "$METRICS_ADDR" > "$LOG_FILE" 2>&1 < /dev/null &
PID=$!
echo "$PID" > "$PID_FILE"

URL=""
for _ in $(seq 1 20); do
    sleep 0.5
    URL="$(fetch_quicktunnel_url)"
    if [[ -n "$URL" ]]; then
        break
    fi
    if ! kill -0 "$PID" 2>/dev/null; then
        echo "[ERROR] cloudflared が終了しました。ログ: ${LOG_FILE}" >&2
        tail -n 10 "$LOG_FILE" >&2 || true
        exit 1
    fi
done

if [[ -z "$URL" ]]; then
    echo "[ERROR] 公開 URL の取得がタイムアウトしました。ログ: ${LOG_FILE}" >&2
    exit 1
fi

echo "[OK] 公開 URL: ${URL} (PID: ${PID})"
push_to_line "$URL"
