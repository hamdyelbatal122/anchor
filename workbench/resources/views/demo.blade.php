<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Mooring Live Demo</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: #0f172a;
            color: #e2e8f0;
            padding: 32px 16px;
        }
        .container { max-width: 720px; margin: 0 auto; }
        h1 { margin: 0 0 6px; font-size: 26px; color: #f8fafc; }
        .sub { margin: 0 0 24px; color: #94a3b8; font-size: 14px; }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 14px; margin-bottom: 24px; }
        .card {
            background: #1e293b;
            border: 1px solid #334155;
            border-radius: 12px;
            padding: 16px;
        }
        .card h2 { margin: 0 0 10px; font-size: 15px; color: #f8fafc; }
        input[type="text"] {
            width: 100%;
            padding: 9px 11px;
            border-radius: 8px;
            border: 1px solid #475569;
            background: #0f172a;
            color: #f8fafc;
            font-size: 13px;
            margin-bottom: 10px;
        }
        button {
            width: 100%;
            padding: 9px 12px;
            border: 0;
            border-radius: 8px;
            background: #3b82f6;
            color: #fff;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
        }
        button:hover { background: #2563eb; }
        .btn-muted { background: #334155; width: auto; padding: 6px 12px; }
        .btn-muted:hover { background: #475569; }
        .list-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; }
        .note {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 10px 12px;
            background: #0f172a;
            border: 1px solid #334155;
            border-radius: 8px;
            margin-bottom: 8px;
            font-size: 14px;
        }
        .badge {
            font-size: 11px;
            padding: 2px 8px;
            border-radius: 999px;
            background: #334155;
            color: #cbd5e1;
            margin-right: 8px;
        }
        .time { font-size: 12px; color: #94a3b8; }
        .links { margin-top: 16px; font-size: 13px; color: #94a3b8; }
        .links a { color: #60a5fa; text-decoration: none; }
        .links a:hover { text-decoration: underline; }
        #log {
            margin-top: 16px;
            padding: 12px;
            background: #020617;
            border: 1px solid #1e293b;
            border-radius: 8px;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 12px;
            color: #94a3b8;
            min-height: 44px;
        }
    </style>
</head>
<body>
<div class="container">
    <h1>Mooring Live Demo</h1>
    <p class="sub">Toggle Offline in Chrome DevTools (Network tab), submit via Form, fetch, or XHR, then go back Online to watch automatic sync.</p>

    <div class="grid">
        <div class="card">
            <h2>1. Native HTML Form</h2>
            <form method="POST" action="/notes">
                @csrf
                <input type="hidden" name="source" value="form">
                <input type="text" name="title" placeholder="Note via form..." required>
                <button type="submit">Submit Form</button>
            </form>
        </div>

        <div class="card">
            <h2>2. fetch() JSON</h2>
            <input type="text" id="fetchInput" placeholder="Note via fetch...">
            <button type="button" id="fetchBtn">Send fetch()</button>
        </div>

        <div class="card">
            <h2>3. XMLHttpRequest (Axios/Inertia)</h2>
            <input type="text" id="xhrInput" placeholder="Note via XHR...">
            <button type="button" id="xhrBtn">Send XHR</button>
        </div>
    </div>

    <div class="card">
        <div class="list-head">
            <h2>Saved on Server ({{ count($notes) }})</h2>
            <form method="POST" action="/notes/clear" data-mooring-ignore style="margin:0;">
                @csrf
                <button type="submit" class="btn-muted">Clear</button>
            </form>
        </div>

        @forelse ($notes as $note)
            <div class="note">
                <div>
                    <span class="badge">{{ $note['source'] }}</span>
                    <span>{{ $note['title'] }}</span>
                </div>
                <span class="time">{{ $note['created_at'] }}</span>
            </div>
        @empty
            <p class="sub" style="margin:0;">No notes saved yet.</p>
        @endforelse
    </div>

    <div class="links">
        Test offline fallback page (do not visit while online): <a href="/never-visited">/never-visited</a>
    </div>

    <div id="log">Ready.</div>
</div>

<script>
    const logEl = document.getElementById('log');
    const csrf = () => document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    const log = (msg) => { logEl.textContent = `[${new Date().toLocaleTimeString()}] ${msg}`; };

    document.getElementById('fetchBtn').addEventListener('click', async () => {
        const input = document.getElementById('fetchInput');
        const title = input.value.trim();
        if (!title) return;

        const res = await fetch('/notes', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf(),
            },
            body: JSON.stringify({ title, source: 'fetch' }),
        });
        const data = await res.json();
        input.value = '';
        if (data.queued) {
            log('fetch() queued offline: ' + data.idempotency_key);
        } else {
            window.location.reload();
        }
    });

    document.getElementById('xhrBtn').addEventListener('click', () => {
        const input = document.getElementById('xhrInput');
        const title = input.value.trim();
        if (!title) return;

        const xhr = new XMLHttpRequest();
        xhr.open('POST', '/notes', true);
        xhr.setRequestHeader('Content-Type', 'application/json');
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-CSRF-TOKEN', csrf());
        xhr.onload = () => {
            const data = JSON.parse(xhr.responseText || '{}');
            input.value = '';
            if (data.queued) {
                log('XHR queued offline: ' + data.idempotency_key);
            } else {
                window.location.reload();
            }
        };
        xhr.send(JSON.stringify({ title, source: 'xhr' }));
    });

    window.addEventListener('mooring:synced', () => {
        log('Queued item synced! Reloading...');
        setTimeout(() => window.location.reload(), 600);
    });
</script>
</body>
</html>
