<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Tunnel\LineTunnelNotifier;
use App\Services\Tunnel\TunnelManager;
use Database\Seeders\RelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class LineTunnelNotifyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RelationTypeSeeder::class);
        $this->user = User::factory()->create();
    }

    public function test_diagnose_line_config_reports_missing_and_ready_states(): void
    {
        $notifier = app(LineTunnelNotifier::class);

        config([
            'ctg.line.channel_access_token' => null,
            'ctg.line.operator_user_id' => null,
        ]);
        $bad = $notifier->diagnoseLineConfig();
        $this->assertFalse($bad['ready']);
        $this->assertCount(2, $bad['errors']);

        config([
            'ctg.line.channel_access_token' => 'test-channel-token-123456',
            'ctg.line.operator_user_id' => 'U0123456789abcdef0123456789abcdef',
        ]);
        $ok = $notifier->diagnoseLineConfig();
        $this->assertTrue($ok['ready']);
        $this->assertSame([], $ok['errors']);
    }

    public function test_line_notifier_pushes_tunnel_url_to_line_messaging_api(): void
    {
        config([
            'ctg.line.channel_access_token' => 'secret-line-token',
            'ctg.line.operator_user_id' => 'U0123456789abcdef0123456789abcdef',
        ]);

        Http::fake([
            'http://127.0.0.1:20241/quicktunnel' => Http::response([
                'hostname' => 'line-push-test.trycloudflare.com',
            ], 200),
            LineTunnelNotifier::PUSH_ENDPOINT => Http::response([], 200),
        ]);

        $result = app(LineTunnelNotifier::class)->send();

        $this->assertSame('https://line-push-test.trycloudflare.com', $result['url']);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === LineTunnelNotifier::PUSH_ENDPOINT
                && $request->hasHeader('Authorization', 'Bearer secret-line-token')
                && ($request->data()['to'] ?? null) === 'U0123456789abcdef0123456789abcdef'
                && str_contains((string) ($request->data()['messages'][0]['text'] ?? ''), 'https://line-push-test.trycloudflare.com');
        });
    }

    public function test_line_notifier_throws_clear_error_when_line_api_fails(): void
    {
        config([
            'ctg.line.channel_access_token' => 'bad-token',
            'ctg.line.operator_user_id' => 'U0123456789abcdef0123456789abcdef',
        ]);

        Http::fake([
            LineTunnelNotifier::PUSH_ENDPOINT => Http::response(['message' => 'Authentication failed'], 401),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 401');

        app(LineTunnelNotifier::class)->send('https://example.trycloudflare.com');
    }

    public function test_maintenance_settings_tab_shows_line_send_button_and_pushes(): void
    {
        config([
            'ctg.line.channel_access_token' => 'secret-line-token',
            'ctg.line.operator_user_id' => 'U0123456789abcdef0123456789abcdef',
        ]);

        $mock = $this->mock(TunnelManager::class);
        $mock->shouldReceive('status')->andReturn([
            'running' => true,
            'url' => 'https://ui-line-test.trycloudflare.com',
            'pid' => 9999,
            'managed' => true,
            'binary_available' => true,
            'target_url' => 'http://127.0.0.1:80',
            'metrics_address' => '127.0.0.1:20241',
        ]);

        Http::fake([
            'http://127.0.0.1:20241/quicktunnel' => Http::response([
                'hostname' => 'ui-line-test.trycloudflare.com',
            ], 200),
            LineTunnelNotifier::PUSH_ENDPOINT => Http::response([], 200),
        ]);

        $page = Livewire::actingAs($this->user)->test('pages::maintenance')
            ->call('setTab', 'settings')
            ->assertSee('LINE送信')
            ->assertSee('./scripts/tunnel.sh')
            ->assertSee('LINE 送信可能');

        $page->call('sendTunnelUrlLine')
            ->assertHasNoErrors()
            ->assertSee('公開 URL を LINE 公式アカウントからプッシュ通知しました');
    }
}
