/**
 * SSE Server — Dashboard Barokah CNC
 * Port 3005 (localhost only)
 *
 * Dua endpoint:
 *   GET  /stream?token=JWT  → SSE stream untuk browser
 *   POST /notify            → PHP kirim event setelah mutasi data (internal only)
 */
const http = require('http');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const PORT = 3005;
const JWT_SECRET = (() => {
    if (process.env.JWT_SECRET) return process.env.JWT_SECRET;
    try {
        const localConfig = fs.readFileSync(path.join(__dirname, 'config.local.php'), 'utf8');
        const match = localConfig.match(/['"]JWT_SECRET['"]\s*=>\s*['"]([^'"]+)['"]/);
        if (match) return match[1];
    } catch (_) {}
    return 'change-me';
})();
const KEEPALIVE_MS = 25_000; // kirim comment tiap 25 detik agar koneksi tidak timeout

// ── JWT verification (HMAC-SHA256, sama dengan PHP) ─────────────────────────
function verifyJwt(token) {
    try {
        const parts = token.split('.');
        if (parts.length !== 3) return null;
        const sig = Buffer.from(parts[2].replace(/-/g, '+').replace(/_/g, '/'), 'base64');
        const expected = crypto.createHmac('sha256', JWT_SECRET).update(parts[0] + '.' + parts[1]).digest();
        if (!crypto.timingSafeEqual(sig, expected)) return null;
        const payload = JSON.parse(Buffer.from(parts[1].replace(/-/g, '+').replace(/_/g, '/'), 'base64').toString());
        if (payload.exp && payload.exp < Math.floor(Date.now() / 1000)) return null;
        return payload;
    } catch { return null; }
}

// ── Connected clients ───────────────────────────────────────────────────────
let _eventId = 0;
const clients = new Set();

function broadcast(event, data) {
    _eventId++;
    const frame = `id: ${_eventId}\nevent: ${event}\ndata: ${JSON.stringify(data)}\n\n`;
    for (const c of clients) {
        try { c.res.write(frame); } catch { clients.delete(c); }
    }
}

// ── HTTP Server ─────────────────────────────────────────────────────────────
const server = http.createServer((req, res) => {
    const url = new URL(req.url, `http://127.0.0.1:${PORT}`);

    // ── GET /stream → SSE endpoint ──────────────────────────────────────────
    if (req.method === 'GET' && url.pathname === '/stream') {
        const token = url.searchParams.get('token');
        const payload = token ? verifyJwt(token) : null;
        if (!payload) {
            res.writeHead(401, { 'Content-Type': 'text/plain' });
            res.end('Unauthorized');
            return;
        }

        res.writeHead(200, {
            'Content-Type': 'text/event-stream',
            'Cache-Control': 'no-cache',
            'Connection': 'keep-alive',
            'Access-Control-Allow-Origin': '*',
            'X-Accel-Buffering': 'no', // nginx: disable buffering
        });
        res.write(':ok\n\n');

        const client = { res, user: payload.name || payload.username || 'unknown' };
        clients.add(client);

        // Keepalive comment
        const ka = setInterval(() => {
            try { res.write(':keepalive\n\n'); } catch { /* cleanup below */ }
        }, KEEPALIVE_MS);

        req.on('close', () => {
            clearInterval(ka);
            clients.delete(client);
        });
        return;
    }

    // ── POST /notify → PHP trigger (internal only) ──────────────────────────
    if (req.method === 'POST' && url.pathname === '/notify') {
        let body = '';
        req.on('data', chunk => { body += chunk; });
        req.on('end', () => {
            try {
                const { event, data } = JSON.parse(body);
                if (event) broadcast(event, data || {});
                res.writeHead(200, { 'Content-Type': 'application/json' });
                res.end('{"ok":true}');
            } catch {
                res.writeHead(400, { 'Content-Type': 'application/json' });
                res.end('{"error":"invalid json"}');
            }
        });
        return;
    }

    // ── GET /status → monitoring ────────────────────────────────────────────
    if (req.method === 'GET' && url.pathname === '/status') {
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ ok: true, clients: clients.size, eventId: _eventId }));
        return;
    }

    // ── OPTIONS (CORS preflight) ────────────────────────────────────────────
    if (req.method === 'OPTIONS') {
        res.writeHead(204, {
            'Access-Control-Allow-Origin': '*',
            'Access-Control-Allow-Headers': 'Content-Type',
        });
        res.end();
        return;
    }

    res.writeHead(404);
    res.end('Not found');
});

server.listen(PORT, '127.0.0.1', () => {
    console.log(`SSE server listening on 127.0.0.1:${PORT} (${clients.size} clients)`);
});
