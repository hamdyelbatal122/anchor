(function () {
    'use strict';

    if (window.Mooring) {
        return;
    }

    const config = window.__MOORING__ || {
        prefix: '/_mooring',
        swUrl: '/_mooring/sw.js',
        pingUrl: '/_mooring/ping',
        syncPullUrl: '/_mooring/sync/pull',
        syncPushUrl: '/_mooring/sync/push',
        cacheVersion: 'v1',
        exclude: [],
        idempotencyHeader: 'X-Mooring-Idempotency-Key',
        sync: {
            interceptForms: true,
            interceptFetch: true,
            interceptXhr: true,
            maxRetries: 5,
            pingIntervalMs: 15000,
            clearOnLogout: true,
        },
        widget: {
            enabled: true,
            position: 'bottom-right',
            theme: 'auto',
            showWhenOnline: false,
            dir: 'auto',
        },
    };

    const DB_NAME = 'mooring_db';
    const DB_VERSION = 2;
    const STORE_NAME = 'queue';
    const RECORDS_STORE = 'records';
    const MUTATIONS_STORE = 'sync_mutations';
    const META_STORE = 'sync_meta';
    const MUTATING_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];
    const originalFetch = window.fetch.bind(window);

    let dbPromise = null;
    let isSyncing = false;
    let isDataSyncing = false;
    let onlineState = navigator.onLine;
    let listeners = {};
    let ui = null;
    let lastQueuedFingerprint = null;
    let lastQueuedAt = 0;

    const ULID_CHARS = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    function generateUlid() {
        let time = Date.now();
        let timePart = '';
        for (let i = 0; i < 10; i++) {
            timePart = ULID_CHARS[time % 32] + timePart;
            time = Math.floor(time / 32);
        }
        let randPart = '';
        const bytes = new Uint8Array(16);
        if (window.crypto && typeof window.crypto.getRandomValues === 'function') {
            window.crypto.getRandomValues(bytes);
        } else {
            for (let i = 0; i < 16; i++) bytes[i] = Math.floor(Math.random() * 256);
        }
        for (let i = 0; i < 16; i++) {
            randPart += ULID_CHARS[bytes[i] % 32];
        }
        return timePart + randPart;
    }

    function generateId() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        return 'mrn-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
    }

    function matchesPattern(pathname, pattern) {
        const normalizedPath = pathname.replace(/^\/+/, '');
        const normalizedPattern = String(pattern || '').replace(/^\/+/, '');
        if (!normalizedPattern) return false;
        const escaped = normalizedPattern
            .replace(/[.+?^${}()|[\]\\]/g, '\\$&')
            .replace(/\*/g, '.*');
        return new RegExp(`^${escaped}$`, 'i').test(normalizedPath);
    }

    function isExcludedUrl(urlString) {
        try {
            const url = new URL(urlString, window.location.origin);
            if (url.origin !== window.location.origin) return true;
            if (url.pathname.startsWith(config.prefix)) return true;
            return (config.exclude || []).some((p) => matchesPattern(url.pathname, p));
        } catch {
            return true;
        }
    }

    function emit(eventName, detail) {
        (listeners[eventName] || []).forEach((fn) => {
            try {
                fn(detail);
            } catch (_) { }
        });
        window.dispatchEvent(new CustomEvent(`mooring:${eventName}`, { detail }));
    }

    function on(eventName, fn) {
        if (!listeners[eventName]) listeners[eventName] = [];
        listeners[eventName].push(fn);
        return () => {
            listeners[eventName] = (listeners[eventName] || []).filter((f) => f !== fn);
        };
    }

    function openDb() {
        if (dbPromise) return dbPromise;

        dbPromise = new Promise((resolve, reject) => {
            const req = indexedDB.open(DB_NAME, DB_VERSION);
            req.onupgradeneeded = () => {
                const db = req.result;
                if (!db.objectStoreNames.contains(STORE_NAME)) {
                    const store = db.createObjectStore(STORE_NAME, { keyPath: 'id' });
                    store.createIndex('createdAt', 'createdAt', { unique: false });
                }
                if (!db.objectStoreNames.contains(RECORDS_STORE)) {
                    const records = db.createObjectStore(RECORDS_STORE, { keyPath: ['_table', 'id'] });
                    records.createIndex('by_table', '_table', { unique: false });
                }
                if (!db.objectStoreNames.contains(MUTATIONS_STORE)) {
                    const muts = db.createObjectStore(MUTATIONS_STORE, { keyPath: 'id' });
                    muts.createIndex('createdAt', 'createdAt', { unique: false });
                }
                if (!db.objectStoreNames.contains(META_STORE)) {
                    db.createObjectStore(META_STORE, { keyPath: 'key' });
                }
            };
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => reject(req.error);
        });

        return dbPromise;
    }

    async function dbGetAll() {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(STORE_NAME, 'readonly');
            const req = tx.objectStore(STORE_NAME).getAll();
            req.onsuccess = () => {
                const items = (req.result || []).sort((a, b) => a.createdAt - b.createdAt);
                resolve(items);
            };
            req.onerror = () => reject(req.error);
        });
    }

    async function dbPut(item) {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(STORE_NAME, 'readwrite');
            tx.objectStore(STORE_NAME).put(item);
            tx.oncomplete = () => resolve(item);
            tx.onerror = () => reject(tx.error);
        });
    }

    async function dbDelete(id) {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(STORE_NAME, 'readwrite');
            tx.objectStore(STORE_NAME).delete(id);
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error);
        });
    }

    async function dbClear() {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction([STORE_NAME, RECORDS_STORE, MUTATIONS_STORE, META_STORE], 'readwrite');
            tx.objectStore(STORE_NAME).clear();
            tx.objectStore(RECORDS_STORE).clear();
            tx.objectStore(MUTATIONS_STORE).clear();
            tx.objectStore(META_STORE).clear();
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error);
        });
    }

    async function metaGet(key, fallback) {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(META_STORE, 'readonly');
            const req = tx.objectStore(META_STORE).get(key);
            req.onsuccess = () => resolve(req.result ? req.result.value : fallback);
            req.onerror = () => reject(req.error);
        });
    }

    async function metaSet(key, value) {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(META_STORE, 'readwrite');
            tx.objectStore(META_STORE).put({ key, value });
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error);
        });
    }

    async function recordsGetByTable(table) {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(RECORDS_STORE, 'readonly');
            const req = tx.objectStore(RECORDS_STORE).index('by_table').getAll(table);
            req.onsuccess = () => {
                const rows = (req.result || []).map((row) => {
                    const clean = Object.assign({}, row);
                    delete clean._table;
                    return clean;
                });
                resolve(rows);
            };
            req.onerror = () => reject(req.error);
        });
    }

    async function recordGet(table, id) {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(RECORDS_STORE, 'readonly');
            const req = tx.objectStore(RECORDS_STORE).get([table, String(id)]);
            req.onsuccess = () => {
                if (!req.result) return resolve(null);
                const clean = Object.assign({}, req.result);
                delete clean._table;
                resolve(clean);
            };
            req.onerror = () => reject(req.error);
        });
    }

    async function recordPut(table, row) {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(RECORDS_STORE, 'readwrite');
            const stored = Object.assign({}, row, { _table: table, id: String(row.id) });
            tx.objectStore(RECORDS_STORE).put(stored);
            tx.oncomplete = () => resolve(row);
            tx.onerror = () => reject(tx.error);
        });
    }

    async function recordDelete(table, id) {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(RECORDS_STORE, 'readwrite');
            tx.objectStore(RECORDS_STORE).delete([table, String(id)]);
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error);
        });
    }

    async function mutationsGetAll() {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(MUTATIONS_STORE, 'readonly');
            const req = tx.objectStore(MUTATIONS_STORE).getAll();
            req.onsuccess = () => resolve((req.result || []).sort((a, b) => a.createdAt - b.createdAt));
            req.onerror = () => reject(req.error);
        });
    }

    async function mutationPut(mutation) {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(MUTATIONS_STORE, 'readwrite');
            tx.objectStore(MUTATIONS_STORE).put(mutation);
            tx.oncomplete = () => resolve(mutation);
            tx.onerror = () => reject(tx.error);
        });
    }

    async function mutationDelete(id) {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(MUTATIONS_STORE, 'readwrite');
            tx.objectStore(MUTATIONS_STORE).delete(id);
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error);
        });
    }

    function createTableQuery(tableName) {
        const filters = [];
        let sortField = null;
        let sortDir = 'asc';
        let maxRows = null;

        function matches(row) {
            return filters.every(([field, op, val]) => {
                const actual = row[field];
                if (op === '=') return actual === val;
                if (op === '!=') return actual !== val;
                if (op === '>') return actual > val;
                if (op === '>=') return actual >= val;
                if (op === '<') return actual < val;
                if (op === '<=') return actual <= val;
                if (op === 'contains') {
                    return String(actual ?? '').toLowerCase().includes(String(val ?? '').toLowerCase());
                }
                return true;
            });
        }

        const api = {
            where(field, opOrVal, maybeVal) {
                if (arguments.length === 2) {
                    filters.push([field, '=', opOrVal]);
                } else {
                    filters.push([field, opOrVal, maybeVal]);
                }
                return api;
            },
            orderBy(field, dir) {
                sortField = field;
                sortDir = String(dir || 'asc').toLowerCase() === 'desc' ? 'desc' : 'asc';
                return api;
            },
            limit(n) {
                maxRows = Math.max(0, Number(n));
                return api;
            },
            async get() {
                let rows = (await recordsGetByTable(tableName)).filter(matches);
                if (sortField) {
                    rows.sort((a, b) => {
                        if (a[sortField] === b[sortField]) return 0;
                        const cmp = a[sortField] > b[sortField] ? 1 : -1;
                        return sortDir === 'desc' ? -cmp : cmp;
                    });
                }
                if (maxRows !== null) {
                    rows = rows.slice(0, maxRows);
                }
                return rows;
            },
            async first() {
                const rows = await api.limit(1).get();
                return rows[0] || null;
            },
            async count() {
                const rows = await api.get();
                return rows.length;
            },
            async find(id) {
                return recordGet(tableName, id);
            },
            async create(data) {
                const nowMs = Date.now();
                const id = data && data.id ? String(data.id) : generateUlid();
                const row = Object.assign({}, data, { id });
                const fieldTimestamps = {};
                Object.keys(row).forEach((k) => {
                    fieldTimestamps[k] = nowMs;
                });

                await recordPut(tableName, row);
                await mutationPut({
                    id: generateId(),
                    table: tableName,
                    record_id: id,
                    operation: 'upsert',
                    payload: row,
                    field_timestamps: fieldTimestamps,
                    createdAt: nowMs,
                    status: 'pending',
                });

                emit('local-write', { table: tableName, operation: 'create', record: row });
                refreshUI();
                if (navigator.onLine) {
                    syncData();
                }
                return row;
            },
            async update(id, data) {
                const nowMs = Date.now();
                const existing = (await recordGet(tableName, id)) || { id: String(id) };
                const updated = Object.assign({}, existing, data, { id: String(id) });
                const fieldTimestamps = {};
                Object.keys(data || {}).forEach((k) => {
                    fieldTimestamps[k] = nowMs;
                });

                await recordPut(tableName, updated);
                await mutationPut({
                    id: generateId(),
                    table: tableName,
                    record_id: String(id),
                    operation: 'upsert',
                    payload: data,
                    field_timestamps: fieldTimestamps,
                    createdAt: nowMs,
                    status: 'pending',
                });

                emit('local-write', { table: tableName, operation: 'update', record: updated });
                refreshUI();
                if (navigator.onLine) {
                    syncData();
                }
                return updated;
            },
            async delete(id) {
                const nowMs = Date.now();
                await recordDelete(tableName, id);
                await mutationPut({
                    id: generateId(),
                    table: tableName,
                    record_id: String(id),
                    operation: 'delete',
                    payload: null,
                    field_timestamps: {},
                    createdAt: nowMs,
                    status: 'pending',
                });

                emit('local-write', { table: tableName, operation: 'delete', id: String(id) });
                refreshUI();
                if (navigator.onLine) {
                    syncData();
                }
            },
        };

        return api;
    }

    async function syncData(tables) {
        if (isDataSyncing || !config.syncPullUrl || !config.syncPushUrl) return null;

        const ping = await pingServer();
        if (!ping || !ping.ok) {
            onlineState = false;
            refreshUI();
            return null;
        }

        onlineState = true;
        isDataSyncing = true;
        refreshUI();

        try {
            const pending = (await mutationsGetAll()).filter((m) => m.status === 'pending');
            if (pending.length > 0) {
                const pushRes = await originalFetch(config.syncPushUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': ping.csrf_token || '',
                        [config.idempotencyHeader]: pending.map((m) => m.id).join(','),
                    },
                    body: JSON.stringify({ mutations: pending }),
                });

                if (pushRes.ok) {
                    const pushJson = await pushRes.json();
                    for (const appliedId of pushJson.applied || []) {
                        await mutationDelete(appliedId);
                    }
                    for (const rej of pushJson.rejected || []) {
                        const target = pending.find((m) => m.id === rej.id);
                        if (target) {
                            target.status = 'failed';
                            target.lastError = rej.error || 'Rejected by server';
                            await mutationPut(target);
                            emit('data-rejected', rej);
                        }
                    }
                }
            }

            const cursor = Number(await metaGet('cursor', 0));
            const qs = new URLSearchParams({ cursor: String(cursor) });
            if (Array.isArray(tables) && tables.length > 0) {
                qs.set('tables', tables.join(','));
            }

            const pullRes = await originalFetch(`${config.syncPullUrl}?${qs.toString()}`, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' },
            });

            if (pullRes.ok) {
                const pullJson = await pullRes.json();
                for (const change of pullJson.changes || []) {
                    if (change.operation === 'delete') {
                        await recordDelete(change.table, change.record_id);
                    } else if (change.payload) {
                        await recordPut(change.table, Object.assign({ id: change.record_id }, change.payload));
                    }
                }
                if (typeof pullJson.cursor === 'number') {
                    await metaSet('cursor', pullJson.cursor);
                }
                emit('data-synced', pullJson);
                return pullJson;
            }
        } catch (_) {
            onlineState = false;
        } finally {
            isDataSyncing = false;
            refreshUI();
        }

        return null;
    }

    function serializeHeaders(headers) {
        const result = {};
        if (!headers) return result;
        if (headers instanceof Headers) {
            headers.forEach((v, k) => {
                result[k.toLowerCase()] = v;
            });
        } else if (Array.isArray(headers)) {
            headers.forEach(([k, v]) => {
                result[String(k).toLowerCase()] = String(v);
            });
        } else if (typeof headers === 'object') {
            Object.keys(headers).forEach((k) => {
                result[k.toLowerCase()] = String(headers[k]);
            });
        }
        return result;
    }

    async function serializeBody(body) {
        if (body == null) {
            return { bodyType: 'none', body: null };
        }
        if (body instanceof FormData) {
            const entries = [];
            for (const [name, value] of body.entries()) {
                if (value instanceof File || value instanceof Blob) {
                    entries.push({
                        name,
                        isFile: true,
                        fileName: value.name || 'upload.bin',
                        fileType: value.type || 'application/octet-stream',
                        value,
                    });
                } else {
                    entries.push({ name, isFile: false, value: String(value) });
                }
            }
            return { bodyType: 'formdata', body: entries };
        }
        if (body instanceof URLSearchParams) {
            return { bodyType: 'urlencoded', body: body.toString() };
        }
        if (typeof body === 'string') {
            return { bodyType: 'text', body };
        }
        if (body instanceof Blob) {
            return { bodyType: 'blob', body };
        }
        return { bodyType: 'text', body: String(body) };
    }

    function deserializeBody(item, freshCsrfToken) {
        if (item.bodyType === 'none' || item.body == null) {
            return undefined;
        }
        if (item.bodyType === 'formdata' && Array.isArray(item.body)) {
            const fd = new FormData();
            item.body.forEach((entry) => {
                if (entry.isFile && entry.value instanceof Blob) {
                    fd.append(entry.name, entry.value, entry.fileName || 'upload.bin');
                } else if (entry.name === '_token' && freshCsrfToken) {
                    fd.append('_token', freshCsrfToken);
                } else {
                    fd.append(entry.name, entry.value);
                }
            });
            return fd;
        }
        if (item.bodyType === 'urlencoded') {
            const params = new URLSearchParams(item.body);
            if (freshCsrfToken && params.has('_token')) {
                params.set('_token', freshCsrfToken);
            }
            return params;
        }
        if (item.bodyType === 'text' && typeof item.body === 'string') {
            if (freshCsrfToken && item.headers && (item.headers['content-type'] || '').includes('application/json')) {
                try {
                    const parsed = JSON.parse(item.body);
                    if (parsed && typeof parsed === 'object' && '_token' in parsed) {
                        parsed._token = freshCsrfToken;
                        return JSON.stringify(parsed);
                    }
                } catch (_) { }
            }
            return item.body;
        }
        return item.body;
    }

    function computeFingerprint(method, normalizedUrl, serialized) {
        let bodyKey = '';
        if (serialized.bodyType === 'formdata' && Array.isArray(serialized.body)) {
            bodyKey = serialized.body
                .map((e) => (e.isFile ? `${e.name}:file:${e.fileName}` : `${e.name}=${e.value}`))
                .join('&');
        } else if (typeof serialized.body === 'string') {
            bodyKey = serialized.body;
        }
        return `${method}|${normalizedUrl}|${serialized.bodyType}|${bodyKey}`;
    }

    async function enqueueRequest({ url, method, headers, body, label }) {
        const serialized = await serializeBody(body);
        const normalizedUrl = new URL(url, window.location.origin).href;
        const pathLabel = new URL(normalizedUrl).pathname;
        const upperMethod = method.toUpperCase();

        const fp = computeFingerprint(upperMethod, normalizedUrl, serialized);
        const now = Date.now();
        if (fp === lastQueuedFingerprint && now - lastQueuedAt < 1000) {
            const existing = await dbGetAll();
            const latest = existing[existing.length - 1];
            if (latest) {
                return latest;
            }
        }
        lastQueuedFingerprint = fp;
        lastQueuedAt = now;

        const item = {
            id: generateId(),
            url: normalizedUrl,
            method: upperMethod,
            headers: serializeHeaders(headers),
            bodyType: serialized.bodyType,
            body: serialized.body,
            label: label || `${upperMethod} ${pathLabel}`,
            createdAt: now,
            retries: 0,
            status: 'pending',
            lastError: null,
        };

        await dbPut(item);
        emit('queued', item);
        refreshUI();
        showToast('Saved offline. Will sync automatically when back online.');
        return item;
    }

    async function pingServer() {
        try {
            const res = await originalFetch(config.pingUrl, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' },
            });
            if (!res.ok) return null;
            const data = await res.json();
            if (data && data.csrf_token) {
                updateDomCsrf(data.csrf_token);
            }
            return data;
        } catch {
            return null;
        }
    }

    function updateDomCsrf(token) {
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) meta.setAttribute('content', token);
        document.querySelectorAll('input[name="_token"]').forEach((input) => {
            input.value = token;
        });
    }

    async function syncQueue(onlyId) {
        if (isSyncing) return;

        const items = await dbGetAll();
        const targets = items.filter((item) => {
            if (onlyId) return item.id === onlyId;
            return item.status === 'pending';
        });

        if (targets.length === 0) {
            refreshUI();
            return;
        }

        const ping = await pingServer();
        if (!ping || !ping.ok) {
            onlineState = false;
            refreshUI();
            return;
        }

        onlineState = true;
        isSyncing = true;
        refreshUI();

        const freshCsrf = ping.csrf_token || null;
        let syncedCount = 0;

        for (const item of targets) {
            item.status = 'syncing';
            await dbPut(item);
            refreshUI();

            const headers = Object.assign({}, item.headers || {});
            headers[config.idempotencyHeader] = item.id;
            if (freshCsrf) {
                headers['x-csrf-token'] = freshCsrf;
            }
            if (item.bodyType === 'formdata') {
                delete headers['content-type'];
            }

            try {
                const res = await originalFetch(item.url, {
                    method: item.method,
                    headers,
                    body: deserializeBody(item, freshCsrf),
                    credentials: 'same-origin',
                });

                if (res.ok || (res.status >= 300 && res.status < 400)) {
                    await dbDelete(item.id);
                    syncedCount++;
                    emit('synced', { item, status: res.status });
                } else if (res.status >= 400 && res.status < 500) {
                    let errMsg = `HTTP ${res.status}`;
                    try {
                        const json = await res.clone().json();
                        if (json && json.message) errMsg = json.message;
                    } catch (_) { }
                    item.status = 'failed';
                    item.lastError = errMsg;
                    await dbPut(item);
                    emit('failed', { item, status: res.status, error: errMsg });
                } else {
                    item.retries = (item.retries || 0) + 1;
                    item.status = item.retries >= config.sync.maxRetries ? 'failed' : 'pending';
                    item.lastError = `Server error (${res.status})`;
                    await dbPut(item);
                    break;
                }
            } catch (err) {
                item.retries = (item.retries || 0) + 1;
                item.status = 'pending';
                item.lastError = 'Network unreachable';
                await dbPut(item);
                onlineState = false;
                break;
            }
        }

        isSyncing = false;
        refreshUI();

        if (syncedCount > 0) {
            showToast(`Synced ${syncedCount} offline ${syncedCount === 1 ? 'change' : 'changes'}.`, 'success');
        }
    }

    function installFetchInterceptor() {
        if (!config.sync.interceptFetch) return;

        window.fetch = async function (input, init) {
            const req = input instanceof Request ? input : null;
            const url = req ? req.url : String(input);
            const method = ((init && init.method) || (req && req.method) || 'GET').toUpperCase();

            if (!MUTATING_METHODS.includes(method) || isExcludedUrl(url)) {
                return originalFetch(input, init);
            }

            const headers = serializeHeaders((init && init.headers) || (req && req.headers));
            const rawBody = init && init.body !== undefined ? init.body : null;

            const queueAndRespond = async () => {
                let bodyToStore = rawBody;
                if (bodyToStore === null && req) {
                    try {
                        bodyToStore = await req.clone().text();
                    } catch (_) {
                        bodyToStore = null;
                    }
                }
                const queued = await enqueueRequest({ url, method, headers, body: bodyToStore });
                return new Response(
                    JSON.stringify({
                        ok: true,
                        offline: true,
                        queued: true,
                        idempotency_key: queued.id,
                    }),
                    {
                        status: 202,
                        statusText: 'Accepted',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-Mooring-Queued': 'true',
                            [config.idempotencyHeader]: queued.id,
                        },
                    }
                );
            };

            if (!navigator.onLine) {
                onlineState = false;
                return queueAndRespond();
            }

            try {
                return await originalFetch(input, init);
            } catch (err) {
                onlineState = false;
                refreshUI();
                return queueAndRespond();
            }
        };
    }

    function installXhrInterceptor() {
        if (!config.sync.interceptXhr || typeof window.XMLHttpRequest !== 'function') return;

        const proto = window.XMLHttpRequest.prototype;
        const origOpen = proto.open;
        const origSetRequestHeader = proto.setRequestHeader;
        const origSend = proto.send;

        function respondQueued(xhr, queued) {
            const payload = JSON.stringify({
                ok: true,
                offline: true,
                queued: true,
                idempotency_key: queued.id,
            });

            const headerMap = {
                'content-type': 'application/json',
                'x-mooring-queued': 'true',
                [config.idempotencyHeader.toLowerCase()]: queued.id,
            };

            const rawHeaders = Object.keys(headerMap)
                .map((k) => `${k}: ${headerMap[k]}`)
                .join('\r\n');

            try {
                Object.defineProperty(xhr, 'readyState', { configurable: true, value: 4 });
                Object.defineProperty(xhr, 'status', { configurable: true, value: 202 });
                Object.defineProperty(xhr, 'statusText', { configurable: true, value: 'Accepted' });
                Object.defineProperty(xhr, 'responseText', { configurable: true, value: payload });
                Object.defineProperty(xhr, 'response', {
                    configurable: true,
                    value: xhr.responseType === 'json' ? JSON.parse(payload) : payload,
                });
                xhr.getResponseHeader = (name) => headerMap[String(name || '').toLowerCase()] || null;
                xhr.getAllResponseHeaders = () => rawHeaders;
            } catch (_) { }

            ['readystatechange', 'load', 'loadend'].forEach((type) => {
                const evt = new ProgressEvent(type);
                const handler = xhr[`on${type}`];
                if (typeof handler === 'function') {
                    try {
                        handler.call(xhr, evt);
                    } catch (_) { }
                }
                xhr.dispatchEvent(evt);
            });
        }

        proto.open = function (method, url) {
            this._mooringMethod = String(method || 'GET').toUpperCase();
            this._mooringUrl = String(url || '');
            this._mooringHeaders = {};
            return origOpen.apply(this, arguments);
        };

        proto.setRequestHeader = function (name, value) {
            if (this._mooringHeaders) {
                this._mooringHeaders[String(name).toLowerCase()] = String(value);
            }
            return origSetRequestHeader.apply(this, arguments);
        };

        proto.send = function (body) {
            const method = this._mooringMethod || 'GET';
            const url = this._mooringUrl || '';

            if (!MUTATING_METHODS.includes(method) || isExcludedUrl(url)) {
                return origSend.apply(this, arguments);
            }

            const headers = this._mooringHeaders || {};

            if (!navigator.onLine) {
                onlineState = false;
                enqueueRequest({ url, method, headers, body }).then((queued) => {
                    respondQueued(this, queued);
                });
                return;
            }

            this.addEventListener(
                'error',
                () => {
                    if (this.status === 0) {
                        onlineState = false;
                        refreshUI();
                        enqueueRequest({ url, method, headers, body });
                    }
                },
                { once: true }
            );

            return origSend.apply(this, arguments);
        };
    }

    function installFormInterceptor() {
        if (!config.sync.interceptForms) return;

        document.addEventListener(
            'submit',
            async (event) => {
                if (event.defaultPrevented) return;

                const form = event.target;
                if (!(form instanceof HTMLFormElement)) return;
                if (form.hasAttribute('data-mooring-ignore')) return;

                const action = form.getAttribute('action') || window.location.href;
                const rawMethod = (form.getAttribute('method') || 'GET').toUpperCase();
                if (rawMethod === 'GET') return;

                if (config.sync.clearOnLogout && /\/logout\/?$/i.test(new URL(action, window.location.origin).pathname)) {
                    clearAllCaches();
                    return;
                }

                if (isExcludedUrl(action) || navigator.onLine) {
                    return;
                }

                event.preventDefault();
                onlineState = false;

                const formData = new FormData(form);
                const spoofed = formData.get('_method');
                const effectiveMethod = spoofed ? String(spoofed).toUpperCase() : rawMethod;
                const label = form.getAttribute('data-mooring-label') || `${effectiveMethod} ${new URL(action, window.location.origin).pathname}`;

                await enqueueRequest({
                    url: action,
                    method: rawMethod,
                    headers: { Accept: 'application/json' },
                    body: formData,
                    label,
                });

                form.dispatchEvent(new CustomEvent('mooring:form-queued', { bubbles: true }));
            },
            false
        );
    }

    async function clearAllCaches() {
        await dbClear();
        if (navigator.serviceWorker && navigator.serviceWorker.controller) {
            navigator.serviceWorker.controller.postMessage({ type: 'CLEAR_CACHES' });
        }
        refreshUI();
    }

    function mountWidget() {
        if (!config.widget || !config.widget.enabled) return;

        const host = document.createElement('div');
        host.id = 'mooring-widget-host';
        const shadow = host.attachShadow({ mode: 'open' });

        const pos = config.widget.position || 'bottom-right';
        const posCss = {
            'bottom-right': 'bottom: 18px; right: 18px; align-items: flex-end;',
            'bottom-left': 'bottom: 18px; left: 18px; align-items: flex-start;',
            'top-right': 'top: 18px; right: 18px; align-items: flex-end;',
            'top-left': 'top: 18px; left: 18px; align-items: flex-start;',
        }[pos] || 'bottom: 18px; right: 18px; align-items: flex-end;';

        const dir = config.widget.dir === 'auto' ? (document.documentElement.dir || 'ltr') : config.widget.dir;
        const themeMode = config.widget.theme || 'auto';
        const isLight =
            themeMode === 'light' ||
            (themeMode === 'auto' && window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches);

        const colors = isLight
            ? {
                  bg: 'rgba(255,255,255,0.95)',
                  panelBg: '#ffffff',
                  itemBg: '#f1f5f9',
                  border: '#cbd5e1',
                  headBorder: '#e2e8f0',
                  text: '#0f172a',
                  muted: '#475569',
                  btnBg: '#e2e8f0',
                  btnHover: '#cbd5e1',
                  btnText: '#0f172a',
                  err: '#dc2626',
                  dangerBg: 'rgba(220,38,38,0.12)',
                  dangerHover: 'rgba(220,38,38,0.22)',
                  dangerText: '#b91c1c',
              }
            : {
                  bg: 'rgba(15,23,42,0.92)',
                  panelBg: '#0f172a',
                  itemBg: '#1e293b',
                  border: '#334155',
                  headBorder: '#1e293b',
                  text: '#f8fafc',
                  muted: '#94a3b8',
                  btnBg: '#334155',
                  btnHover: '#475569',
                  btnText: '#f8fafc',
                  err: '#f87171',
                  dangerBg: 'rgba(239,68,68,0.18)',
                  dangerHover: 'rgba(239,68,68,0.32)',
                  dangerText: '#fca5a5',
              };

        shadow.innerHTML = `
<style>
  :host { all: initial; }
  .wrap {
    position: fixed;
    ${posCss}
    z-index: 2147483640;
    display: flex;
    flex-direction: column;
    gap: 10px;
    font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    direction: ${dir};
  }
  .pill {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 8px 14px;
    border-radius: 999px;
    border: 1px solid ${colors.border};
    background: ${colors.bg};
    color: ${colors.text};
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    box-shadow: 0 10px 28px rgba(0,0,0,0.22);
    backdrop-filter: blur(10px);
    transition: transform .15s ease, opacity .2s ease;
  }
  .pill:hover { transform: translateY(-1px); }
  .pill.hidden { display: none; }
  .dot { width: 9px; height: 9px; border-radius: 50%; flex-shrink: 0; }
  .dot.online { background: #22c55e; }
  .dot.offline { background: #f59e0b; box-shadow: 0 0 0 4px rgba(245,158,11,0.22); }
  .dot.syncing { background: #3b82f6; animation: pulse 1s infinite; }
  .dot.failed { background: #ef4444; }
  @keyframes pulse { 0%, 100% { opacity: 1; } 50% { opacity: .35; } }
  .panel {
    width: 320px;
    max-width: calc(100vw - 32px);
    background: ${colors.panelBg};
    color: ${colors.text};
    border: 1px solid ${colors.border};
    border-radius: 14px;
    box-shadow: 0 20px 50px rgba(0,0,0,0.32);
    overflow: hidden;
    display: none;
  }
  .panel.open { display: block; }
  .panel-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 12px 14px;
    border-bottom: 1px solid ${colors.headBorder};
    font-size: 13px;
    font-weight: 700;
  }
  .panel-body { max-height: 260px; overflow-y: auto; padding: 8px; }
  .empty { text-align: center; padding: 20px 10px; font-size: 12px; color: ${colors.muted}; }
  .item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 8px 10px;
    border-radius: 8px;
    background: ${colors.itemBg};
    margin-bottom: 6px;
    font-size: 12px;
  }
  .item-info { min-width: 0; flex: 1; }
  .item-label { font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .item-meta { font-size: 11px; color: ${colors.muted}; margin-top: 2px; }
  .item-meta.err { color: ${colors.err}; }
  .btn {
    border: 0;
    border-radius: 6px;
    padding: 5px 9px;
    font-size: 11px;
    font-weight: 600;
    cursor: pointer;
    background: ${colors.btnBg};
    color: ${colors.btnText};
  }
  .btn:hover { background: ${colors.btnHover}; }
  .btn.primary { background: #3b82f6; color: #ffffff; }
  .btn.primary:hover { background: #2563eb; }
  .btn.danger { background: ${colors.dangerBg}; color: ${colors.dangerText}; }
  .btn.danger:hover { background: ${colors.dangerHover}; }
  .actions { display: flex; gap: 4px; flex-shrink: 0; }
  .toast {
    background: ${colors.panelBg};
    color: ${colors.text};
    border: 1px solid ${colors.border};
    border-radius: 10px;
    padding: 10px 14px;
    font-size: 12px;
    font-weight: 500;
    box-shadow: 0 12px 30px rgba(0,0,0,0.28);
    max-width: 300px;
    opacity: 0;
    transform: translateY(6px);
    transition: opacity .2s ease, transform .2s ease;
    pointer-events: none;
  }
  .toast.show { opacity: 1; transform: translateY(0); }
  .toast.success { border-color: #22c55e; }
</style>
<div class="wrap">
  <div class="toast" id="toast"></div>
  <div class="panel" id="panel">
    <div class="panel-head">
      <span>Mooring Sync</span>
      <div class="actions">
        <button class="btn primary" id="syncAllBtn">Sync</button>
        <button class="btn" id="closeBtn">Close</button>
      </div>
    </div>
    <div class="panel-body" id="list"></div>
  </div>
  <button class="pill hidden" id="pill" type="button">
    <span class="dot online" id="dot"></span>
    <span id="pillText">Online</span>
  </button>
</div>
`;

        document.body.appendChild(host);

        const pill = shadow.getElementById('pill');
        const dot = shadow.getElementById('dot');
        const pillText = shadow.getElementById('pillText');
        const panel = shadow.getElementById('panel');
        const list = shadow.getElementById('list');
        const toast = shadow.getElementById('toast');
        const syncAllBtn = shadow.getElementById('syncAllBtn');
        const closeBtn = shadow.getElementById('closeBtn');

        pill.addEventListener('click', () => panel.classList.toggle('open'));
        closeBtn.addEventListener('click', () => panel.classList.remove('open'));
        syncAllBtn.addEventListener('click', () => {
            syncQueue();
            if (config.hasModels) {
                syncData();
            }
        });

        ui = { pill, dot, pillText, panel, list, toast, toastTimer: null };
        refreshUI();
    }

    function showToast(message, variant) {
        if (!ui || !ui.toast) return;
        ui.toast.textContent = message;
        ui.toast.className = `toast show ${variant || ''}`;
        clearTimeout(ui.toastTimer);
        ui.toastTimer = setTimeout(() => {
            ui.toast.className = 'toast';
        }, 3600);
    }

    async function refreshUI() {
        if (!ui) return;
        const items = await dbGetAll();
        const pendingCount = items.filter((i) => i.status === 'pending' || i.status === 'syncing').length;
        const failedCount = items.filter((i) => i.status === 'failed').length;

        const shouldShow =
            !onlineState || isSyncing || pendingCount > 0 || failedCount > 0 || config.widget.showWhenOnline;

        ui.pill.classList.toggle('hidden', !shouldShow);

        if (isSyncing) {
            ui.dot.className = 'dot syncing';
            ui.pillText.textContent = `Syncing (${pendingCount})...`;
        } else if (!onlineState) {
            ui.dot.className = 'dot offline';
            ui.pillText.textContent = pendingCount > 0 ? `Offline (${pendingCount} queued)` : 'Offline';
        } else if (failedCount > 0) {
            ui.dot.className = 'dot failed';
            ui.pillText.textContent = `${failedCount} failed`;
        } else if (pendingCount > 0) {
            ui.dot.className = 'dot syncing';
            ui.pillText.textContent = `${pendingCount} pending`;
        } else {
            ui.dot.className = 'dot online';
            ui.pillText.textContent = 'Online';
        }

        ui.list.innerHTML = '';
        if (items.length === 0) {
            ui.list.innerHTML = '<div class="empty">All changes are synced.</div>';
            return;
        }

        items.forEach((item) => {
            const row = document.createElement('div');
            row.className = 'item';

            const info = document.createElement('div');
            info.className = 'item-info';

            const lbl = document.createElement('div');
            lbl.className = 'item-label';
            lbl.textContent = item.label;

            const meta = document.createElement('div');
            meta.className = 'item-meta' + (item.status === 'failed' ? ' err' : '');
            meta.textContent =
                item.status === 'failed'
                    ? `Failed: ${item.lastError || 'Unknown error'}`
                    : item.status === 'syncing'
                        ? 'Syncing...'
                        : 'Queued offline';

            info.appendChild(lbl);
            info.appendChild(meta);

            const actions = document.createElement('div');
            actions.className = 'actions';

            if (item.status === 'failed') {
                const retryBtn = document.createElement('button');
                retryBtn.className = 'btn primary';
                retryBtn.textContent = 'Retry';
                retryBtn.onclick = async () => {
                    item.status = 'pending';
                    item.retries = 0;
                    await dbPut(item);
                    syncQueue(item.id);
                };
                actions.appendChild(retryBtn);
            }

            const dropBtn = document.createElement('button');
            dropBtn.className = 'btn danger';
            dropBtn.textContent = 'Drop';
            dropBtn.onclick = async () => {
                await dbDelete(item.id);
                refreshUI();
            };
            actions.appendChild(dropBtn);

            row.appendChild(info);
            row.appendChild(actions);
            ui.list.appendChild(row);
        });
    }

    function registerServiceWorker() {
        if (!('serviceWorker' in navigator)) return;
        navigator.serviceWorker.register(config.swUrl, { scope: '/' }).catch(() => { });
    }

    function startNetworkWatchers() {
        window.addEventListener('online', () => {
            onlineState = true;
            refreshUI();
            syncQueue();
            if (config.hasModels) {
                syncData();
            }
        });

        window.addEventListener('offline', () => {
            onlineState = false;
            refreshUI();
        });

        const interval = Math.max(5000, Number(config.sync.pingIntervalMs || 15000));
        setInterval(async () => {
            if (!navigator.onLine) {
                return;
            }
            const items = await dbGetAll();
            const muts = await mutationsGetAll();
            const hasHttpPending = items.some((i) => i.status === 'pending');
            const hasDataPending = muts.some((m) => m.status === 'pending');
            if (!onlineState || hasHttpPending) {
                syncQueue();
            }
            if (hasDataPending) {
                syncData();
            }
        }, interval);
    }

    function boot() {
        registerServiceWorker();
        installFetchInterceptor();
        installXhrInterceptor();
        installFormInterceptor();
        mountWidget();
        startNetworkWatchers();
        if (navigator.onLine) {
            syncQueue();
        }
    }

    window.Mooring = {
        version: config.cacheVersion,
        isOnline: () => onlineState,
        sync: async () => {
            await syncQueue();
            return syncData();
        },
        syncData: (tables) => syncData(tables),
        table: (name) => createTableQuery(name),
        getQueue: () => dbGetAll(),
        clearQueue: async () => {
            await dbClear();
            refreshUI();
        },
        clearCache: () => clearAllCaches(),
        on,
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot, { once: true });
    } else {
        boot();
    }
})();
