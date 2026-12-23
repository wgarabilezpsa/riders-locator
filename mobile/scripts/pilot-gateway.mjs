import { createHash, timingSafeEqual } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { createServer, request } from 'node:http';

const bind = '127.0.0.1';
const port = Number(process.env.RIDERS_PILOT_GATE_PORT ?? 8121);
const backend = Number(process.env.RIDERS_PILOT_BACKEND_PORT ?? 8120);
const keysFile = process.argv[2];
const id = '[0-7][0-9A-HJKMNP-TV-Z]{25}';
const routes = new Map([
    ['GET', new RegExp('^/api/v1/rides(?:/' + id + '/snapshot)?$', 'i')],
    ['POST', new RegExp('^/api/v1/(?:leader/(?:login|logout)|ride-invites/redeem|rides(?:/' + id + '/(?:start|end))?)$', 'i')],
    ['PUT', new RegExp('^/api/v1/rides/' + id + '/(?:invite|sweep)$', 'i')],
    ['DELETE', new RegExp('^/api/v1/rides/' + id + '/(?:invite|membership|members/' + id + ')$', 'i')],
]);

function deviceHashes() {
    const values = JSON.parse(readFileSync(keysFile, 'utf8'));
    if (!Array.isArray(values) || values.length < 1 || values.length > 20
        || !values.every(value => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value))) {
        throw new Error('The pilot key file must contain 1–20 SHA-256 hashes.');
    }
    return values.map(value => Buffer.from(value, 'hex'));
}

function deny(response, status, code) {
    response.writeHead(status, {
        'content-type': 'application/json',
        'cache-control': 'no-store',
        ...(status === 429 ? { 'retry-after': '60' } : {}),
    });
    response.end(JSON.stringify({ code }));
}

function authorizedKey(incoming) {
    const key = incoming.headers['x-riders-pilot-key'];
    if (typeof key !== 'string' || !/^[a-f0-9]{64}$/.test(key)) {
        return null;
    }
    const hash = createHash('sha256').update(key, 'ascii').digest();
    try {
        return deviceHashes().some(candidate => timingSafeEqual(candidate, hash)) ? hash.toString('hex') : null;
    } catch {
        return null;
    }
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
deviceHashes();

const gateway = createServer({ requestTimeout: 12_000, headersTimeout: 8000, maxHeaderSize: 8192 }, (incoming, outgoing) => {
    const key = authorizedKey(incoming);
    if (key === null) {
        deny(outgoing, 403, 'pilot_access_denied');
        return;
    }
    const joining = incoming.method === 'POST' && incoming.url === '/api/v1/ride-invites/redeem';
    if (!withinRateLimit(key, 90) || (joining && !withinRateLimit('join:' + key, 8))) {
        deny(outgoing, 429, 'pilot_rate_limited');
        return;
    }
    if (incoming.method === 'GET' && incoming.url === '/api/v1/pilot-access') {
        outgoing.writeHead(204, { 'x-riders-pilot-access': 'ok', 'cache-control': 'no-store' });
        outgoing.end();
        return;
    }
    if (!routes.get(incoming.method)?.test(incoming.url)) {
        deny(outgoing, 404, 'pilot_route_not_found');
        return;
    }
    forward(incoming, outgoing);
});

gateway.listen(port, bind, () => console.log('The authenticated Phase 2 gateway is listening on loopback.'));
