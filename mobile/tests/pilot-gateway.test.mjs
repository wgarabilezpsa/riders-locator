import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { once } from 'node:events';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';

test('only one device can claim a code, including after a gateway restart', async t => {
    const temp = mkdtempSync(join(tmpdir(), 'riders-enrollment-'));
    const registry = join(temp, 'registry.json');
    const delivery = join(temp, 'delivery.json');
    const port = 18121;
    let gateway;
    t.after(async () => {
        if (gateway?.exitCode === null && gateway.signalCode === null) {
            const exited = once(gateway, 'exit');
            gateway.kill();
            await exited;
        }
        rmSync(temp, { recursive: true });
    });
    execFileSync(process.execPath, ['scripts/issue-pilot-keys.mjs', registry, delivery, 'https://example.test']);
    const { https_address, ...codes } = JSON.parse(readFileSync(delivery, 'utf8'));
    assert.equal(new Set(Object.values(codes)).size, 20);
    for (const code of Object.values(codes)) assert.match(code, /^[0-9]{12}$/);

    async function startGateway() {
        gateway = spawn(process.execPath, ['scripts/pilot-gateway.mjs', registry], {
            env: { ...process.env, RIDERS_PILOT_GATE_PORT: String(port) },
        });
        await Promise.race([
            once(gateway.stdout, 'data'),
            once(gateway, 'exit').then(() => { throw new Error('Gateway failed to start'); }),
        ]);
    }
    const endpoint = 'http://127.0.0.1:' + port + '/api/v1/pilot-access';
    const token = () => randomBytes(32).toString('hex');
    const access = (key, code) => fetch(endpoint, {
        method: code ? 'POST' : 'GET',
        headers: { 'X-Riders-Pilot-Key': key, ...(code ? { 'X-Riders-Enrollment-Code': code } : {}) },
    });
    await startGateway();
    const contenders = [token(), token()];
    const results = await Promise.all(contenders.map(key => access(key, codes.device_1)));
    const winner = results.findIndex(response => response.status === 204);
    assert.notEqual(winner, -1);
    assert.equal(results[1 - winner].status, 409);
    assert.equal((await access(codes.device_1)).status, 403);
    assert.equal((await access(contenders[1 - winner])).status, 403);
    const exited = once(gateway, 'exit');
    gateway.kill();
    await exited;
    await startGateway();
    assert.equal((await access(token(), codes.device_1)).status, 409);
    assert.equal((await access(contenders[winner])).status, 204);
    assert.equal((await access(token(), codes.device_2)).status, 204);

    const ride = '01J00000000000000000000000';
    const path = 'http://127.0.0.1:' + port + '/api/v1/rides/' + ride;
    const request = (method, suffix, key) => fetch(path + suffix, {
        method, headers: { 'X-Riders-Pilot-Key': key },
    });
    for (const [method, suffix] of [['POST', '/sharing'], ['POST', '/location-beacon'], ['DELETE', '/sharing?generation=' + ride]]) {
        assert.equal((await request(method, suffix, token())).status, 403);
    }
    assert.equal((await request('DELETE', '/sharing', contenders[winner])).status, 404);
    assert.equal((await request('DELETE', '/sharing?generation=' + ride + '&extra=1', contenders[winner])).status, 404);
});
