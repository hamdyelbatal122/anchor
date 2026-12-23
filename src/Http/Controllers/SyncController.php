<?php

namespace Hamzi\Mooring\Http\Controllers;

use Hamzi\Mooring\Sync\SyncEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class SyncController extends Controller
{
    public function pull(Request $request, SyncEngine $engine): JsonResponse
    {
        $cursor = max(0, (int) $request->query('cursor', 0));
        $tablesParam = $request->query('tables');
        $tables = is_string($tablesParam) && trim($tablesParam) !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $tablesParam))))
            : null;

        return new JsonResponse(
            $engine->pull($request->user(), $cursor, $tables),
            200,
            ['Cache-Control' => 'no-store, no-cache, must-revalidate']
        );
    }

    public function push(Request $request, SyncEngine $engine): JsonResponse
    {
        $mutations = $request->input('mutations', []);
        if (! is_array($mutations)) {
            return new JsonResponse(['ok' => false, 'message' => 'Invalid mutations payload.'], 422);
        }

        return new JsonResponse(
            $engine->push($request->user(), $mutations),
            200,
            ['Cache-Control' => 'no-store, no-cache, must-revalidate']
        );
    }
}
