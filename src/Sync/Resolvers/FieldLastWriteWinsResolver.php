<?php

namespace Hamzi\Mooring\Sync\Resolvers;

use Hamzi\Mooring\Contracts\ConflictResolver;

class FieldLastWriteWinsResolver implements ConflictResolver
{
    /**
     * @param  array<string, mixed>  $incomingData
     * @param  array<string, int>  $incomingTimestamps
     * @param  array<string, int>  $serverTimestamps
     * @return array{data: array<string, mixed>, timestamps: array<string, int>}
     */
    public function resolve(
        array $incomingData,
        array $incomingTimestamps,
        array $serverTimestamps
    ): array {
        $mergedData = [];
        $mergedTimestamps = $serverTimestamps;
        $nowMs = (int) floor(microtime(true) * 1000);

        foreach ($incomingData as $column => $value) {
            $incomingTs = (int) ($incomingTimestamps[$column] ?? $nowMs);
            $serverTs = (int) ($serverTimestamps[$column] ?? 0);

            if ($incomingTs >= $serverTs) {
                $mergedData[$column] = $value;
                $mergedTimestamps[$column] = $incomingTs;
            }
        }

        return [
            'data' => $mergedData,
            'timestamps' => $mergedTimestamps,
        ];
    }
}
