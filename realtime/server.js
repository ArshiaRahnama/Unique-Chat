'use strict';
const http = require('http');
const crypto = require('crypto');
const { WebSocketServer } = require('ws');

const SECRET = process.env.RT_SECRET || '';
const PORT = parseInt(process.env.PORT || '8787', 10);
const HOST = process.env.HOST || '127.0.0.1';
const ALLOWED_ORIGIN = process.env.ALLOWED_ORIGIN || '';
const MAX_CONN_PER_USER = 6;
const MAX_EMIT_USERS = 5000;

if (SECRET.length < 16) {
  console.error('RT_SECRET تنظیم نشده یا کوتاه است (حداقل ۱۶ کاراکتر).');
  process.exit(1);
}

const clients = new Map();
let totalConns = 0, emitted = 0;

const b64urlDecode = (s) => Buffer.from(s.replace(/-/g, '+').replace(/_/g, '/'), 'base64');
function safeEq(a, b) {
  const x = Buffer.from(String(a)), y = Buffer.from(String(b));
  return x.length === y.length && crypto.timingSafeEqual(x, y);
}
function verifyToken(token) {
  if (typeof token !== 'string' || token.length > 400) return null;
  const parts = token.split('.');
  if (parts.length !== 2) return null;
  const expect = crypto.createHmac('sha256', SECRET).update(parts[0]).digest('base64')
    .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  if (!safeEq(parts[1], expect)) return null;
  try {
    const p = JSON.parse(b64urlDecode(parts[0]).toString('utf8'));
    if (!Number.isInteger(p.u) || p.u <= 0 || !Number.isInteger(p.e) || p.e < Math.floor(Date.now() / 1000)) return null;
    return p.u;
  } catch (_) { return null; }
}

const server = http.createServer((req, res) => {
  const send = (code, obj) => { res.writeHead(code, { 'content-type': 'application/json' }); res.end(JSON.stringify(obj)); };
  const authed = safeEq(req.headers['x-rt-secret'] || '', SECRET);

  if (req.method === 'POST' && req.url === '/emit') {
    if (!authed) return send(404, { ok: false });
    let body = '';
    req.on('data', (c) => { body += c; if (body.length > 200000) req.destroy(); });
    req.on('end', () => {
      try {
        const d = JSON.parse(body);
        const users = Array.isArray(d.users) ? d.users.slice(0, MAX_EMIT_USERS) : [];
        const msg = JSON.stringify({ t: typeof d.t === 'string' ? d.t.slice(0, 20) : 'poke' });
        let n = 0;
        for (const u of users) {
          const set = clients.get(Number(u));
          if (!set) continue;
          for (const ws of set) { if (ws.readyState === 1) { ws.send(msg); n++; } }
        }
        emitted += n;
        send(200, { ok: true, delivered: n });
      } catch (_) { send(400, { ok: false }); }
    });
    return;
  }
  if (req.method === 'GET' && req.url === '/health') {
    if (!authed) return send(404, { ok: false });
    return send(200, { ok: true, users: clients.size, connections: totalConns, emitted });
  }
  send(404, { ok: false });
});

const wss = new WebSocketServer({ noServer: true, maxPayload: 1024 });

server.on('upgrade', (req, socket, head) => {
  let url;
  try { url = new URL(req.url, 'http://x'); } catch (_) { return socket.destroy(); }
  if (url.pathname !== '/ws') return socket.destroy();
  if (ALLOWED_ORIGIN && req.headers.origin && req.headers.origin !== ALLOWED_ORIGIN) return socket.destroy();
  const userId = verifyToken(url.searchParams.get('token'));
  if (!userId) { socket.write('HTTP/1.1 401 Unauthorized\r\n\r\n'); return socket.destroy(); }
  wss.handleUpgrade(req, socket, head, (ws) => {
    ws.userId = userId; ws.alive = true;
    let set = clients.get(userId);
    if (!set) { set = new Set(); clients.set(userId, set); }
    if (set.size >= MAX_CONN_PER_USER) { const oldest = set.values().next().value; oldest.close(4000, 'too many'); set.delete(oldest); totalConns--; }
    set.add(ws); totalConns++;
    ws.on('pong', () => { ws.alive = true; });
    ws.on('message', (m) => { if (String(m) === 'ping') ws.send('{"t":"pong"}'); });
    ws.on('close', () => { const s = clients.get(userId); if (s && s.delete(ws)) { totalConns--; if (!s.size) clients.delete(userId); } });
    ws.on('error', () => {});
    ws.send('{"t":"hello"}');
  });
});

setInterval(() => {
  for (const set of clients.values()) for (const ws of set) {
    if (!ws.alive) { ws.terminate(); continue; }
    ws.alive = false; try { ws.ping(); } catch (_) {}
  }
}, 30000);

server.listen(PORT, HOST, () => console.log(`realtime gateway on ${HOST}:${PORT}`));
