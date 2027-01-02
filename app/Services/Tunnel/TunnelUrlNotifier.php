<?php

namespace App\Services\Tunnel;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/**
 * Resolves the active Cloudflare Quick Tunnel URL and emails it to the operator.
 * Usable from both Artisan (`ctg:send-tunnel-url`) and Tinker.
 */
class TunnelUrlNotifier
{
    public const DEFAULT_SUBJECT = 'ctg_1 外部アクセスURL (Cloudflare Tunnel)';

    /**
     * Resolve the public tunnel URL from an explicit value or cloudflared's /quicktunnel endpoint.
     */
    public function resolveUrl(?string $explicitUrl = null, ?string $metricsUrl = null): string
    {
        if ($explicitUrl !== null && trim($explicitUrl) !== '') {
            $url = rtrim(trim($explicitUrl), '/');
            if (! preg_match('#^https?://#i', $url)) {
                $url = 'https://'.$url;
            }

            return $url;
        }

        $candidates = array_values(array_unique(array_filter([
            $metricsUrl !== null && trim($metricsUrl) !== '' ? trim($metricsUrl) : null,
            config('ctg.tunnel.metrics_url'),
            'http://127.0.0.1:20241/quicktunnel',
            'http://host.docker.internal:20241/quicktunnel',
        ])));

        foreach ($candidates as $endpoint) {
            try {
                $response = Http::timeout(3)->acceptJson()->get($endpoint);
                if (! $response->successful()) {
                    continue;
                }

                $hostname = trim((string) $response->json('hostname', ''));
                if ($hostname !== '') {
                    return 'https://'.rtrim($hostname, '/');
                }
            } catch (Throwable) {
                continue;
            }
        }

        throw new RuntimeException(
            'cloudflared の公開 URL を自動取得できませんでした。--url=https://xxxx.trycloudflare.com を指定するか、'
            .'WSL2 側で `cloudflared tunnel --url http://localhost:8081 --metrics 0.0.0.0:20241` を起動してください。'
        );
    }

    public function buildBody(string $url): string
    {
        $base = rtrim($url, '/');

        return implode("\n", [
            'ctg_1 の現在の公開 URL です。スマホからそのままアクセスできます。',
            '',
            "- トップ: {$base}",
            "- 市場調査: {$base}/research",
            "- メンテ: {$base}/maintenance",
        ]);
    }

    /**
     * Inspect current Laravel mail configuration for Method A (SMTP) and return actionable checks.
     * Never exposes the actual password value.
     *
     * @return array{
     *     ready: bool,
     *     mailer: string,
     *     to: string,
     *     checks: list<array{label: string, status: 'ok'|'warn'|'error', detail: string}>,
     *     errors: list<string>
     * }
     */
    public function diagnoseMailConfig(?string $to = null): array
    {
        $mailer = (string) config('mail.default', 'log');
        $recipient = trim((string) ($to ?: config('ctg.tunnel.notify_to') ?: config('mail.from.address')));
        $from = trim((string) config('mail.from.address', ''));
        $host = trim((string) config('mail.mailers.smtp.host', ''));
        $port = (string) config('mail.mailers.smtp.port', '');
        $username = trim((string) config('mail.mailers.smtp.username', ''));
        $password = (string) config('mail.mailers.smtp.password', '');

        $checks = [];
        $errors = [];

        // 1. Recipient
        if ($recipient === '' || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            $msg = '送信先メールアドレスが未設定または不正です（CTG_TUNNEL_NOTIFY_TO）。';
            $checks[] = ['label' => '送信先 (CTG_TUNNEL_NOTIFY_TO)', 'status' => 'error', 'detail' => $msg];
            $errors[] = $msg;
        } else {
            $checks[] = ['label' => '送信先 (CTG_TUNNEL_NOTIFY_TO)', 'status' => 'ok', 'detail' => $recipient];
        }

        // 2. Mailer
        if ($mailer === 'smtp') {
            $checks[] = ['label' => 'ドライバ (MAIL_MAILER)', 'status' => 'ok', 'detail' => 'smtp'];
        } elseif ($mailer === 'log') {
            $msg = 'MAIL_MAILER=log のため実メールは送信されずログ出力のみになります（.env で MAIL_MAILER=smtp に変更し config:clear を実行してください）。';
            $checks[] = ['label' => 'ドライバ (MAIL_MAILER)', 'status' => 'error', 'detail' => $msg];
            $errors[] = $msg;
        } else {
            $checks[] = ['label' => 'ドライバ (MAIL_MAILER)', 'status' => 'warn', 'detail' => "{$mailer}（Gmail SMTP を使う場合は smtp を推奨）"];
        }

        // 3. SMTP details
        if ($mailer === 'smtp') {
            if ($host === '' || in_array($host, ['127.0.0.1', 'localhost', 'mailpit'], true)) {
                $msg = "MAIL_HOST={$host} です。Gmail を使う場合は smtp.gmail.com（PORT 587）を指定してください。";
                $checks[] = ['label' => 'SMTP ホスト (MAIL_HOST)', 'status' => 'error', 'detail' => $msg];
                $errors[] = $msg;
            } else {
                $checks[] = ['label' => 'SMTP ホスト (MAIL_HOST)', 'status' => 'ok', 'detail' => "{$host}:{$port}"];
            }

            if ($username === '') {
                $msg = 'MAIL_USERNAME が未設定です（例: nisimo240@gmail.com）。';
                $checks[] = ['label' => 'SMTP ユーザー (MAIL_USERNAME)', 'status' => 'error', 'detail' => $msg];
                $errors[] = $msg;
            } else {
                $checks[] = ['label' => 'SMTP ユーザー (MAIL_USERNAME)', 'status' => 'ok', 'detail' => $username];
            }

            if (trim($password) === '') {
                $msg = 'MAIL_PASSWORD が未設定です（Google の 16 桁アプリパスワードを設定してください）。';
                $checks[] = ['label' => 'アプリパスワード (MAIL_PASSWORD)', 'status' => 'error', 'detail' => $msg];
                $errors[] = $msg;
            } else {
                $len = strlen(str_replace(' ', '', $password));
                $checks[] = [
                    'label' => 'アプリパスワード (MAIL_PASSWORD)',
                    'status' => $len === 16 ? 'ok' : 'warn',
                    'detail' => $len === 16 ? '設定済み（16 文字）' : "設定済み（{$len} 文字。Gmail アプリパスワードは通常 16 文字）",
                ];
            }
        }

        // 4. From address
        if ($from === '' || str_ends_with($from, '@example.com')) {
            $checks[] = ['label' => '送信元 (MAIL_FROM_ADDRESS)', 'status' => 'warn', 'detail' => ($from ?: '未設定').'（Gmail 送信時は nisimo240@gmail.com 推奨）'];
        } else {
            $checks[] = ['label' => '送信元 (MAIL_FROM_ADDRESS)', 'status' => 'ok', 'detail' => $from];
        }

        return [
            'ready' => $errors === [],
            'mailer' => $mailer,
            'to' => $recipient,
            'checks' => $checks,
            'errors' => $errors,
        ];
    }

    /**
     * @return array{to: string, url: string, subject: string, body: string}
     */
    public function send(
        ?string $to = null,
        ?string $explicitUrl = null,
        ?string $metricsUrl = null,
        bool $dryRun = false,
    ): array {
        $recipient = trim((string) ($to ?: config('ctg.tunnel.notify_to') ?: config('mail.from.address')));
        if ($recipient === '' || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('送信先メールアドレスが不正です。--to= または CTG_TUNNEL_NOTIFY_TO を指定してください。');
        }

        if (! $dryRun && ! app()->runningUnitTests()) {
            $diag = $this->diagnoseMailConfig($recipient);
            if (! $diag['ready']) {
                throw new RuntimeException('メール設定エラー: '.implode(' / ', $diag['errors']));
            }
        }

        $url = $this->resolveUrl($explicitUrl, $metricsUrl);
        $subject = self::DEFAULT_SUBJECT;
        $body = $this->buildBody($url);

        if (! $dryRun) {
            try {
                Mail::raw($body, static function ($message) use ($recipient, $subject): void {
                    $message->to($recipient)->subject($subject);
                });
            } catch (Throwable $e) {
                throw new RuntimeException(
                    'メール送信に失敗しました（方式 A / SMTP）: '.$e->getMessage()
                    .'（.env の MAIL_PASSWORD が 16 桁のアプリパスワードか、config:clear 済みか確認してください）',
                    previous: $e,
                );
            }
        }

        return [
            'to' => $recipient,
            'url' => $url,
            'subject' => $subject,
            'body' => $body,
        ];
    }
}
