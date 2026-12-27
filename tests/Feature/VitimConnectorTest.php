<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Vitim;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class VitimConnectorTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = '<!doctype html><html><head><meta charset="utf-8"></head><body><h1>Hrana pentru caini</h1><p>Text.</p></body></html>';

    protected function setUp(): void
    {
        parent::setUp();
        @unlink(storage_path('app/vitim.json'));
        Vitim::forget();
        config(['services.vitim.code' => 'VITIM1-'.strtr(base64_encode(json_encode(['u' => 'https://ai.vitim.test', 'k' => 'cheie-site', 's' => 'secret-site'])), '+/', '-_')]);
        // Pagini de proba fara titlu: aici se vede daca remedierile se aplica sau nu.
        Route::middleware('web')->get('/proba/pagina-publica', fn () => self::PAGE);
        Route::middleware('web')->get('/cos/proba', fn () => self::PAGE);
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/vitim.json'));
        Vitim::forget();
        parent::tearDown();
    }

    private function signed(array $payload, string $secret = 'secret-site'): array
    {
        $body = json_encode($payload);
        $ts = (string) time();
        $nonce = Str::random(32);

        return [$body, ['HTTP_X-Vitim-Key' => 'cheie-site', 'HTTP_X-Vitim-Timestamp' => $ts, 'HTTP_X-Vitim-Nonce' => $nonce,
            'HTTP_X-Vitim-Signature' => hash_hmac('sha256', $ts.'.'.$nonce.'.'.$body, $secret), 'CONTENT_TYPE' => 'application/json']];
    }

    private function send(array $payload, string $secret = 'secret-site')
    {
        [$body, $server] = $this->signed($payload, $secret);

        return $this->call('POST', '/vitim/command', [], [], [], $server, $body);
    }

    public function test_signed_command_passes_without_csrf_and_unsigned_or_replayed_is_refused(): void
    {
        $this->send(['action' => 'scan'])->assertOk()->assertJson(['ok' => true]);
        $this->send(['action' => 'scan'], 'alt-secret')->assertStatus(401);
        $this->call('POST', '/vitim/command', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"action":"scan"}')->assertStatus(401);

        [$body, $server] = $this->signed(['action' => 'scan']);
        $this->call('POST', '/vitim/command', [], [], [], $server, $body)->assertOk();
        $this->call('POST', '/vitim/command', [], [], [], $server, $body)->assertStatus(401); // aceeasi cerere, a doua oara

        $this->send(['action' => 'sterge_tot'])->assertStatus(422);
        config(['services.vitim.code' => null]);
        $this->send(['action' => 'scan'])->assertStatus(401);
    }

    public function test_fixes_touch_only_public_pages_for_guests(): void
    {
        $this->get('/proba/pagina-publica')->assertOk()->assertDontSee('<title>', false);

        $this->send(['action' => 'seo_fix', 'target' => 'title.meta', 'data' => ['name' => 'Pet Market']])->assertOk()->assertJson(['applied' => ['title', 'meta']]);
        Vitim::forget();

        $this->get('/proba/pagina-publica')->assertSee('<title>Hrana pentru caini | Pet Market</title>', false);
        $this->get('/cos/proba')->assertDontSee('<title>', false); // cosul: exclus in config/services.php
        $this->actingAs(User::factory()->create())->get('/proba/pagina-publica')->assertDontSee('<title>', false);
    }

    public function test_remote_fixes_can_be_switched_off(): void
    {
        config(['services.vitim.remote_fixes' => false]);
        $this->send(['action' => 'seo_fix', 'target' => 'title'])->assertStatus(403);
        $this->assertFileDoesNotExist(storage_path('app/vitim.json'));
    }

    public function test_heartbeat_sends_only_technical_data_and_nothing_without_a_code(): void
    {
        Http::fake(['ai.vitim.test/*' => Http::response(['ok' => true])]);

        $this->assertTrue(Vitim::heartbeat());
        Http::assertSent(function (HttpRequest $r) {
            $keys = array_keys($r->data());
            sort($keys);

            return $r->url() === 'https://ai.vitim.test/connector/v1/heartbeat'
                && array_diff($keys, ['app_version', 'command_url', 'connector_version', 'core_version', 'disk_free_mb', 'https', 'php_version', 'platform', 'remote_fixes', 'site_url']) === []
                && hash_equals(hash_hmac('sha256', $r->header('X-Vitim-Timestamp')[0].'.'.$r->header('X-Vitim-Nonce')[0].'.'.$r->body(), 'secret-site'), $r->header('X-Vitim-Signature')[0]);
        });

        config(['services.vitim.code' => '']);
        $this->assertFalse(Vitim::heartbeat());
        Http::assertSentCount(1);
    }
}
