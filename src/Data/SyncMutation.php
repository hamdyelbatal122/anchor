<?php

namespace Hamzi\Mooring\Data;

readonly class SyncMutation
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, int>  $fieldTimestamps
     */
    public function __construct(
        public string $id,
        public string $table,
        public string $recordId,
        public string $operation,
        public array $payload,
        public array $fieldTimestamps,
    ) {}

    /**
     * @param  array<string, mixed>  $raw
     */
    public static function fromArray(array $raw): self
    {
        $timestamps = [];
        if (is_array($raw['field_timestamps'] ?? null)) {
            foreach ($raw['field_timestamps'] as $col => $ts) {
                $timestamps[(string) $col] = (int) $ts;
            }
        }

        return new self(
            id: (string) ($raw['id'] ?? ''),
            table: (string) ($raw['table'] ?? ''),
            recordId: (string) ($raw['record_id'] ?? ''),
            operation: (string) ($raw['operation'] ?? 'upsert'),
            payload: is_array($raw['payload'] ?? null) ? $raw['payload'] : [],
            fieldTimestamps: $timestamps,
        );
    }

    public function isDelete(): bool
    {
        return $this->operation === 'delete';
    }
}
