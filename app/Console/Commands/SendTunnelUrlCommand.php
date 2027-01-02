<?php

namespace App\Console\Commands;

use App\Services\Tunnel\TunnelUrlNotifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Resolves the active Cloudflare Quick Tunnel URL and emails it to the operator.
 */
#[Signature('ctg:send-tunnel-url
    {--to= : Recipient email address (defaults to CTG_TUNNEL_NOTIFY_TO)}
    {--url= : Explicit public tunnel URL (skips cloudflared metrics lookup)}
    {--metrics= : Custom cloudflared /quicktunnel endpoint URL}
    {--dry-run : Resolve URL and display the email body without sending}')]
#[Description('Send the current Cloudflare Quick Tunnel URL via Laravel Mail (SMTP)')]
class SendTunnelUrlCommand extends Command
{
    public function handle(TunnelUrlNotifier $notifier): int
    {
        $to = $this->option('to') !== null ? (string) $this->option('to') : null;
        $url = $this->option('url') !== null ? (string) $this->option('url') : null;
        $metrics = $this->option('metrics') !== null ? (string) $this->option('metrics') : null;
        $dryRun = (bool) $this->option('dry-run');

        try {
            $result = $notifier->send($to, $url, $metrics, $dryRun);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->info('[DRY-RUN] 送信は行いませんでした。');
        } else {
            $this->info("送信しました: {$result['to']}");
        }

        $this->line('URL : '.$result['url']);
        $this->line('件名: '.$result['subject']);

        return self::SUCCESS;
    }
}
