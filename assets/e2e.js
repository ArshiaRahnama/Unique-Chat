/*!
 * e2e.js — هستهٔ رمزنگاری سرتاسری (فقط توابع خالص WebCrypto؛ بدون وابستگی به DOM)
 * الگوریتم: ECDH (P-256) ← HKDF-SHA256 ← AES-256-GCM
 *  - هر دستگاه یک جفت‌کلید می‌سازد؛ کلید خصوصی هرگز از دستگاه خارج نمی‌شود (non-extractable).
 *  - کلید مشترک هر گفتگو با info = «e2e1|conv:<id>» مشتق می‌شود.
 *  - قالب پیام رمزشده: "e2e1:" + base64( iv(12) | ciphertext+tag )، با AAD = شناسهٔ گفتگو.
 * محدودیت شناخته‌شده: چون کد این صفحه را خود سرور می‌دهد، سرور بدخواه می‌تواند کد را عوض کند.
 * فقط مقایسهٔ «شمارهٔ امنیتی» (safetyNumber) توسط دو کاربر در دنیای واقعی، جلوی جعل کلید را می‌گیرد.
 */
(function (root) {
  'use strict';
  const subtle = (root.crypto && root.crypto.subtle) || null;
  const enc = new TextEncoder(), dec = new TextDecoder();
  const PREFIX = 'e2e1:';

  const b64 = (buf) => { let s = ''; const u = new Uint8Array(buf); for (let i = 0; i < u.length; i++) s += String.fromCharCode(u[i]); return btoa(s); };
  const unb64 = (str) => { const s = atob(str); const u = new Uint8Array(s.length); for (let i = 0; i < s.length; i++) u[i] = s.charCodeAt(i); return u; };

  async function generateKeyPair() {
    return subtle.generateKey({ name: 'ECDH', namedCurve: 'P-256' }, false, ['deriveBits']);
  }
  async function exportPublic(pubKey) {
    const j = await subtle.exportKey('jwk', pubKey);
    return { kty: j.kty, crv: j.crv, x: j.x, y: j.y };
  }
  async function importPublic(jwk) {
    if (!jwk || jwk.kty !== 'EC' || jwk.crv !== 'P-256' || !jwk.x || !jwk.y) throw new Error('bad_public_key');
    return subtle.importKey('jwk', { kty: 'EC', crv: 'P-256', x: jwk.x, y: jwk.y, ext: true }, { name: 'ECDH', namedCurve: 'P-256' }, true, []);
  }
  async function deriveConvKey(myPrivateKey, peerJwk, convId) {
    const peerPub = await importPublic(peerJwk);
    const bits = await subtle.deriveBits({ name: 'ECDH', public: peerPub }, myPrivateKey, 256);
    const hk = await subtle.importKey('raw', bits, 'HKDF', false, ['deriveKey']);
    return subtle.deriveKey(
      { name: 'HKDF', hash: 'SHA-256', salt: new Uint8Array(32), info: enc.encode('e2e1|conv:' + convId) },
      hk, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
  }
  async function encryptText(key, convId, text) {
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const ct = await subtle.encrypt({ name: 'AES-GCM', iv, additionalData: enc.encode('conv:' + convId) }, key, enc.encode(text));
    const out = new Uint8Array(12 + ct.byteLength); out.set(iv, 0); out.set(new Uint8Array(ct), 12);
    return PREFIX + b64(out);
  }
  async function decryptText(key, convId, payload) {
    if (!isEncrypted(payload)) throw new Error('not_encrypted');
    const u = unb64(payload.slice(PREFIX.length));
    if (u.length < 12 + 16) throw new Error('too_short');
    const pt = await subtle.decrypt({ name: 'AES-GCM', iv: u.slice(0, 12), additionalData: enc.encode('conv:' + convId) }, key, u.slice(12));
    return dec.decode(pt);
  }
  function isEncrypted(s) { return typeof s === 'string' && s.startsWith(PREFIX); }

  async function fingerprint(jwk) {
    const h = await subtle.digest('SHA-256', enc.encode(jwk.x + '.' + jwk.y));
    return Array.from(new Uint8Array(h)).slice(0, 8).map(b => b.toString(16).padStart(2, '0')).join('');
  }
  // شمارهٔ امنیتی گفتگو: ۳۰ رقم در ۶ گروه، مستقل از ترتیب دو کلید؛ دو طرف باید دقیقاً یکسان ببینند
  async function safetyNumber(jwkA, jwkB) {
    const parts = [jwkA.x + '.' + jwkA.y, jwkB.x + '.' + jwkB.y].sort();
    const h = new Uint8Array(await subtle.digest('SHA-256', enc.encode(parts.join('|'))));
    let digits = '';
    for (let i = 0; i < 6; i++) digits += String(((h[i * 4] << 24 | h[i * 4 + 1] << 16 | h[i * 4 + 2] << 8 | h[i * 4 + 3]) >>> 0) % 100000).padStart(5, '0');
    return digits.match(/.{5}/g).join(' ');
  }

  const PREFIX2 = 'e2e2:';
  const b64u = (str) => b64(enc.encode(str));
  const unb64u = (str) => dec.decode(unb64(str));
  async function wrapKeyFor(myPrivate, otherJwk, convId, fromFp, toFp) {
    const pub = await importPublic(otherJwk);
    const bits = await subtle.deriveBits({ name: 'ECDH', public: pub }, myPrivate, 256);
    const hk = await subtle.importKey('raw', bits, 'HKDF', false, ['deriveKey']);
    const info = 'e2e2|conv:' + convId + '|from:' + fromFp + '|to:' + toFp;
    const key = await subtle.deriveKey({ name: 'HKDF', hash: 'SHA-256', salt: new Uint8Array(32), info: enc.encode(info) },
      hk, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
    return { key, info };
  }
  async function encryptMulti(myPrivate, myFp, convId, text, recipients) {
    if (!recipients || !recipients.length) throw new Error('no_recipients');
    const K = crypto.getRandomValues(new Uint8Array(32));
    const ck = await subtle.importKey('raw', K, 'AES-GCM', false, ['encrypt']);
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const aad = enc.encode('conv:' + convId + '|from:' + myFp);
    const ct = await subtle.encrypt({ name: 'AES-GCM', iv, additionalData: aad }, ck, enc.encode(text));
    const w = {};
    for (const r of recipients) {
      if ((await fingerprint(r.jwk)) !== r.fp) throw new Error('fingerprint_mismatch');
      const { key, info } = await wrapKeyFor(myPrivate, r.jwk, convId, myFp, r.fp);
      const wiv = crypto.getRandomValues(new Uint8Array(12));
      const wk = await subtle.encrypt({ name: 'AES-GCM', iv: wiv, additionalData: enc.encode(info) }, key, K);
      const o = new Uint8Array(12 + wk.byteLength); o.set(wiv, 0); o.set(new Uint8Array(wk), 12);
      w[r.fp] = b64(o);
    }
    return PREFIX2 + b64u(JSON.stringify({ v: 2, s: myFp, i: b64(iv), c: b64(ct), w }));
  }
  async function decryptMulti(myPrivate, myFp, convId, payload, knownDevices) {
    if (typeof payload !== 'string' || !payload.startsWith(PREFIX2)) throw new Error('not_v2');
    const p = JSON.parse(unb64u(payload.slice(PREFIX2.length)));
    if (p.v !== 2 || !p.w || !p.s) throw new Error('bad_payload');
    const mine = p.w[myFp];
    if (!mine) throw new Error('no_wrap');
    const senderJwk = knownDevices[p.s];
    if (!senderJwk) throw new Error('unknown_sender');
    if ((await fingerprint(senderJwk)) !== p.s) throw new Error('fingerprint_mismatch');
    const { key, info } = await wrapKeyFor(myPrivate, senderJwk, convId, p.s, myFp);
    const o = unb64(mine);
    if (o.length < 12 + 32 + 16) throw new Error('too_short');
    const K = await subtle.decrypt({ name: 'AES-GCM', iv: o.slice(0, 12), additionalData: enc.encode(info) }, key, o.slice(12));
    const ck = await subtle.importKey('raw', K, 'AES-GCM', false, ['decrypt']);
    const pt = await subtle.decrypt({ name: 'AES-GCM', iv: unb64(p.i), additionalData: enc.encode('conv:' + convId + '|from:' + p.s) }, ck, unb64(p.c));
    return dec.decode(pt);
  }
  // شمارهٔ امنیتی روی مجموعهٔ همهٔ دستگاه‌های دو طرف (اضافه شدن هر دستگاه، عدد را عوض می‌کند)
  async function safetyNumberSet(jwksA, jwksB) {
    const all = jwksA.concat(jwksB).map(j => j.x + '.' + j.y); all.sort();
    const h = new Uint8Array(await subtle.digest('SHA-256', enc.encode(Array.from(new Set(all)).join('|'))));
    let digits = '';
    for (let i = 0; i < 6; i++) digits += String(((h[i * 4] << 24 | h[i * 4 + 1] << 16 | h[i * 4 + 2] << 8 | h[i * 4 + 3]) >>> 0) % 100000).padStart(5, '0');
    return digits.match(/.{5}/g).join(' ');
  }
  function isEncryptedAny(s) { return typeof s === 'string' && (s.startsWith(PREFIX) || s.startsWith(PREFIX2)); }

  root.E2E = { PREFIX2, encryptMulti, decryptMulti, safetyNumberSet, isEncryptedAny, PREFIX, generateKeyPair, exportPublic, importPublic, deriveConvKey, encryptText, decryptText, isEncrypted, fingerprint, safetyNumber };
})(typeof window !== 'undefined' ? window : globalThis);
