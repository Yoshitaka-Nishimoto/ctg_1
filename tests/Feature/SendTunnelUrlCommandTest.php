<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SendTunnelUrlCommandTest extends TestCase
{
    public function test_command_resolves_url_from_quicktunnel_metrics_and_sends_email(): void
    {
        Http::fake([
            'http://127.0.0.1:20241/quicktunnel' => Http::response([
                'hostname' => 'alpha-beta-gamma.trycloudflare.com',
            ], 200),
        ]);

        Mail::fake();

        $this->artisan('ctg:send-tunnel-url', ['--to' => 'nisimo240@gmail.com'])
            ->expectsOutputToContain('送信しました: nisimo240@gmail.com')
            ->expectsOutputToContain('https://alpha-beta-gamma.trycloudflare.com')
            ->assertExitCode(0);
    }

    public function test_command_supports_explicit_url_and_dry_run(): void
    {
        Mail::fake();

        $this->artisan('ctg:send-tunnel-url', [
            '--to' => 'nisimo240@gmail.com',
            '--url' => 'https://manual-test.trycloudflare.com/',
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('[DRY-RUN]')
            ->expectsOutputToContain('https://manual-test.trycloudflare.com')
            ->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_command_fails_gracefully_when_cloudflared_metrics_unreachable(): void
    {
        Http::fake([
            '*' => Http::response('', 503),
        ]);

        $this->artisan('ctg:send-tunnel-url', ['--to' => 'nisimo240@gmail.com'])
            ->expectsOutputToContain('cloudflared の公開 URL を自動取得できませんでした')
            ->assertExitCode(1);
    }

    public function test_diagnose_mail_config_detects_missing_smtp_settings_and_accepts_valid_smtp(): void
    {
        $notifier = app(\App\Services\Tunnel\TunnelUrlNotifier::class);

        config([
            'mail.default' => 'log',
            'ctg.tunnel.notify_to' => 'nisimo240@gmail.com',
        ]);
        $diagLog = $notifier->diagnoseMailConfig();
        $this->assertFalse($diagLog['ready']);
        $this->assertNotEmpty($diagLog['errors']);

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.gmail.com',
            'mail.mailers.smtp.port' => 587,
            'mail.mailers.smtp.username' => 'nisimo240@gmail.com',
            'mail.mailers.smtp.password' => 'abcdefghijklmnop',
            'mail.from.address' => 'nisimo240@gmail.com',
        ]);
        $diagOk = $notifier->diagnoseMailConfig();
        $this->assertTrue($diagOk['ready']);
        $this->assertSame([], $diagOk['errors']);
    }
}
