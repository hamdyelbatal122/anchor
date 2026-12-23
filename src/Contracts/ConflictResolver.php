<?php

namespace Hamzi\Mooring\Contracts;

interface ConflictResolver
{
    /**
     * Resolve incoming fields against existing server field timestamps.
     *
     * @param  array<string, mixed>  $incomingData
     * @param  array<string, int>  $incomingTimestamps
     * @param  array<string, int>  $serverTimestamps
     * @return array{data: array<string, mixed>, timestamps: array<string, int>}
     */
    public function resolve(
        array $incomingData,
        array $incomingTimestamps,
        array $serverTimestamps
    ): array;
}
