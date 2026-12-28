import { createHash, createHmac, timingSafeEqual } from 'node:crypto';
import { mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { createServer, request } from 'node:http';
import { join } from 'node:path';

const bind = '127.0.0.1';
const port = Number(process.env.RIDERS_PILOT_GATE_PORT ?? 8121);
const backend = Number(process.env.RIDERS_PILOT_BACKEND_PORT ?? 8120);
const keysFile = process.argv[2];
const id = '[0-7][0-9A-HJKMNP-TV-Z]{25}';
const routes = new Map([
    ['GET', new RegExp('^/api/v1/rides(?:/' + id + '/snapshot)?$', 'i')],
    ['POST', new RegExp('^/api/v1/(?:leader/(?:login|logout)|ride-invites/redeem|rides(?:/' + id + '/(?:start|end|sharing|location-beacon))?)$', 'i')],
    ['PUT', new RegExp('^/api/v1/rides/' + id + '/(?:invite|sweep|itinerary|checkpoint|pin)$', 'i')],
    ['DELETE', new RegExp('^/api/v1/rides/' + id + '/(?:invite|membership|pin|members/' + id + '(?:/pin)?|sharing\\?generation=' + id + ')$', 'i')],
]);

const digest = /^[a-f0-9]{64}$/;
const { secret, hashes } = JSON.parse(readFileSync(keysFile, 'utf8'));
if (!digest.test(secret) || !Array.isArray(hashes) || !hashes.length || !hashes.every(value => digest.test(value))) {
    throw new Error('Invalid pilot enrollment registry.');
}
const claims = keysFile + '.claims';
mkdirSync(claims, { recursive: true, mode: 0o700 });
const devices = new Set();
for (const name of readdirSync(claims)) {
    if (!hashes.includes(name)) continue;
    const tokenHash = readFileSync(join(claims, name), 'utf8');
    if (!digest.test(tokenHash)) throw new Error('Invalid device enrollment record.');
    devices.add(tokenHash);
}

function enroll(incoming, outgoing, tokenHash) {
    if (!withinRateLimit('enrollment', 30)) {
        return deny(outgoing, 429, 'pilot_rate_limited');
    }
    const code = incoming.headers['x-riders-enrollment-code'];
    if (!tokenHash || typeof code !== 'string' || !/^[0-9]{12}$/.test(code)) {
        return deny(outgoing, 403, 'pilot_access_denied');
    }
    const hash = createHmac('sha256', secret).update(code).digest();
    if (!hashes.some(candidate => timingSafeEqual(Buffer.from(candidate, 'hex'), hash))) {
        return deny(outgoing, 403, 'pilot_access_denied');
    }
    if (devices.has(tokenHash)) return deny(outgoing, 409, 'device_already_enrolled');
    try {
        // Exclusive creation makes the first successful claim durable across gateway restarts.
        writeFileSync(join(claims, hash.toString('hex')), tokenHash, { flag: 'wx', mode: 0o600 });
    } catch (error) {
        if (error.code === 'EEXIST') return deny(outgoing, 409, 'pilot_key_used');
        return deny(outgoing, 503, 'pilot_storage_unavailable');
    }
    devices.add(tokenHash);
    confirmAccess(outgoing);
}

function confirmAccess(outgoing) {
    outgoing.writeHead(204, { 'x-riders-pilot-access': 'ok', 'cache-control': 'no-store' });
    outgoing.end();
}

function deny(response, status, code) {
    response.writeHead(status, {
        'content-type': 'application/json',
        'cache-control': 'no-store',
        ...(status === 429 ? { 'retry-after': '60' } : {}),
    });
    response.end(JSON.stringify({ code }));
}

function deviceTokenHash(incoming) {
    const key = incoming.headers['x-riders-pilot-key'];
    if (typeof key !== 'string' || !digest.test(key)) {
        return null;
    }
    return createHash('sha256').update(key, 'ascii').digest('hex');
}

const requests = new Map();
let window = 0;
function withinRateLimit(key, limit) {
    const minute = Math.floor(Date.now() / 60_000);
    if (minute !== window) {
        window = minute;
        requests.clear();
    }
    const count = (requests.get(key) ?? 0) + 1;
    requests.set(key, count);
    return count <= limit;
}

function forward(incoming, outgoing) {
    const limit = 16_384;
    if (Number(incoming.headers['content-length'] ?? 0) > limit) {
        deny(outgoing, 413, 'pilot_request_too_large');
        incoming.resume();
        return;
    }
    const chunks = [];
    let size = 0;
    incoming.on('data', chunk => {
        if (outgoing.writableEnded) return;
        size += chunk.length;
        if (size > limit) {
            chunks.length = 0;
            deny(outgoing, 413, 'pilot_request_too_large');
            return;
        }
        chunks.push(chunk);
    });
    incoming.on('end', () => {
        if (!outgoing.writableEnded) forwardBody(incoming, outgoing, Buffer.concat(chunks, size));
    });
    incoming.on('error', error => outgoing.destroy(error));
}

function forwardBody(incoming, outgoing, body) {
    const headers = {};
    for (const name of ['authorization', 'idempotency-key', 'content-type', 'accept']) {
        if (typeof incoming.headers[name] === 'string') {
            headers[name] = incoming.headers[name];
        }
    }
    if (body.length > 0 || incoming.method !== 'GET') headers['content-length'] = body.length;
    const upstream = request({ hostname: bind, port: backend, method: incoming.method, path: incoming.url, headers }, response => {
        outgoing.writeHead(response.statusCode, {
            'content-type': response.headers['content-type'] ?? 'application/json',
            'cache-control': 'no-store',
            ...(response.headers['retry-after'] ? { 'retry-after': response.headers['retry-after'] } : {}),
        });
        response.on('error', error => outgoing.destroy(error));
        response.pipe(outgoing);
    });
    upstream.setTimeout(8000, () => upstream.destroy());
    upstream.on('error', () => outgoing.headersSent ? outgoing.destroy() : deny(outgoing, 502, 'pilot_backend_unavailable'));
    outgoing.on('close', () => upstream.destroy());
    upstream.end(body);
}

if (!Number.isInteger(port) || !Number.isInteger(backend) || port < 1 || backend < 1 || port > 65535 || backend > 65535 || port === backend) {
    throw new Error('Choose separate valid loopback ports for the gateway and the ride API.');
}
const gateway = createServer({ requestTimeout: 12_000, headersTimeout: 8000, maxHeaderSize: 8192 }, (incoming, outgoing) => {
    const key = deviceTokenHash(incoming);
    if (incoming.method === 'POST' && incoming.url === '/api/v1/pilot-access') {
        incoming.resume();
        return enroll(incoming, outgoing, key);
    }
    if (!devices.has(key)) {
        deny(outgoing, 403, 'pilot_access_denied');
        return;
    }
    const joining = incoming.method === 'POST' && incoming.url === '/api/v1/ride-invites/redeem';
    if (!withinRateLimit(key, 90) || (joining && !withinRateLimit('join:' + key, 8))) {
        deny(outgoing, 429, 'pilot_rate_limited');
        return;
    }
    if (incoming.method === 'GET' && incoming.url === '/api/v1/pilot-access') {
        return confirmAccess(outgoing);
    }
    if (!routes.get(incoming.method)?.test(incoming.url)) {
        deny(outgoing, 404, 'pilot_route_not_found');
        return;
    }
    forward(incoming, outgoing);
});

gateway.listen(port, bind, () => console.log('The authenticated Phase 2 gateway is listening on loopback.'));
