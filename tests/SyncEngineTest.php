<?php

namespace Hamzi\Mooring\Tests;

use Hamzi\Mooring\Sync\MooringSync;
use Hamzi\Mooring\Sync\SyncRegistry;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SyncCustomer extends Model
{
    use MooringSync;

    protected $table = 'sync_customers';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'name', 'phone', 'branch_id'];

    protected array $syncable = ['name', 'phone', 'branch_id'];

    public function mooringSyncRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
        ];
    }
}

class SyncInvoice extends Model
{
    use MooringSync;

    protected $table = 'sync_invoices';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'customer_id', 'total'];

    protected array $syncable = ['customer_id', 'total'];
}

class SyncEngineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        Schema::create('sync_customers', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->unsignedInteger('branch_id')->default(1);
            $table->timestamps();
        });

        Schema::create('sync_invoices', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('customer_id', 64);
            $table->integer('total');
            $table->timestamps();
        });

        $registry = $this->app->make(SyncRegistry::class);
        $registry->register(SyncCustomer::class);
        $registry->register(SyncInvoice::class);

        $this->actingAs(new GenericUser(['id' => 1, 'name' => 'Tester', 'remember_token' => null]));
    }

    public function test_sync_endpoints_require_authentication_by_default(): void
    {
        auth()->logout();

        $this->getJson('/_mooring/sync/pull?cursor=0')->assertUnauthorized();
        $this->postJson('/_mooring/sync/push', ['mutations' => []])->assertUnauthorized();
    }

    public function test_initial_pull_and_delta_pull_track_changes_and_deletes(): void
    {
        $c1 = SyncCustomer::create(['name' => 'Ahmed', 'phone' => '0100']);

        $initial = $this->getJson('/_mooring/sync/pull?cursor=0');
        $initial->assertOk();
        $this->assertCount(1, $initial->json('changes'));
        $this->assertSame('Ahmed', $initial->json('changes.0.payload.name'));

        $cursor = (int) $initial->json('cursor');
        $this->assertGreaterThan(0, $cursor);

        $c1->update(['phone' => '0111']);
        $c2 = SyncCustomer::create(['name' => 'Sara', 'phone' => '0122']);
        $c2->delete();

        $delta = $this->getJson('/_mooring/sync/pull?cursor='.$cursor);
        $delta->assertOk();

        $changes = $delta->json('changes');
        $this->assertNotEmpty($changes);
        $last = end($changes);
        $this->assertSame('delete', $last['operation']);
        $this->assertSame((string) $c2->id, $last['record_id']);
    }

    public function test_offline_relational_creation_with_client_ulids(): void
    {
        $customerId = (string) Str::ulid();
        $invoiceId = (string) Str::ulid();
        $nowMs = (int) floor(microtime(true) * 1000);

        $response = $this->postJson('/_mooring/sync/push', [
            'mutations' => [
                [
                    'id' => 'mut-1',
                    'table' => 'sync_customers',
                    'record_id' => $customerId,
                    'operation' => 'upsert',
                    'payload' => ['name' => 'Offline Client', 'phone' => '0155', 'branch_id' => 1],
                    'field_timestamps' => ['name' => $nowMs, 'phone' => $nowMs, 'branch_id' => $nowMs],
                ],
                [
                    'id' => 'mut-2',
                    'table' => 'sync_invoices',
                    'record_id' => $invoiceId,
                    'operation' => 'upsert',
                    'payload' => ['customer_id' => $customerId, 'total' => 750],
                    'field_timestamps' => ['customer_id' => $nowMs, 'total' => $nowMs],
                ],
            ],
        ]);

        $response->assertOk()
            ->assertJson([
                'ok' => true,
                'applied' => ['mut-1', 'mut-2'],
                'rejected' => [],
            ]);

        $this->assertDatabaseHas('sync_customers', ['id' => $customerId, 'name' => 'Offline Client']);
        $this->assertDatabaseHas('sync_invoices', ['id' => $invoiceId, 'customer_id' => $customerId, 'total' => 750]);
    }

    public function test_field_level_conflict_resolution_merges_non_overlapping_edits(): void
    {
        $customer = SyncCustomer::create(['name' => 'Original', 'phone' => '0100']);
        $baseTs = (int) floor(microtime(true) * 1000) + 1000;

        // Device A updates name at t+1000
        $this->postJson('/_mooring/sync/push', [
            'mutations' => [
                [
                    'id' => 'mut-a',
                    'table' => 'sync_customers',
                    'record_id' => (string) $customer->id,
                    'operation' => 'upsert',
                    'payload' => ['name' => 'Updated Name'],
                    'field_timestamps' => ['name' => $baseTs + 100],
                ],
            ],
        ])->assertOk();

        // Device B had an older name value (stale) but a newer phone value
        $this->postJson('/_mooring/sync/push', [
            'mutations' => [
                [
                    'id' => 'mut-b',
                    'table' => 'sync_customers',
                    'record_id' => (string) $customer->id,
                    'operation' => 'upsert',
                    'payload' => ['name' => 'Stale Name', 'phone' => '0999'],
                    'field_timestamps' => ['name' => $baseTs - 500, 'phone' => $baseTs + 200],
                ],
            ],
        ])->assertOk();

        $customer->refresh();
        $this->assertSame('Updated Name', $customer->name);
        $this->assertSame('0999', $customer->phone);
    }

    public function test_invalid_mutation_is_rejected_without_blocking_valid_ones(): void
    {
        $validId = (string) Str::ulid();
        $invalidId = (string) Str::ulid();
        $nowMs = (int) floor(microtime(true) * 1000);

        $response = $this->postJson('/_mooring/sync/push', [
            'mutations' => [
                [
                    'id' => 'bad-1',
                    'table' => 'sync_customers',
                    'record_id' => $invalidId,
                    'operation' => 'upsert',
                    'payload' => ['name' => ''],
                    'field_timestamps' => ['name' => $nowMs],
                ],
                [
                    'id' => 'good-1',
                    'table' => 'sync_customers',
                    'record_id' => $validId,
                    'operation' => 'upsert',
                    'payload' => ['name' => 'Valid User'],
                    'field_timestamps' => ['name' => $nowMs],
                ],
            ],
        ]);

        $response->assertOk();
        $this->assertSame(['good-1'], $response->json('applied'));
        $this->assertCount(1, $response->json('rejected'));
        $this->assertSame('bad-1', $response->json('rejected.0.id'));
        $this->assertDatabaseHas('sync_customers', ['id' => $validId, 'name' => 'Valid User']);
        $this->assertDatabaseMissing('sync_customers', ['id' => $invalidId]);
    }
}
