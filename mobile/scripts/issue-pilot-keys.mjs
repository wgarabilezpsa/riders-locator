import { createHmac, randomBytes, randomInt } from 'node:crypto';
import { writeFileSync } from 'node:fs';

const [registry, delivery, address, quantity = '20'] = process.argv.slice(2);
const count = Number(quantity);
if (!registry || !delivery || !address || new URL(address).protocol !== 'https:'
    || !Number.isInteger(count) || count < 1 || count > 100) {
    throw new Error('Usage: node scripts/issue-pilot-keys.mjs registry.json delivery.json https://host [count]');
}

const secret = randomBytes(32).toString('hex');
const codes = new Set();
while (codes.size < count) {
    codes.add(String(randomInt(1_000_000_000_000)).padStart(12, '0'));
}
const hashes = Array.from(codes, code => createHmac('sha256', secret).update(code).digest('hex'));
const handoff = { https_address: new URL(address).origin };
let index = 1;
for (const code of codes) {
    handoff['device_' + index++] = code;
}
const options = { flag: 'wx', mode: 0o600 };
writeFileSync(registry, JSON.stringify({ secret, hashes }), options);
writeFileSync(delivery, JSON.stringify(handoff, null, 2) + '\n', options);
console.log('Issued ' + count + ' single-use device keys.');
