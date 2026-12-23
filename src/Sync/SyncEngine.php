<?php

namespace Hamzi\Mooring\Sync;

use Hamzi\Mooring\Contracts\ConflictResolver;
use Hamzi\Mooring\Data\SyncMutation;
use Hamzi\Mooring\Sync\Resolvers\FieldLastWriteWinsResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class SyncEngine
{
    protected ConflictResolver $conflictResolver;

    public function __construct(
        protected SyncRegistry $registry,
        ?ConflictResolver $conflictResolver = null
    ) {
        $this->conflictResolver = $conflictResolver ?? new FieldLastWriteWinsResolver;
    }

    /**
     * @param  array<int, string>|null  $requestedTables
     * @return array<string, mixed>
     */
    public function pull(?Authenticatable $user, int $cursor = 0, ?array $requestedTables = null): array
    {
        $models = $this->filterRegisteredModels($requestedTables);

        if ($models === [] || ! Schema::hasTable('mooring_changes')) {
            return [
                'cursor' => $cursor,
                'tables' => array_keys($models),
                'changes' => [],
            ];
        }

        $latestSeq = (int) (DB::table('mooring_changes')->max('seq') ?? 0);

        if ($cursor <= 0) {
            return [
                'cursor' => $latestSeq,
                'tables' => array_keys($models),
                'changes' => $this->buildInitialSnapshot($models, $user),
            ];
        }

        $rows = DB::table('mooring_changes')
            ->whereIn('table_name', array_keys($models))
            ->where('seq', '>', $cursor)
            ->orderBy('seq')
            ->limit(1000)
            ->get();

        $changes = [];
        $nextCursor = $cursor;

        foreach ($rows as $row) {
            $nextCursor = max($nextCursor, (int) $row->seq);
            $table = (string) $row->table_name;
            $modelClass = $models[$table] ?? null;

            if ($modelClass === null) {
                continue;
            }

            if ($row->operation === 'delete') {
                $changes[] = [
                    'seq' => (int) $row->seq,
                    'table' => $table,
                    'record_id' => (string) $row->record_id,
                    'operation' => 'delete',
                    'payload' => null,
                ];

                continue;
            }

            $record = $this->scopedQuery($modelClass, $user)
                ->where((new $modelClass)->getKeyName(), $row->record_id)
                ->first();

            if (! $record) {
                continue;
            }

            $changes[] = [
                'seq' => (int) $row->seq,
                'table' => $table,
                'record_id' => (string) $record->getKey(),
                'operation' => 'upsert',
                'payload' => $this->extractPayload($record),
            ];
        }

        return [
            'cursor' => $nextCursor,
            'tables' => array_keys($models),
            'changes' => $changes,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $mutations
     * @return array<string, mixed>
     */
    public function push(?Authenticatable $user, array $mutations): array
    {
        $applied = [];
        $rejected = [];

        foreach ($mutations as $rawMutation) {
            $mutation = $rawMutation instanceof SyncMutation
                ? $rawMutation
                : SyncMutation::fromArray(is_array($rawMutation) ? $rawMutation : []);

            $modelClass = $this->registry->resolve($mutation->table);
            if ($modelClass === null) {
                $rejected[] = [
                    'id' => $mutation->id,
                    'error' => "Table [{$mutation->table}] is not registered for Mooring sync.",
                ];

                continue;
            }

            if ($mutation->recordId === '') {
                $rejected[] = [
                    'id' => $mutation->id,
                    'error' => 'Missing record_id.',
                ];

                continue;
            }

            /** @var Model $prototype */
            $prototype = new $modelClass;
            $keyName = $prototype->getKeyName();

            if ($mutation->isDelete()) {
                $existing = $this->scopedQuery($modelClass, $user)->where($keyName, $mutation->recordId)->first();
                if (! $existing && $modelClass::query()->where($keyName, $mutation->recordId)->exists()) {
                    $rejected[] = [
                        'id' => $mutation->id,
                        'error' => 'Unauthorized to delete this record.',
                    ];

                    continue;
                }
                if ($existing) {
                    $existing->delete();
                }
                $applied[] = $mutation->id;

                continue;
            }

            $allowedColumns = method_exists($prototype, 'mooringSyncColumns')
                ? $prototype->mooringSyncColumns()
                : $prototype->getFillable();

            $filteredData = $allowedColumns === []
                ? $mutation->payload
                : array_intersect_key($mutation->payload, array_flip($allowedColumns));

            unset($filteredData[$keyName]);

            $existing = $this->scopedQuery($modelClass, $user)->where($keyName, $mutation->recordId)->first();
            if (! $existing && $modelClass::query()->where($keyName, $mutation->recordId)->exists()) {
                $rejected[] = [
                    'id' => $mutation->id,
                    'error' => 'Unauthorized to modify this record.',
                ];

                continue;
            }
            $serverTimestamps = $this->latestFieldTimestamps($mutation->table, $mutation->recordId);

            $resolved = $this->conflictResolver->resolve(
                $filteredData,
                $mutation->fieldTimestamps,
                $serverTimestamps
            );
            $mergedData = $resolved['data'];
            $mergedTimestamps = $resolved['timestamps'];

            $rules = method_exists($prototype, 'mooringSyncRules') ? $prototype->mooringSyncRules() : [];
            if ($rules !== []) {
                $candidateData = $existing
                    ? array_merge($this->extractPayload($existing), $mergedData)
                    : $mergedData;

                $validator = Validator::make($candidateData, $rules);
                if ($validator->fails()) {
                    $rejected[] = [
                        'id' => $mutation->id,
                        'error' => $validator->errors()->first(),
                        'errors' => $validator->errors()->toArray(),
                    ];

                    continue;
                }
            }

            $saved = $this->persistMergedRecord($modelClass, $existing, $mutation->recordId, $mergedData);
            $this->writeChangeLog($mutation->table, (string) $saved->getKey(), 'upsert', $this->extractPayload($saved), $mergedTimestamps, $user);

            $applied[] = $mutation->id;
        }

        $nextCursor = Schema::hasTable('mooring_changes')
            ? (int) (DB::table('mooring_changes')->max('seq') ?? 0)
            : 0;

        return [
            'ok' => true,
            'applied' => $applied,
            'rejected' => $rejected,
            'cursor' => $nextCursor,
        ];
    }

    /**
     * @param  array<int, string>|null  $requestedTables
     * @return array<string, class-string<Model>>
     */
    protected function filterRegisteredModels(?array $requestedTables): array
    {
        $all = $this->registry->all();
        if ($requestedTables === null || $requestedTables === []) {
            return $all;
        }

        return array_intersect_key($all, array_flip($requestedTables));
    }

    /**
     * @param  array<string, class-string<Model>>  $models
     * @return array<int, array<string, mixed>>
     */
    protected function buildInitialSnapshot(array $models, ?Authenticatable $user): array
    {
        $changes = [];

        foreach ($models as $table => $modelClass) {
            $records = $this->scopedQuery($modelClass, $user)->get();
            foreach ($records as $record) {
                $changes[] = [
                    'seq' => 0,
                    'table' => $table,
                    'record_id' => (string) $record->getKey(),
                    'operation' => 'upsert',
                    'payload' => $this->extractPayload($record),
                ];
            }
        }

        return $changes;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return Builder<Model>
     */
    protected function scopedQuery(string $modelClass, ?Authenticatable $user): Builder
    {
        /** @var Builder<Model> $query */
        $query = $modelClass::query();

        if (method_exists($modelClass, 'scopeForMooringSync')) {
            $query->forMooringSync($user);
        }

        return $query;
    }

    /**
     * @return array<string, int>
     */
    protected function latestFieldTimestamps(string $table, string $recordId): array
    {
        if (! Schema::hasTable('mooring_changes')) {
            return [];
        }

        $raw = DB::table('mooring_changes')
            ->where('table_name', $table)
            ->where('record_id', $recordId)
            ->whereNotNull('field_timestamps')
            ->orderByDesc('seq')
            ->value('field_timestamps');

        if (! is_string($raw)) {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $attributes
     */
    protected function persistMergedRecord(string $modelClass, ?Model $existing, string $recordId, array $attributes): Model
    {
        $persist = function () use ($modelClass, $existing, $recordId, $attributes): Model {
            $model = $existing ?? new $modelClass;

            if (! $existing) {
                $model->setAttribute($model->getKeyName(), $recordId);
            }

            foreach ($attributes as $column => $value) {
                $model->setAttribute($column, $value);
            }

            $model->save();

            return $model;
        };

        if (method_exists($modelClass, 'withoutMooringLogging')) {
            return $modelClass::withoutMooringLogging($persist);
        }

        return $persist();
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @param  array<string, int>  $fieldTimestamps
     */
    protected function writeChangeLog(
        string $table,
        string $recordId,
        string $operation,
        ?array $payload,
        array $fieldTimestamps,
        ?Authenticatable $user
    ): void {
        if (! Schema::hasTable('mooring_changes')) {
            return;
        }

        DB::table('mooring_changes')->insert([
            'table_name' => $table,
            'record_id' => $recordId,
            'operation' => $operation,
            'payload' => $payload !== null ? json_encode($payload) : null,
            'field_timestamps' => $fieldTimestamps !== [] ? json_encode($fieldTimestamps) : null,
            'actor_id' => $user?->getAuthIdentifier() !== null ? (string) $user->getAuthIdentifier() : null,
            'created_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function extractPayload(Model $model): array
    {
        if (method_exists($model, 'mooringSyncPayload')) {
            return $model->mooringSyncPayload();
        }

        return $model->attributesToArray();
    }
}
