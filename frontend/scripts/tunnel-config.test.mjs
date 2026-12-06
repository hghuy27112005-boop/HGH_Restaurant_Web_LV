import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { rewriteEnv, tunnelSettings, syncTunnelEnv, isProvisioningFailure } from './tunnel-config.mjs';

const current = 'https://current-demo.trycloudflare.com';

test('every callback and application URL uses the new origin, even with missing or stale settings', () => {
    const source = 'APP_URL=https://old-demo.trycloudflare.com\nVNPAY_RETURN_URL="https://other-demo.trycloudflare.com/wrong-path"\nSANCTUM_STATEFUL_DOMAINS="localhost:5173,old-demo.trycloudflare.com"\nGOOGLE_REDIRECT_URL=https://old-demo.trycloudflare.com/auth/google/callback\n';
    const settings = tunnelSettings(current, source);
    assert.equal(settings.backend.VNPAY_RETURN_URL, `${current}/vnpay/return`);
    assert.equal(settings.backend.VNPAY_IPN_URL, `${current}/vnpay/ipn`);
    assert.equal(settings.backend.APP_FRONTEND_URL, current);
    assert.equal(settings.backend.GOOGLE_REDIRECT_URL, `${current}/auth/google/callback`);
    assert.equal(settings.backend.SANCTUM_STATEFUL_DOMAINS, 'localhost:5173,current-demo.trycloudflare.com');
    assert.equal(settings.frontend.VITE_API_URL, `${current}/api`);
    assert.equal(settings.frontend.VITE_CLOUDFLARED_URL, current);
});

test('env rewriting removes duplicate URL settings and preserves credentials, comments and CRLF', () => {
    const source = '# config\r\nAPP_URL=old\r\nAPP_URL=older\r\nVNPAY_HASH_SECRET=test-value-unchanged\r\n';
    const next = rewriteEnv(source, { APP_URL: current, VNPAY_RETURN_URL: `${current}/vnpay/return` });
    assert.equal(next.match(/^APP_URL=/gm).length, 1);
    assert.ok(next.includes('VNPAY_HASH_SECRET=test-value-unchanged\r\n'));
    assert.ok(next.startsWith('# config\r\n'));
    assert.equal(rewriteEnv(next, { APP_URL: current, VNPAY_RETURN_URL: `${current}/vnpay/return` }), next);
});

test('sync updates both project env files without leaking values or leaving temporary files', () => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'hgh-tunnel-test-'));
    try {
        const directories = { backend: path.join(root, 'backend'), frontend: path.join(root, 'frontend') };
        for (const directory of Object.values(directories)) {
            fs.mkdirSync(directory);
            fs.writeFileSync(path.join(directory, '.env'), 'APP_URL=https://old-demo.trycloudflare.com\n');
        }
        syncTunnelEnv(directories, current);
        const backend = fs.readFileSync(path.join(directories.backend, '.env'), 'utf8');
        assert.ok(backend.includes(`VNPAY_RETURN_URL=${current}/vnpay/return`));
        assert.ok(backend.includes(`APP_FRONTEND_URL=${current}`));
        assert.ok(fs.readFileSync(path.join(directories.frontend, '.env'), 'utf8').includes(`VITE_CLOUDFLARED_URL=${current}`));
        for (const directory of Object.values(directories)) assert.deepEqual(fs.readdirSync(directory), ['.env']);
    } finally {
        assert.equal(path.dirname(root), path.resolve(os.tmpdir()));
        assert.ok(path.basename(root).startsWith('hgh-tunnel-test-'));
        fs.rmSync(root, { recursive: true, force: true });
    }
});

test('only a plain HTTPS Quick Tunnel origin is accepted', () => {
    for (const url of ['http://example.trycloudflare.com', 'https://example.com', `${current}/vnpay/return`, `${current}?url=other`, 'https://user:pass@example.trycloudflare.com']) {
        assert.throws(() => tunnelSettings(url, ''));
    }
    assert.equal(tunnelSettings(`${current}/`, '').backend.APP_URL, current);
});

test('temporary provisioning failures can retry, local startup errors do not', () => {
    for (const message of ['failed to parse quick Tunnel ID: invalid UUID length: 0', 'quick tunnel provisioning failed with status 429', 'Tunnelstore request failed']) assert.equal(isProvisioningFailure(message), true);
    for (const message of ['spawn cloudflared ENOENT', 'Laravel is not running']) assert.equal(isProvisioningFailure(message), false);
});
