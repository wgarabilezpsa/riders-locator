import { spawnSync } from 'node:child_process';
import { createPrivateKey, X509Certificate } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { request } from 'node:http';
import { createServer } from 'node:https';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const host = '127.0.0.1';
const port = Number(process.env.RIDERS_LOCAL_HTTPS_PORT ?? 8443);
const args = process.argv.slice(2);
const backendPort = Number(args.find(arg => arg !== '--prepare-only') ?? 8000);

if (!Number.isInteger(port) || port < 1 || port > 65535) {
    throw new Error('RIDERS_LOCAL_HTTPS_PORT must be a valid HTTPS port.');
}
if (!Number.isInteger(backendPort) || backendPort < 1 || backendPort > 65535 || backendPort === port) {
    throw new Error(`Give Laravel a valid HTTP port other than ${port}.`);
}

const nativeDirectory = fileURLToPath(new URL('../nativephp/', import.meta.url));
const androidSources = join(nativeDirectory, 'android', 'app', 'src');
const defaultTrustBundle = join(androidSources, 'main', 'assets', 'cacert.pem');
if (!existsSync(defaultTrustBundle)) {
    throw new Error('Install the NativePHP Android project before starting local HTTPS.');
}

// NativePHP excludes its native directory from the Laravel bundle. Keep the
// key there and place only the certificate in the Android debug source set.
const certificateDirectory = join(nativeDirectory, 'local-https');
const certificateFile = join(certificateDirectory, 'server.pem');
const keyFile = join(certificateDirectory, 'server-key.pem');
const debugAssets = join(androidSources, 'debug', 'assets');

function hasLocalCertificate() {
    try {
        const certificate = new X509Certificate(readFileSync(certificateFile));
        const key = createPrivateKey(readFileSync(keyFile));
        return Date.parse(certificate.validTo) > Date.now()
            && certificate.checkIP(host) === host
            && certificate.checkPrivateKey(key);
    } catch {
        return false;
    }
}

if (!hasLocalCertificate()) {
    const gitOpenSSL = join(process.env.ProgramFiles ?? '', 'Git', 'usr', 'bin', 'openssl.exe');
    const openssl = existsSync(gitOpenSSL) ? gitOpenSSL : 'openssl';
    mkdirSync(certificateDirectory, { recursive: true });

    const generation = spawnSync(openssl, [
        'req', '-x509', '-newkey', 'rsa:2048', '-sha256', '-nodes', '-days', '365',
        '-subj', `/CN=${host}`, '-addext', `subjectAltName=IP:${host}`,
        '-addext', 'basicConstraints=critical,CA:FALSE',
        '-addext', 'keyUsage=critical,digitalSignature,keyEncipherment',
        '-addext', 'extendedKeyUsage=serverAuth', '-out', certificateFile, '-keyout', keyFile,
    ], { encoding: 'utf8' });

    if (generation.error?.code === 'ENOENT') {
        throw new Error('Install OpenSSL or Git for Windows before starting local HTTPS.');
    }
    if (generation.status !== 0) {
        throw new Error(`Could not create the local HTTPS certificate. ${generation.error ?? generation.stderr}`);
    }
    console.log('Created a local certificate. Rebuild the Android debug APK to trust it.');
}

const certificate = readFileSync(certificateFile);
mkdirSync(debugAssets, { recursive: true });
writeFileSync(join(debugAssets, 'cacert.pem'), `${readFileSync(defaultTrustBundle, 'utf8').trimEnd()}\n${certificate}`);
writeFileSync(join(debugAssets, 'riders-local-https.pem'), certificate);
if (args.includes('--prepare-only')) {
    process.exit(0);
}

const proxy = createServer({
    cert: certificate,
    key: readFileSync(keyFile),
}, (incoming, outgoing) => {
    const upstream = request({
        hostname: host,
        port: backendPort,
        method: incoming.method,
        path: incoming.url,
        headers: { ...incoming.headers, host: `${host}:${backendPort}` },
    }, response => {
        outgoing.writeHead(response.statusCode, response.headers);
        response.on('error', error => outgoing.destroy(error));
        response.pipe(outgoing);
    });

    upstream.setTimeout(5_000, () => upstream.destroy(new Error('Laravel did not respond')));
    upstream.on('error', () => {
        if (outgoing.headersSent) {
            outgoing.destroy();
            return;
        }

        outgoing.writeHead(502, { 'content-type': 'application/json', 'cache-control': 'no-store' });
        outgoing.end(JSON.stringify({ error: `Laravel is unavailable at http://${host}:${backendPort}` }));
    });
    outgoing.on('close', () => upstream.destroy());
    incoming.pipe(upstream);
});

proxy.listen(port, host, () => {
    console.log(`https://${host}:${port} -> http://${host}:${backendPort}`);
});
