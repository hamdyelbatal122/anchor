<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

$storePath = storage_path('app/mooring_demo_notes.json');

$readNotes = static function () use ($storePath): array {
    if (! File::exists($storePath)) {
        return [];
    }

    $decoded = json_decode((string) File::get($storePath), true);

    return is_array($decoded) ? $decoded : [];
};

$appendNote = static function (array $note) use ($storePath, $readNotes): array {
    File::ensureDirectoryExists(dirname($storePath));
    $notes = $readNotes();
    array_unshift($notes, $note);
    File::put($storePath, json_encode($notes, JSON_PRETTY_PRINT));

    return $note;
};

Route::get('/', function () use ($readNotes) {
    return response()->view('demo', [
        'notes' => $readNotes(),
    ]);
});

Route::get('/never-visited', function () {
    return response('<!DOCTYPE html><html><head><title>Second Page</title></head><body><h1>Second Page</h1><p><a href="/">Back to Demo</a></p></body></html>', 200, [
        'Content-Type' => 'text/html; charset=utf-8',
    ]);
});

Route::post('/notes', function (Request $request) use ($appendNote) {
    $validated = $request->validate([
        'title' => ['required', 'string', 'max:120'],
        'source' => ['nullable', 'string', 'max:32'],
    ]);

    $note = $appendNote([
        'id' => uniqid('note_', true),
        'title' => $validated['title'],
        'source' => $validated['source'] ?? 'form',
        'created_at' => now()->format('H:i:s'),
    ]);

    if ($request->expectsJson()) {
        return response()->json(['ok' => true, 'note' => $note], 201);
    }

    return redirect('/');
});

Route::post('/notes/clear', function () use ($storePath) {
    if (File::exists($storePath)) {
        File::delete($storePath);
    }

    return redirect('/');
});
