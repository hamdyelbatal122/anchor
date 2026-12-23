<?php

namespace Hamzi\Mooring\Sync;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

trait MooringSync
{
    protected static bool $mooringLoggingDisabled = false;

    public static function bootMooringSync(): void
    {
        static::creating(function (Model $model): void {
            $keyName = $model->getKeyName();
            if ($model->getAttribute($keyName) === null && ! $model->getIncrementing()) {
                $model->setAttribute($keyName, (string) Str::ulid());
            }
        });

        static::created(function (Model $model): void {
            static::recordMooringChange($model, 'upsert');
        });

        static::updated(function (Model $model): void {
            static::recordMooringChange($model, 'upsert');
        });

        static::deleted(function (Model $model): void {
            static::recordMooringChange($model, 'delete');
        });
    }

    public static function withoutMooringLogging(callable $callback): mixed
    {
        $previous = static::$mooringLoggingDisabled;
        static::$mooringLoggingDisabled = true;

        try {
            return $callback();
        } finally {
            static::$mooringLoggingDisabled = $previous;
        }
    }

    public function mooringSyncTable(): string
    {
        return $this->getTable();
    }

    /**
     * @return array<int, string>
     */
    public function mooringSyncColumns(): array
    {
        if (property_exists($this, 'syncable') && is_array($this->syncable)) {
            return $this->syncable;
        }

        return $this->getFillable();
    }

    /**
     * @return array<string, mixed>
     */
    public function mooringSyncRules(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function mooringSyncPayload(): array
    {
        $columns = $this->mooringSyncColumns();
        $data = [$this->getKeyName() => (string) $this->getKey()];

        if ($columns === []) {
            foreach ($this->attributesToArray() as $key => $value) {
                $data[$key] = $value;
            }

            return $data;
        }

        foreach ($columns as $column) {
            $data[$column] = $this->getAttribute($column);
        }

        return $data;
    }

    protected static function recordMooringChange(Model $model, string $operation): void
    {
        if (static::$mooringLoggingDisabled) {
            return;
        }

        if (! Schema::hasTable('mooring_changes')) {
            return;
        }

        $nowMs = (int) floor(microtime(true) * 1000);
        $payload = $operation === 'delete' ? null : $model->mooringSyncPayload();
        $fieldTimestamps = [];

        if (is_array($payload)) {
            foreach (array_keys($payload) as $col) {
                $fieldTimestamps[$col] = $nowMs;
            }
        }

        DB::table('mooring_changes')->insert([
            'table_name' => $model->mooringSyncTable(),
            'record_id' => (string) $model->getKey(),
            'operation' => $operation,
            'payload' => $payload !== null ? json_encode($payload) : null,
            'field_timestamps' => $fieldTimestamps !== [] ? json_encode($fieldTimestamps) : null,
            'actor_id' => auth()->id() !== null ? (string) auth()->id() : null,
            'created_at' => now(),
        ]);
    }
}
