<?php

namespace Hamzi\Mooring\Tests;

use Hamzi\Mooring\Contracts\ConflictResolver;
use Hamzi\Mooring\Sync\MooringSync;
use Hamzi\Mooring\Sync\SyncEngine;
use Hamzi\Mooring\Sync\SyncRegistry;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ScopedOrder extends Model
{
    use MooringSync;

    protected $table = 'scoped_orders';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'tenant_id', 'title', 'amount', 'is_admin_approved'];

    protected array $syncable = ['tenant_id', 'title', 'amount'];

    public function scopeForMooringSync(Builder $query, mixed $user): Builder
    {
        return $query->where('tenant_id', $user?->tenant_id ?? 0);
    }

    public function mooringSyncRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:100'],
            'amount' => ['required', 'integer', 'min:0'],
        ];
    }
}

class StressAndEdgeCasesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        Schema::create('scoped_orders', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->unsignedInteger('tenant_id');
            $table->string('title');
            $table->integer('amount')->default(0);
            $table->boolean('is_admin_approved')->default(false);
            $table->timestamps();
        });

        $this->app->make(SyncRegistry::class)->register(ScopedOrder::class);
    }

    public function test_high_volume_idempotency_storm_never_duplicates_and_retries_500_errors(): void
    {
        $executions = 0;
        $shouldFail = true;

        Route::middleware('api')->post('/api/stress-payments', function () use (&$executions, &$shouldFail) {
            $executions++;

            if ($shouldFail) {
                return response()->json(['error' => 'Temporary outage'], 500);
            }

            return response()->json(['seq' => $executions], 201);
        });

        // 500 responses must NOT be cached so the client can safely retry
        $this->postJson('/api/stress-payments', [], ['X-Mooring-Idempotency-Key' => 'retry-500'])
            ->assertStatus(500);

        $shouldFail = false;

        $firstSuccess = $this->postJson('/api/stress-payments', [], ['X-Mooring-Idempotency-Key' => 'retry-500']);
        $firstSuccess->assertStatus(201)->assertJson(['seq' => 2]);

        // Replaying 25 times must never execute the controller again
        for ($i = 0; $i < 25; $i++) {
            $this->postJson('/api/stress-payments', [], ['X-Mooring-Idempotency-Key' => 'retry-500'])
                ->assertStatus(201)
                ->assertJson(['seq' => 2])
                ->assertHeader('X-Mooring-Replayed', 'true');
        }

        $this->assertSame(2, $executions);
    }

    public function test_idempotency_preserves_302_redirect_location_and_isolates_users(): void
    {
        $counter = 0;

        Route::middleware('web')->post('/web-form', function () use (&$counter) {
            $counter++;

            return redirect('/thank-you?n='.$counter);
        });

        $userA = new GenericUser(['id' => 10, 'tenant_id' => 1, 'remember_token' => null]);
        $userB = new GenericUser(['id' => 20, 'tenant_id' => 2, 'remember_token' => null]);

        $this->actingAs($userA)
            ->post('/web-form', [], ['X-Mooring-Idempotency-Key' => 'same-key'])
            ->assertRedirect('/thank-you?n=1');

        // User A replay gets cached redirect with Location header
        $this->actingAs($userA)
            ->post('/web-form', [], ['X-Mooring-Idempotency-Key' => 'same-key'])
            ->assertStatus(302)
            ->assertHeader('Location', url('/thank-you?n=1'))
            ->assertHeader('X-Mooring-Replayed', 'true');

        // User B with the exact same key must NOT see User A's cached response
        $this->actingAs($userB)
            ->post('/web-form', [], ['X-Mooring-Idempotency-Key' => 'same-key'])
            ->assertRedirect('/thank-you?n=2');

        $this->assertSame(2, $counter);
    }

    public function test_idempotency_gracefully_falls_back_when_database_cache_table_is_missing(): void
    {
        config()->set('cache.default', 'database');

        $count = 0;
        Route::middleware('api')->post('/api/fallback-test', function () use (&$count) {
            $count++;

            return response()->json(['count' => $count], 201);
        });

        $key = 'broken-db-cache-'.Str::random(8);

        $this->postJson('/api/fallback-test', [], ['X-Mooring-Idempotency-Key' => $key])
            ->assertStatus(201)
            ->assertJson(['count' => 1]);

        $this->postJson('/api/fallback-test', [], ['X-Mooring-Idempotency-Key' => $key])
            ->assertStatus(201)
            ->assertJson(['count' => 1])
            ->assertHeader('X-Mooring-Replayed', 'true');

        $this->assertSame(1, $count);
    }

    public function test_html_injection_edge_cases_last_body_dollar_signs_and_streams(): void
    {
        config()->set('mooring.cache_version', 'v$0-$1-\\1');

        Route::middleware('web')->get('/tricky-html', fn () => response(
            '<html><body><script>const x = "</body>";</script><main>OK</main></body></html>',
            200,
            ['Content-Type' => 'text/html; charset=utf-8']
        ));

        Route::middleware('web')->get('/stream-page', fn () => new StreamedResponse(function (): void {
            echo '<html><body>streamed</body></html>';
        }, 200, ['Content-Type' => 'text/html']));

        Route::middleware('web')->get('/error-404', fn () => response('<html><body>Not Found</body></html>', 404, [
            'Content-Type' => 'text/html',
        ]));

        $tricky = $this->get('/tricky-html')->assertOk();
        $html = (string) $tricky->getContent();
        $this->assertStringContainsString('<script>const x = "</body>";</script><main>OK</main><script>window.__MOORING__=', $html);
        $this->assertStringContainsString('v$0-$1-\\\\1', $html);

        $this->get('/error-404')->assertNotFound();
        $this->assertStringNotContainsString('__MOORING__', (string) $this->get('/error-404')->getContent());

        $streamRes = $this->get('/stream-page')->assertOk();
        $this->assertStringNotContainsString('__MOORING__', $streamRes->streamedContent());
    }

    public function test_multi_tenant_isolation_blocks_cross_tenant_pull_update_and_delete(): void
    {
        $tenant1 = new GenericUser(['id' => 1, 'tenant_id' => 1, 'remember_token' => null]);
        $tenant2 = new GenericUser(['id' => 2, 'tenant_id' => 2, 'remember_token' => null]);

        $order1 = ScopedOrder::create([
            'id' => (string) Str::ulid(),
            'tenant_id' => 1,
            'title' => 'Tenant 1 Secret Order',
            'amount' => 500,
        ]);

        // Tenant 2 pulls -> must see 0 records
        $pull = $this->actingAs($tenant2)->getJson('/_mooring/sync/pull?cursor=0');
        $pull->assertOk();
        $this->assertCount(0, $pull->json('changes'));

        // Tenant 2 attempts to overwrite Tenant 1's order -> must be rejected cleanly (no SQL crash!)
        $nowMs = (int) floor(microtime(true) * 1000) + 5000;
        $attackUpdate = $this->actingAs($tenant2)->postJson('/_mooring/sync/push', [
            'mutations' => [[
                'id' => 'attack-update',
                'table' => 'scoped_orders',
                'record_id' => (string) $order1->id,
                'operation' => 'upsert',
                'payload' => ['tenant_id' => 2, 'title' => 'Hacked', 'amount' => 0],
                'field_timestamps' => ['tenant_id' => $nowMs, 'title' => $nowMs, 'amount' => $nowMs],
            ]],
        ]);

        $attackUpdate->assertOk();
        $this->assertSame([], $attackUpdate->json('applied'));
        $this->assertSame('attack-update', $attackUpdate->json('rejected.0.id'));
        $this->assertDatabaseHas('scoped_orders', ['id' => $order1->id, 'title' => 'Tenant 1 Secret Order', 'tenant_id' => 1]);

        // Tenant 2 attempts to delete Tenant 1's order -> must be rejected cleanly
        $attackDelete = $this->actingAs($tenant2)->postJson('/_mooring/sync/push', [
            'mutations' => [[
                'id' => 'attack-delete',
                'table' => 'scoped_orders',
                'record_id' => (string) $order1->id,
                'operation' => 'delete',
                'payload' => null,
                'field_timestamps' => [],
            ]],
        ]);

        $attackDelete->assertOk();
        $this->assertSame([], $attackDelete->json('applied'));
        $this->assertDatabaseHas('scoped_orders', ['id' => $order1->id]);
    }

    public function test_non_syncable_columns_are_stripped_and_100_batch_mutations_succeed(): void
    {
        $user = new GenericUser(['id' => 1, 'tenant_id' => 1, 'remember_token' => null]);
        $nowMs = (int) floor(microtime(true) * 1000);

        $mutations = [];
        $ids = [];
        for ($i = 1; $i <= 100; $i++) {
            $id = (string) Str::ulid();
            $ids[] = $id;
            $mutations[] = [
                'id' => "batch-{$i}",
                'table' => 'scoped_orders',
                'record_id' => $id,
                'operation' => 'upsert',
                'payload' => [
                    'tenant_id' => 1,
                    'title' => "Order #{$i}",
                    'amount' => $i * 10,
                    'is_admin_approved' => true,
                ],
                'field_timestamps' => [
                    'tenant_id' => $nowMs,
                    'title' => $nowMs,
                    'amount' => $nowMs,
                    'is_admin_approved' => $nowMs,
                ],
            ];
        }

        // Mix in an unregistered table and an invalid negative amount
        $mutations[] = [
            'id' => 'bad-table',
            'table' => 'users',
            'record_id' => '1',
            'operation' => 'upsert',
            'payload' => ['name' => 'Hacker'],
            'field_timestamps' => [],
        ];
        $mutations[] = [
            'id' => 'bad-amount',
            'table' => 'scoped_orders',
            'record_id' => (string) Str::ulid(),
            'operation' => 'upsert',
            'payload' => ['tenant_id' => 1, 'title' => 'Negative', 'amount' => -50],
            'field_timestamps' => ['tenant_id' => $nowMs, 'title' => $nowMs, 'amount' => $nowMs],
        ];

        $res = $this->actingAs($user)->postJson('/_mooring/sync/push', ['mutations' => $mutations]);
        $res->assertOk();

        $this->assertCount(100, $res->json('applied'));
        $this->assertCount(2, $res->json('rejected'));

        // Verify non-syncable column is_admin_approved was NEVER mass-assigned
        $this->assertDatabaseHas('scoped_orders', [
            'id' => $ids[0],
            'title' => 'Order #1',
            'is_admin_approved' => 0,
        ]);
        $this->assertSame(100, ScopedOrder::count());
    }

    public function test_custom_conflict_resolver_strategy_overrides_default_behavior(): void
    {
        $serverAlwaysWins = new class implements ConflictResolver
        {
            public function resolve(array $incomingData, array $incomingTimestamps, array $serverTimestamps): array
            {
                return ['data' => [], 'timestamps' => $serverTimestamps];
            }
        };

        $engine = new SyncEngine($this->app->make(SyncRegistry::class), $serverAlwaysWins);
        $user = new GenericUser(['id' => 1, 'tenant_id' => 1, 'remember_token' => null]);

        $order = ScopedOrder::create([
            'id' => (string) Str::ulid(),
            'tenant_id' => 1,
            'title' => 'Server Truth',
            'amount' => 100,
        ]);

        $engine->push($user, [[
            'id' => 'override-1',
            'table' => 'scoped_orders',
            'record_id' => (string) $order->id,
            'operation' => 'upsert',
            'payload' => ['title' => 'Client Attempt', 'amount' => 999],
            'field_timestamps' => ['title' => PHP_INT_MAX, 'amount' => PHP_INT_MAX],
        ]]);

        $order->refresh();
        $this->assertSame('Server Truth', $order->title);
        $this->assertSame(100, $order->amount);
    }
}
