<?php

namespace App\Services\Tunnel;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Sends the active Cloudflare Quick Tunnel URL to the operator via LINE Messaging API Push.
 */
class LineTunnelNotifier
{
    public const PUSH_ENDPOINT = 'https://api.line.me/v2/bot/message/push';

    public function __construct(private readonly TunnelUrlNotifier $urlNotifier) {}

    /**
     * Inspect LINE Messaging API configuration without exposing secret token values.
     *
     * @return array{
     *     ready: bool,
     *     checks: list<array{label: string, status: 'ok'|'warn'|'error', detail: string}>,
     *     errors: list<string>
     * }
     */
    public function diagnoseLineConfig(): array
    {
        $token = trim((string) config('ctg.line.channel_access_token', ''));
        $userId = trim((string) config('ctg.line.operator_user_id', ''));

        $checks = [];
        $errors = [];

        if ($token === '') {
            $msg = 'LINE_CHANNEL_ACCESS_TOKEN が未設定です（LINE Developers のチャネルアクセストークンを .env に設定してください）。';
            $checks[] = ['label' => 'チャネルアクセストークン (LINE_CHANNEL_ACCESS_TOKEN)', 'status' => 'error', 'detail' => $msg];
            $errors[] = $msg;
        } else {
            $checks[] = ['label' => 'チャネルアクセストークン (LINE_CHANNEL_ACCESS_TOKEN)', 'status' => 'ok', 'detail' => '設定済み（'.strlen($token).' 文字）'];
        }

        if ($userId === '') {
            $msg = 'LINE_OPERATOR_USER_ID が未設定です（運営者自身の LINE ユーザー ID: U で始まる 33 文字を .env に設定してください）。';
            $checks[] = ['label' => '送信先ユーザー ID (LINE_OPERATOR_USER_ID)', 'status' => 'error', 'detail' => $msg];
            $errors[] = $msg;
        } elseif (! preg_match('/^U[0-9a-fA-F]{32}$/', $userId)) {
            $checks[] = ['label' => '送信先ユーザー ID (LINE_OPERATOR_USER_ID)', 'status' => 'warn', 'detail' => "{$userId}（通常の LINE ユーザー ID は U + 32 桁の英数字です）"];
        } else {
            $masked = substr($userId, 0, 5).'...'.substr($userId, -4);
            $checks[] = ['label' => '送信先ユーザー ID (LINE_OPERATOR_USER_ID)', 'status' => 'ok', 'detail' => $masked];
        }

        return [
            'ready' => $errors === [],
            'checks' => $checks,
            'errors' => $errors,
        ];
    }

    /**
     * Push the resolved Quick Tunnel URL to the operator's LINE account.
     *
     * @return array{url: string, text: string}
     */
    public function send(?string $explicitUrl = null, ?string $metricsUrl = null): array
    {
        $diag = $this->diagnoseLineConfig();
        if (! $diag['ready']) {
            throw new RuntimeException('LINE 設定エラー: '.implode(' / ', $diag['errors']));
        }

        $url = $this->urlNotifier->resolveUrl($explicitUrl, $metricsUrl);
        $text = $this->urlNotifier->buildBody($url);
        $token = trim((string) config('ctg.line.channel_access_token'));
        $userId = trim((string) config('ctg.line.operator_user_id'));

        try {
            $response = Http::timeout(10)
                ->withToken($token)
                ->acceptJson()
                ->post(self::PUSH_ENDPOINT, [
                    'to' => $userId,
                    'messages' => [
                        [
                            'type' => 'text',
                            'text' => $text,
                        ],
                    ],
                ]);
        } catch (Throwable $e) {
            throw new RuntimeException('LINE API への接続に失敗しました: '.$e->getMessage(), previous: $e);
        }

        if (! $response->successful()) {
            $apiMessage = (string) ($response->json('message') ?? $response->body());
            throw new RuntimeException(sprintf(
                'LINE プッシュ送信に失敗しました（HTTP %d）: %s',
                $response->status(),
                mb_substr(trim($apiMessage), 0, 200),
            ));
        }

        return [
            'url' => $url,
            'text' => $text,
        ];
    }
}
