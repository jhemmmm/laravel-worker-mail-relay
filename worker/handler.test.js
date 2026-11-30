import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import { handle } from './handler.js';

const SECRET = 'test-secret-that-is-at-least-32-chars';

const sign = (body, expires = Math.floor(Date.now() / 1000) + 300) =>
  `${expires}.${createHmac('sha256', SECRET).update(`${expires}.${body}`).digest('hex')}`;

const payload = ({ raw = 'Subject: Hi\r\n\r\nHello\r\n', to = ['a@example.com'] } = {}) =>
  JSON.stringify({ from: 'app@example.com', to, raw: Buffer.from(raw, 'latin1').toString('base64') });

const request = (body = payload(), { method = 'POST', headers = {} } = {}) =>
  new Request('https://my-app-mail-relay.example.workers.dev/', {
    method,
    body: method === 'POST' ? body : undefined,
    headers: { 'x-signature': sign(body), ...headers },
  });

const env = (overrides = {}) => ({
  RELAY_SECRET: SECRET,
  SMTP_HOST: 'smtp.example.com',
  SMTP_PORT: '465',
  SMTP_TLS: 'on',
  SMTP_USERNAME: 'user@example.com',
  SMTP_PASSWORD: 'pässword',
  EHLO_HOST: 'app.example.com',
  SMTP_TIMEOUT: '0.05',
  ...overrides,
});

const b64 = (text) => Buffer.from(text, 'utf8').toString('base64');

// A scripted SMTP server behind a fake cloudflare:sockets connect(). `override(line)` may return a
// reply string, null for silence, or undefined for the default reply. `chunk` splits replies into N-byte pieces.
function fakeSmtp({ ehlo = ['250-smtp.example.com', '250-AUTH PLAIN LOGIN', '250 SIZE 1000'], ehloBeforeTls = ehlo, override = () => undefined, chunk, hangingClose = false } = {}) {
  const server = { connects: [], lines: [], data: null, closed: 0 };
  let login = 0;

  const defaultReply = (line, upgraded) => {
    if (login) return login++ === 1 ? '334 UGFzc3dvcmQ6' : ((login = 0), '235 2.7.0 Authenticated');
    if (line.startsWith('EHLO ')) return (upgraded ? ehlo : ehloBeforeTls).join('\r\n');
    if (line === 'STARTTLS') return '220 2.0.0 Ready to start TLS';
    if (line.startsWith('AUTH PLAIN ')) return '235 2.7.0 Authenticated';
    if (line === 'AUTH LOGIN') return (login = 1), '334 VXNlcm5hbWU6';
    if (line.startsWith('MAIL FROM:') || line.startsWith('RCPT TO:')) return '250 2.1.0 Ok';
    if (line === 'DATA') return '354 End data with <CR><LF>.<CR><LF>';
    if (line === 'QUIT') return '221 Bye';
    return '500 unknown';
  };

  const socket = (options, upgraded) => {
    let controller;
    let pending = '';
    let inData = false;
    const readable = new ReadableStream({ start: (c) => (controller = c) });
    const push = (text) => {
      if (text == null) return;
      const bytes = Buffer.from(`${text}\r\n`, 'latin1');
      const size = chunk ?? bytes.length;
      for (let i = 0; i < bytes.length; i += size) controller.enqueue(new Uint8Array(bytes.subarray(i, i + size)));
    };
    const answer = (line) => {
      const custom = override(line);
      return custom === undefined ? defaultReply(line, upgraded) : custom;
    };
    const writable = new WritableStream({
      write(bytes) {
        pending += Buffer.from(bytes).toString('latin1');
        for (;;) {
          if (inData) {
            const end = pending.indexOf('\r\n.\r\n');
            if (end === -1) return;
            server.data = pending.slice(0, end + 5);
            pending = pending.slice(end + 5);
            inData = false;
            const custom = override('<data>');
            push(custom === undefined ? '250 2.0.0 Ok: queued as 12345' : custom);
            continue;
          }
          const end = pending.indexOf('\r\n');
          if (end === -1) return;
          const line = pending.slice(0, end);
          pending = pending.slice(end + 2);
          server.lines.push(line);
          const reply = answer(line);
          if (line === 'DATA' && reply?.startsWith('354')) inData = true;
          push(reply);
        }
      },
    });
    return {
      readable,
      writable,
      push,
      close: () => (server.closed++, hangingClose ? new Promise(() => {}) : Promise.resolve()),
      startTls() {
        assert.equal(options.secureTransport, 'starttls', 'startTls() needs secureTransport: starttls');
        assert.ok(!readable.locked && !writable.locked, 'startTls() needs the streams unlocked');
        server.lines.push('<tls>');
        return socket(options, true);
      },
    };
  };

  server.connect = (address, options) => {
    server.connects.push({ address, options });
    const s = socket(options, options.secureTransport === 'on');
    s.push(override('<greeting>') === undefined ? '220 smtp.example.com ESMTP' : override('<greeting>'));
    return s;
  };
  return server;
}

const noConnect = () => assert.fail('must not connect');

test('implicit TLS happy path with AUTH PLAIN', async () => {
  const smtp = fakeSmtp();
  const res = await handle(request(payload({ to: ['a@example.com', 'b@example.com'] })), env(), smtp.connect);

  assert.equal(res.status, 200, await res.clone().text());
  assert.equal(await res.text(), '250 2.0.0 Ok: queued as 12345');
  assert.deepEqual(smtp.connects, [{ address: { hostname: 'smtp.example.com', port: 465 }, options: { secureTransport: 'on' } }]);
  assert.deepEqual(smtp.lines, [
    'EHLO app.example.com',
    `AUTH PLAIN ${b64('\0user@example.com\0pässword')}`,
    'MAIL FROM:<app@example.com>',
    'RCPT TO:<a@example.com>',
    'RCPT TO:<b@example.com>',
    'DATA',
    'QUIT',
  ]);
  assert.equal(smtp.closed, 1);
});

test('multi-line replies split mid-line across chunks', async () => {
  const smtp = fakeSmtp({ chunk: 3, ehlo: ['250-smtp.example.com', '250-PIPELINING', '250-AUTH=LOGIN PLAIN', '250 8BITMIME'] });
  const res = await handle(request(), env(), smtp.connect);

  assert.equal(res.status, 200, await res.clone().text());
  assert.match(smtp.lines[1], /^AUTH PLAIN /);
});

for (const port of ['587', '2525']) {
  test(`STARTTLS on port ${port}`, async () => {
    const smtp = fakeSmtp({ ehloBeforeTls: ['250-smtp.example.com', '250 STARTTLS'] });
    const res = await handle(request(), env({ SMTP_PORT: port, SMTP_TLS: 'starttls' }), smtp.connect);

    assert.equal(res.status, 200, await res.clone().text());
    assert.deepEqual(smtp.connects[0], { address: { hostname: 'smtp.example.com', port: Number(port) }, options: { secureTransport: 'starttls' } });
    assert.deepEqual(smtp.lines.slice(0, 5), ['EHLO app.example.com', 'STARTTLS', '<tls>', 'EHLO app.example.com', smtp.lines[4]]);
    assert.match(smtp.lines[4], /^AUTH PLAIN /);
  });
}

test('TLS mode comes from SMTP_TLS, not the port', async () => {
  const smtp = fakeSmtp();
  const res = await handle(request(), env({ SMTP_PORT: '587', SMTP_TLS: 'on' }), smtp.connect);

  assert.equal(res.status, 200);
  assert.equal(smtp.connects[0].options.secureTransport, 'on');
  assert.ok(!smtp.lines.includes('STARTTLS'));
});

test('no STARTTLS offered: 502 and the login is never sent', async () => {
  const smtp = fakeSmtp({ ehloBeforeTls: ['250-smtp.example.com', '250 AUTH PLAIN LOGIN'] });
  const res = await handle(request(), env({ SMTP_PORT: '587', SMTP_TLS: 'starttls' }), smtp.connect);

  assert.equal(res.status, 502);
  assert.match(await res.text(), /^SMTP starttls: /);
  assert.deepEqual(smtp.lines, ['EHLO app.example.com']);
  assert.equal(smtp.closed, 1);
});

test('plain-text SMTP_TLS values are refused', async () => {
  const res = await handle(request(), env({ SMTP_TLS: 'off' }), noConnect);
  assert.equal(res.status, 502);
});

test('AUTH LOGIN fallback', async () => {
  const smtp = fakeSmtp({ ehlo: ['250-smtp.example.com', '250 AUTH LOGIN'] });
  const res = await handle(request(), env(), smtp.connect);

  assert.equal(res.status, 200, await res.clone().text());
  assert.deepEqual(smtp.lines.slice(1, 4), ['AUTH LOGIN', b64('user@example.com'), b64('pässword')]);
});

test('DATA payload is CRLF-normalized, dot-stuffed and keeps 8bit bytes', async () => {
  const smtp = fakeSmtp();
  const raw = 'Subject: x\n\n.leading dot\r\nmid\rline\n..two\ncaf\xe9';
  const res = await handle(request(payload({ raw })), env(), smtp.connect);

  assert.equal(res.status, 200, await res.clone().text());
  assert.equal(smtp.data, 'Subject: x\r\n\r\n..leading dot\r\nmid\r\nline\r\n...two\r\ncaf\xe9\r\n.\r\n');
});

test('rejected login gives 502 with the SMTP reply', async () => {
  const smtp = fakeSmtp({ override: (line) => (line.startsWith('AUTH') ? '535 5.7.8 Authentication failed' : undefined) });
  const res = await handle(request(), env(), smtp.connect);

  assert.equal(res.status, 502);
  assert.equal(await res.text(), 'SMTP auth: 535 5.7.8 Authentication failed');
  assert.ok(!smtp.lines.some((line) => line.startsWith('MAIL FROM')));
});

test('silent server gives 504', async () => {
  const smtp = fakeSmtp({ override: (line) => (line.startsWith('EHLO') ? null : undefined) });
  const res = await handle(request(), env(), smtp.connect);

  assert.equal(res.status, 504);
  assert.match(await res.text(), /^SMTP ehlo: no reply/);
  assert.equal(smtp.closed, 1);
});

test('request checks run before any SMTP', async () => {
  assert.equal((await handle(request(undefined, { method: 'GET' }), env(), noConnect)).status, 405);

  const body = payload();
  assert.equal((await handle(request(body, { headers: { 'x-signature': sign(`${body} `) } }), env(), noConnect)).status, 401);
  assert.equal((await handle(request(body, { headers: { 'x-signature': sign(body, Math.floor(Date.now() / 1000) - 1) } }), env(), noConnect)).status, 401);
  assert.equal((await handle(request(body, { headers: { 'x-signature': sign(body, Math.floor(Date.now() / 1000) + 601) } }), env(), noConnect)).status, 401);
  assert.equal((await handle(request(body, { headers: { 'x-signature': '' } }), env(), noConnect)).status, 401);

  assert.equal((await handle(request(body, { headers: { 'content-length': String(21 * 1024 * 1024) } }), env(), noConnect)).status, 413);
  const big = 'x'.repeat(20 * 1024 * 1024 + 1);
  assert.equal((await handle(request(big), env(), noConnect)).status, 413);

  assert.equal((await handle(request(payload({ to: ['a@example.com\r\nRSET'] })), env(), noConnect)).status, 400);
  assert.equal((await handle(request(payload({ to: [] })), env(), noConnect)).status, 400);
  assert.equal((await handle(request(payload({ to: Array(101).fill('a@example.com') })), env(), noConnect)).status, 400);
  assert.equal((await handle(request(payload({ raw: '' })), env(), noConnect)).status, 400);
  assert.equal((await handle(request('{not json'), env(), noConnect)).status, 400);
  assert.equal((await handle(request(JSON.stringify({ from: 'a@example.com', to: ['b@example.com'], raw: '%%%' })), env(), noConnect)).status, 400);
});

test('a close() that never settles does not hold back the reply', async () => {
  const smtp = fakeSmtp({ hangingClose: true });
  const res = await handle(request(), env(), smtp.connect);

  assert.equal(res.status, 200, await res.clone().text());
  assert.equal(smtp.closed, 1);
});
