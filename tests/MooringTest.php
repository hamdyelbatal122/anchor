<?php

namespace Hamzi\Mooring\Tests;

use Illuminate\Support\Facades\Route;

class MooringTest extends TestCase
{
    public function test_it_serves_the_service_worker_with_root_scope_header(): void
    {
        $response = $this->get('/_mooring/sw.js');

        $response->assertOk();
        $response->assertHeader('Service-Worker-Allowed', '/');
        $this->assertStringContainsString('application/javascript', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('__MOORING_SW_CONFIG__', (string) $response->getContent());
    }

    public function test_it_serves_the_default_offline_page(): void
    {
        $response = $this->get('/_mooring/offline');

        $response->assertOk();
        $this->assertStringContainsString('text/html', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('You are offline', (string) $response->getContent());
    }

    public function test_service_worker_uses_custom_offline_page_when_configured(): void
    {
        config()->set('mooring.offline_page', '/custom-offline');

        $response = $this->get('/_mooring/sw.js');

        $response->assertOk();
        $this->assertStringContainsString('"offlineUrl":"/custom-offline"', (string) $response->getContent());
    }

    public function test_it_serves_the_client_script(): void
    {
        $response = $this->get('/_mooring/client.js');

        $response->assertOk();
        $this->assertStringContainsString('application/javascript', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('window.Mooring', (string) $response->getContent());
    }

    public function test_ping_endpoint_returns_ok_and_fresh_csrf_token(): void
    {
        $response = $this->getJson('/_mooring/ping');

        $response->assertOk()
            ->assertJsonStructure(['ok', 'csrf_token', 'timestamp'])
            ->assertJson(['ok' => true]);

        $this->assertNotEmpty($response->json('csrf_token'));
    }

    public function test_it_automatically_injects_script_into_html_pages(): void
    {
        Route::middleware('web')->get('/demo-page', fn () => response('<html><body><h1>Hello</h1></body></html>', 200, [
            'Content-Type' => 'text/html; charset=utf-8',
        ]));

        $response = $this->get('/demo-page');

        $response->assertOk();
        $html = (string) $response->getContent();
        $this->assertStringContainsString('window.__MOORING__=', $html);
        $this->assertStringContainsString('/_mooring/client.js', $html);
    }

    public function test_it_does_not_inject_into_json_responses_or_excluded_routes(): void
    {
        Route::middleware('web')->get('/demo-json', fn () => response()->json(['hello' => 'world']));
        Route::middleware('web')->get('/horizon/dashboard', fn () => response('<html><body>Horizon</body></html>', 200, [
            'Content-Type' => 'text/html',
        ]));

        $jsonRes = $this->get('/demo-json');
        $jsonRes->assertOk();
        $this->assertStringNotContainsString('__MOORING__', (string) $jsonRes->getContent());

        $excludedRes = $this->get('/horizon/dashboard');
        $excludedRes->assertOk();
        $this->assertStringNotContainsString('__MOORING__', (string) $excludedRes->getContent());
    }

    public function test_idempotency_middleware_prevents_duplicate_mutations(): void
    {
        $counter = 0;

        Route::middleware('api')->post('/api/orders', function () use (&$counter) {
            $counter++;

            return response()->json(['order_number' => $counter], 201);
        });

        $headers = ['X-Mooring-Idempotency-Key' => 'req-abc-123'];

        $first = $this->postJson('/api/orders', ['total' => 100], $headers);
        $first->assertStatus(201)->assertJson(['order_number' => 1]);
        $this->assertNull($first->headers->get('X-Mooring-Replayed'));

        $second = $this->postJson('/api/orders', ['total' => 100], $headers);
        $second->assertStatus(201)
            ->assertJson(['order_number' => 1])
            ->assertHeader('X-Mooring-Replayed', 'true');

        $this->assertSame(1, $counter);
    }

    public function test_different_idempotency_keys_execute_separately(): void
    {
        $counter = 0;

        Route::middleware('api')->post('/api/tasks', function () use (&$counter) {
            $counter++;

            return response()->json(['count' => $counter], 201);
        });

        $this->postJson('/api/tasks', ['title' => 'A'], ['X-Mooring-Idempotency-Key' => 'key-1'])
            ->assertStatus(201)
            ->assertJson(['count' => 1]);

        $this->postJson('/api/tasks', ['title' => 'B'], ['X-Mooring-Idempotency-Key' => 'key-2'])
            ->assertStatus(201)
            ->assertJson(['count' => 2]);

        $this->assertSame(2, $counter);
    }
}
