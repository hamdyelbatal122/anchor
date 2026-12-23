<?php

namespace Hamzi\Mooring\Tests;

use Hamzi\Mooring\Contracts\ConflictResolver;
use Hamzi\Mooring\Contracts\IdempotencyStore;
use Hamzi\Mooring\Data\SyncMutation;
use Hamzi\Mooring\Facades\Mooring;
use Hamzi\Mooring\Support\CacheIdempotencyStore;
use Hamzi\Mooring\Sync\Resolvers\FieldLastWriteWinsResolver;

class ArchitectureTest extends TestCase
{
    public function test_facade_exposes_manager_operations(): void
    {
        $this->assertTrue(Mooring::isEnabled());
        $this->assertSame([], Mooring::models());
    }

    public function test_default_contracts_are_bound_in_container(): void
    {
        $this->assertInstanceOf(FieldLastWriteWinsResolver::class, $this->app->make(ConflictResolver::class));
        $this->assertInstanceOf(CacheIdempotencyStore::class, $this->app->make(IdempotencyStore::class));
    }

    public function test_conflict_resolver_strategy_can_be_swapped(): void
    {
        $resolver = new FieldLastWriteWinsResolver;

        $resolved = $resolver->resolve(
            ['name' => 'New', 'phone' => 'Old'],
            ['name' => 200, 'phone' => 50],
            ['name' => 100, 'phone' => 100]
        );

        $this->assertSame(['name' => 'New'], $resolved['data']);
        $this->assertSame(['name' => 200, 'phone' => 100], $resolved['timestamps']);
    }

    public function test_sync_mutation_dto_parses_raw_arrays(): void
    {
        $dto = SyncMutation::fromArray([
            'id' => 'm-1',
            'table' => 'customers',
            'record_id' => '01J00000000000000000000000',
            'operation' => 'delete',
            'payload' => [],
            'field_timestamps' => ['name' => '12345'],
        ]);

        $this->assertSame('m-1', $dto->id);
        $this->assertTrue($dto->isDelete());
        $this->assertSame(['name' => 12345], $dto->fieldTimestamps);
    }
}
