const MAX_BODY = 20 * 1024 * 1024;
const MAX_RECIPIENTS = 100;
// Also rejects CR/LF, so addresses can't inject SMTP commands.
const ADDRESS = /^[^\s<>@]+@[^\s<>@]+$/;
const SIGNATURE = /^(\d{1,12})\.([0-9a-f]{64})$/;

const encoder = new TextEncoder();

class SmtpError extends Error {}
class SmtpTimeout extends Error {}

export async function handle(request, env, connect, now = Date.now) {
  if (request.method !== 'POST') return respond(405, 'Method not allowed');
  if (Number(request.headers.get('content-length')) > MAX_BODY) return respond(413, 'Body too large');
  if (!env.RELAY_SECRET) return respond(500, 'RELAY_SECRET is not set');

  const bytes = await readBody(request);
  if (!bytes) return respond(413, 'Body too large');
  const body = new TextDecoder().decode(bytes);

  // Nothing unsigned is parsed.
  // A signed request can be replayed until it expires; see Limitations in the README.
  if (!(await verify(request.headers.get('x-signature'), body, env.RELAY_SECRET, now()))) {
    return respond(401, 'Bad signature');
  }

  const mail = parse(body);
  if (!mail) return respond(400, 'Bad request');

  try {
    return respond(200, await deliver(mail, env, connect));
  } catch (e) {
    return respond(e instanceof SmtpTimeout ? 504 : 502, e.message);
  }
}

function respond(status, text) {
  return new Response(text, { status, headers: { 'content-type': 'text/plain' } });
}

async function readBody(request) {
  if (!request.body) return new Uint8Array();
  const reader = request.body.getReader();
  const chunks = [];
  let size = 0;
  for (;;) {
    const { value, done } = await reader.read();
    if (done) break;
    size += value.byteLength;
    if (size > MAX_BODY) {
      await reader.cancel();
      return null;
    }
    chunks.push(value);
  }
  const bytes = new Uint8Array(size);
  let offset = 0;
  for (const chunk of chunks) {
    bytes.set(chunk, offset);
    offset += chunk.byteLength;
  }
  return bytes;
}

async function verify(header, body, secret, nowMs) {
  const match = SIGNATURE.exec(header ?? '');
  if (!match) return false;
  const expires = Number(match[1]);
  const nowSec = Math.floor(nowMs / 1000);
  if (expires < nowSec || expires > nowSec + 600) return false;

  const key = await crypto.subtle.importKey('raw', encoder.encode(secret), { name: 'HMAC', hash: 'SHA-256' }, false, ['verify']);
  const signature = Uint8Array.from(match[2].match(/../g), (hex) => parseInt(hex, 16));
  // subtle.verify compares in constant time.
  return crypto.subtle.verify('HMAC', key, signature, encoder.encode(`${match[1]}.${body}`));
}

function parse(body) {
  try {
    const { from, to, raw } = JSON.parse(body);
    const valid = typeof from === 'string' && ADDRESS.test(from)
      && Array.isArray(to) && to.length > 0 && to.length <= MAX_RECIPIENTS
      && to.every((address) => typeof address === 'string' && ADDRESS.test(address))
      && typeof raw === 'string';
    if (!valid) return null;
    const message = atob(raw);
    return message ? { from, to, message } : null;
  } catch {
    return null;
  }
}

// Turns the decoded message into the DATA payload: CRLF line endings, dot-stuffed, terminated.
function dataPayload(message) {
  let text = message.replace(/\r\n|\r|\n/g, '\r\n').replace(/^\./gm, '..');
  if (!text.endsWith('\r\n')) text += '\r\n';
  text += '.\r\n';
  // atob gives a binary string (one char per byte); send those bytes unchanged.
  const bytes = new Uint8Array(text.length);
  for (let i = 0; i < text.length; i++) bytes[i] = text.charCodeAt(i);
  return bytes;
}

function base64(text) {
  return btoa(String.fromCharCode(...encoder.encode(text)));
}

async function deliver({ from, to, message }, env, connect) {
  const tls = env.SMTP_TLS;
  if (tls !== 'on' && tls !== 'starttls') throw new SmtpError('SMTP_TLS must be "on" or "starttls"');

  const timeout = (Number(env.SMTP_TIMEOUT) || 15) * 1000;
  let step = 'connect';
  let socket = connect({ hostname: env.SMTP_HOST, port: Number(env.SMTP_PORT) }, { secureTransport: tls });
  let reader = socket.readable.getReader();
  let writer = socket.writable.getWriter();
  let buffer = '';
  const decoder = new TextDecoder();

  const read = () => {
    let timer;
    const expired = new Promise((_, reject) => {
      timer = setTimeout(() => reject(new SmtpTimeout(`SMTP ${step}: no reply within ${timeout / 1000}s`)), timeout);
    });
    return Promise.race([reader.read(), expired]).finally(() => clearTimeout(timer));
  };

  // A reply ends at "NNN " (or a bare "NNN"); "NNN-" lines continue it. Chunks may split lines anywhere.
  const reply = async () => {
    const lines = [];
    for (;;) {
      let end;
      while ((end = buffer.indexOf('\r\n')) === -1) {
        const { value, done } = await read();
        if (done) throw new SmtpError(`SMTP ${step}: connection closed`);
        buffer += decoder.decode(value, { stream: true });
      }
      const line = buffer.slice(0, end);
      buffer = buffer.slice(end + 2);
      lines.push(line);
      if (/^\d{3}( |$)/.test(line)) return { code: Number(line.slice(0, 3)), lines };
      if (!/^\d{3}-/.test(line)) throw new SmtpError(`SMTP ${step}: malformed reply ${line}`);
    }
  };

  const expect = async (name, ...codes) => {
    step = name;
    const result = await reply();
    if (!codes.includes(result.code)) throw new SmtpError(`SMTP ${name}: ${result.lines.at(-1)}`);
    return result;
  };
  const send = (line) => writer.write(encoder.encode(`${line}\r\n`));
  const command = async (name, line, ...codes) => {
    step = name;
    await send(line);
    return expect(name, ...codes);
  };
  const ehlo = async () => {
    const { lines } = await command('ehlo', `EHLO ${env.EHLO_HOST}`, 250);
    return lines.slice(1).map((line) => line.slice(4).toUpperCase());
  };

  try {
    await expect('greeting', 220);
    let capabilities = await ehlo();

    if (tls === 'starttls') {
      if (!capabilities.includes('STARTTLS')) {
        throw new SmtpError('SMTP starttls: server does not offer STARTTLS, refusing to send the login unencrypted');
      }
      await command('starttls', 'STARTTLS', 220);
      // startTls() takes over the streams, so they have to be unlocked first.
      reader.releaseLock();
      writer.releaseLock();
      socket = socket.startTls();
      reader = socket.readable.getReader();
      writer = socket.writable.getWriter();
      buffer = '';
      capabilities = await ehlo();
    }

    const auth = capabilities.find((line) => /^AUTH[ =]/.test(line))?.split(/[ =]+/) ?? [];
    if (auth.includes('PLAIN')) {
      await command('auth', `AUTH PLAIN ${base64(`\0${env.SMTP_USERNAME}\0${env.SMTP_PASSWORD}`)}`, 235);
    } else {
      await command('auth', 'AUTH LOGIN', 334);
      await command('auth', base64(env.SMTP_USERNAME), 334);
      await command('auth', base64(env.SMTP_PASSWORD), 235);
    }

    await command('mail from', `MAIL FROM:<${from}>`, 250);
    for (const address of to) await command('rcpt to', `RCPT TO:<${address}>`, 250, 251);
    await command('data', 'DATA', 354);
    step = 'message';
    await writer.write(dataPayload(message));
    const { lines } = await expect('message', 250);

    await send('QUIT').catch(() => {});
    return lines.at(-1);
  } catch (e) {
    if (e instanceof SmtpError || e instanceof SmtpTimeout) throw e;
    throw new SmtpError(`SMTP ${step}: ${e.message}`);
  } finally {
    // Not awaited: close() can wait on the server, and the reply shouldn't.
    socket.close().catch(() => {});
  }
}
