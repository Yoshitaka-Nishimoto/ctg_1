<?php

namespace App\Services\Tunnel;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Manages the local Cloudflare Quick Tunnel (`cloudflared`) lifecycle from the /maintenance settings tab.
 */
class TunnelManager
{
    public function binaryPath(): ?string
    {
        $candidates = array_values(array_filter([
            config('ctg.tunnel.binary'),
            storage_path('app/private/bin/cloudflared'),
            '/usr/local/bin/cloudflared',
            '/usr/bin/cloudflared',
        ]));

        foreach ($candidates as $path) {
            if (is_string($path) && is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        return null;
    }

    public function targetUrl(): string
    {
        return (string) config('ctg.tunnel.target_url', 'http://localhost:8081');
    }

    public function metricsAddress(): string
    {
        return (string) config('ctg.tunnel.metrics_address', '127.0.0.1:20241');
    }

    /**
     * @return array{
     *     running: bool,
     *     url: ?string,
     *     pid: ?int,
     *     managed: bool,
     *     binary_available: bool,
     *     target_url: string,
     *     metrics_address: string
     * }
     */
    public function status(): array
    {
        $pid = $this->readAlivePid();
        $url = $this->fetchQuickTunnelUrl();

        return [
            'running' => $url !== null || $pid !== null,
            'url' => $url,
            'pid' => $pid,
            'managed' => $pid !== null,
            'binary_available' => $this->binaryPath() !== null,
            'target_url' => $this->targetUrl(),
            'metrics_address' => $this->metricsAddress(),
        ];
    }

    /**
     * Start cloudflared in the background if not already running, and wait briefly for its public URL.
     *
     * @return array{running: bool, url: ?string, pid: ?int, managed: bool, binary_available: bool, target_url: string, metrics_address: string}
     */
    public function start(): array
    {
        $current = $this->status();
        if ($current['running']) {
            return $current;
        }

        $binary = $this->binaryPath();
        if ($binary === null) {
            throw new RuntimeException('cloudflared バイナリが見つかりません（storage/app/private/bin/cloudflared または /usr/local/bin/cloudflared に配置してください）。');
        }

        $dir = $this->stateDirectory();
        File::ensureDirectoryExists($dir);

        $logFile = $this->logFilePath();
        $pidFile = $this->pidFilePath();

        $cmd = sprintf(
            'nohup %s tunnel --url %s --metrics %s > %s 2>&1 < /dev/null & echo $!',
            escapeshellarg($binary),
            escapeshellarg($this->targetUrl()),
            escapeshellarg($this->metricsAddress()),
            escapeshellarg($logFile),
        );

        $output = [];
        $exitCode = 0;
        exec($cmd, $output, $exitCode);

        $pid = isset($output[0]) && ctype_digit(trim($output[0])) ? (int) trim($output[0]) : null;
        if ($exitCode !== 0 || $pid === null || $pid <= 0) {
            throw new RuntimeException('cloudflared の起動に失敗しました。');
        }

        File::put($pidFile, (string) $pid);

        // Wait up to ~8 seconds for cloudflared to register the quick tunnel URL.
        for ($i = 0; $i < 16; $i++) {
            usleep(500_000);
            $url = $this->fetchQuickTunnelUrl();
            if ($url !== null) {
                break;
            }
            if (! $this->isPidAlive($pid)) {
                File::delete($pidFile);
                $tail = File::isFile($logFile) ? trim(mb_substr(File::get($logFile), -300)) : '';
                throw new RuntimeException('cloudflared が起動直後に終了しました。'.($tail !== '' ? " ログ: {$tail}" : ''));
            }
        }

        return $this->status();
    }

    /**
     * Stop a cloudflared process started by this manager.
     *
     * @return array{running: bool, url: ?string, pid: ?int, managed: bool, binary_available: bool, target_url: string, metrics_address: string}
     */
    public function stop(): array
    {
        $pid = $this->readAlivePid();
        if ($pid !== null) {
            if (function_exists('posix_kill')) {
                @posix_kill($pid, 15);
            } else {
                @exec('kill '.(int) $pid);
            }
            usleep(300_000);
        }

        if (File::isFile($this->pidFilePath())) {
            File::delete($this->pidFilePath());
        }

        return $this->status();
    }

    public function fetchQuickTunnelUrl(): ?string
    {
        $endpoints = array_values(array_unique(array_filter([
            config('ctg.tunnel.metrics_url'),
            'http://'.$this->metricsAddress().'/quicktunnel',
            'http://127.0.0.1:20241/quicktunnel',
            'http://host.docker.internal:20241/quicktunnel',
        ])));

        foreach ($endpoints as $endpoint) {
            try {
                $response = Http::timeout(2)->acceptJson()->get($endpoint);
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

        return null;
    }

    private function stateDirectory(): string
    {
        return storage_path('app/private/tunnel');
    }

    private function pidFilePath(): string
    {
        return $this->stateDirectory().DIRECTORY_SEPARATOR.'cloudflared.pid';
    }

    private function logFilePath(): string
    {
        return $this->stateDirectory().DIRECTORY_SEPARATOR.'cloudflared.log';
    }

    private function readAlivePid(): ?int
    {
        $pidFile = $this->pidFilePath();
        if (! File::isFile($pidFile)) {
            return null;
        }

        $raw = trim((string) File::get($pidFile));
        if (! ctype_digit($raw)) {
            return null;
        }

        $pid = (int) $raw;
        if ($pid > 0 && $this->isPidAlive($pid)) {
            return $pid;
        }

        File::delete($pidFile);

        return null;
    }

    private function isPidAlive(int $pid): bool
    {
        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }

        return is_dir("/proc/{$pid}");
    }
}
