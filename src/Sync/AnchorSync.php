<?php

namespace Hamzi\Anchor\Sync;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

trait AnchorSync
{
    protected static bool $anchorLoggingDisabled = false;

    public static function bootAnchorSync(): void
    {
        static::creating(function (Model $model): void {
            $keyName = $model->getKeyName();
            if ($model->getAttribute($keyName) === null && ! $model->getIncrementing()) {
                $model->setAttribute($keyName, (string) Str::ulid());
            }
        });

        static::created(function (Model $model): void {
            static::recordAnchorChange($model, 'upsert');
        });

        static::updated(function (Model $model): void {
            static::recordAnchorChange($model, 'upsert');
        });

        static::deleted(function (Model $model): void {
            static::recordAnchorChange($model, 'delete');
        });
    }

    public static function withoutAnchorLogging(callable $callback): mixed
    {
        $previous = static::$anchorLoggingDisabled;
        static::$anchorLoggingDisabled = true;

        try {
            return $callback();
        } finally {
            static::$anchorLoggingDisabled = $previous;
        }
    }

    public function anchorSyncTable(): string
    {
        return $this->getTable();
    }

    /**
     * @return array<int, string>
     */
    public function anchorSyncColumns(): array
    {
        if (property_exists($this, 'syncable') && is_array($this->syncable)) {
            return $this->syncable;
        }

        return $this->getFillable();
    }

    /**
     * @return array<string, mixed>
     */
    public function anchorSyncRules(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function anchorSyncPayload(): array
    {
        $columns = $this->anchorSyncColumns();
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

    protected static function recordAnchorChange(Model $model, string $operation): void
    {
        if (static::$anchorLoggingDisabled) {
            return;
        }

        if (! Schema::hasTable('anchor_changes')) {
            return;
        }

        $nowMs = (int) floor(microtime(true) * 1000);
        $payload = $operation === 'delete' ? null : $model->anchorSyncPayload();
        $fieldTimestamps = [];

        if (is_array($payload)) {
            foreach (array_keys($payload) as $col) {
                $fieldTimestamps[$col] = $nowMs;
            }
        }

        DB::table('anchor_changes')->insert([
            'table_name' => $model->anchorSyncTable(),
            'record_id' => (string) $model->getKey(),
            'operation' => $operation,
            'payload' => $payload !== null ? json_encode($payload) : null,
            'field_timestamps' => $fieldTimestamps !== [] ? json_encode($fieldTimestamps) : null,
            'actor_id' => auth()->id() !== null ? (string) auth()->id() : null,
            'created_at' => now(),
        ]);
    }
}
