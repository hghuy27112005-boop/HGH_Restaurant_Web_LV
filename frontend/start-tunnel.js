import { spawn, execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { syncTunnelEnv, isProvisioningFailure } from './scripts/tunnel-config.mjs';
import fs from 'node:fs';
import path from 'node:path';
import { createInterface } from 'node:readline';
import { setTimeout as sleep } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';

const frontend = path.dirname(fileURLToPath(import.meta.url));
const backend = path.resolve(frontend, '../backend');
const origin = 'http://127.0.0.1:8000';
const viteOrigin = 'http://127.0.0.1:5173';
const tunnelUrlPattern = /https:\/\/[a-z0-9-]+\.trycloudflare\.com\b/i;
const stop = new AbortController();

async function isHealthy(url, options) {
    try {
        const response = await fetch(url, {
            ...options,
            redirect: 'manual',
            signal: AbortSignal.any([stop.signal, AbortSignal.timeout(4000)]),
        });
        await response.body?.cancel();
        return response.ok;
    } catch {
        return false;
    }
}

async function isViteHealthy() {
    const hotFile = path.join(backend, 'public/hot');
    const hotUrl = await fs.promises.readFile(hotFile, 'utf8').catch(() => '');
    return hotUrl.trim() === viteOrigin && await isHealthy(`${viteOrigin}/@vite/client`);
}

async function waitUntil(check, timeoutMs, errorMessage) {
    const deadline = Date.now() + timeoutMs;
    while (Date.now() < deadline) {
        stop.signal.throwIfAborted();
        if (await check()) return;
        await sleep(1500, undefined, { signal: stop.signal });
    }
    throw new Error(errorMessage);
}

let cloudflared;
function stopTunnel() {
    stop.abort();
    cloudflared?.kill();
}
process.once('SIGINT', stopTunnel);
process.once('SIGTERM', stopTunnel);

try {
    const bundled = path.join(frontend, 'cloudflared.exe');
    const executable = process.platform === 'win32' && fs.existsSync(bundled) ? bundled : 'cloudflared';
    await waitUntil(() => isHealthy(`${origin}/up`), 10_000, 'Laravel is not running. Start php artisan serve first.');
    await waitUntil(isViteHealthy, 10_000, 'Vite is not running on port 5173. Start npm run dev first.');
    let tunnelUrl;
    let startupError;
    let closed;
    const retryDelays = [15000, 45000];
    for (let attempt = 0; attempt <= retryDelays.length; attempt++) {
        stop.signal.throwIfAborted();
        tunnelUrl = undefined;
        startupError = undefined;
        let provisioningFailure = '';
        cloudflared = spawn(executable, ['tunnel', '--url', origin], { windowsHide: true });
        cloudflared.on('error', error => { startupError = error; });
        closed = new Promise(resolve => cloudflared.once('close', (code, signal) => {
            startupError ??= new Error(provisioningFailure || `cloudflared stopped (code ${code ?? signal}).`);
            resolve();
        }));
        for (const stream of [cloudflared.stdout, cloudflared.stderr]) {
            createInterface({ input: stream }).on('line', line => {
                const match = line.match(tunnelUrlPattern);
                if (match && !tunnelUrl) tunnelUrl = match[0];
                if (isProvisioningFailure(line)) provisioningFailure = line;
                console.log(line);
            });
        }
        console.log(`Waiting for Cloudflare and Laravel (attempt ${attempt + 1}/3)...`);
        try {
            await waitUntil(async () => {
                if (startupError) throw startupError;
                return tunnelUrl && await isHealthy(`${tunnelUrl}/up`);
            }, 150_000, 'Quick Tunnel did not reach Laravel. Check the cloudflared connection log above.');
            break;
        } catch (error) {
            cloudflared.kill();
            await closed;
            if (stop.signal.aborted || !isProvisioningFailure(error.message) || attempt === retryDelays.length) throw error;
            console.log(`Cloudflare did not issue a tunnel ID. Retrying in ${retryDelays[attempt] / 1000}s...`);
            await sleep(retryDelays[attempt], undefined, { signal: stop.signal });
        }
    }

    stop.signal.throwIfAborted();
    if (startupError) throw startupError;
    syncTunnelEnv({ backend, frontend }, tunnelUrl);
    await promisify(execFile)('php', ['artisan', 'config:clear'], { cwd: backend, windowsHide: true, signal: stop.signal });
    console.log(`VNPay return URL: ${tunnelUrl}/vnpay/return`);
    console.log(`Waiting for Vite at ${viteOrigin}/@vite/client...`);
    await waitUntil(async () => {
        if (startupError) throw startupError;
        if (!(await isViteHealthy()) || !(await isHealthy(tunnelUrl))) return false;
        return isHealthy(`${viteOrigin}/__hgh_tunnel_ready`, {
            method: 'POST',
            headers: { 'X-HGH-Tunnel-Url': tunnelUrl },
        });
    }, 30_000, 'The tunnel is connected but the application did not load. Check the Laravel and Vite windows.');

    stop.signal.throwIfAborted();
    if (startupError) throw startupError;
    console.log(`\nTunnel ready: ${tunnelUrl}\n`);
    await closed;
    throw startupError;
} catch (error) {
    if (stop.signal.aborted) {
        console.log('\nTunnel stopped.');
    } else {
        console.error(`\nTunnel error: ${error.message}`);
        if (isProvisioningFailure(error.message)) console.error('Cloudflare refused Quick Tunnel provisioning (possibly a rate limit or service error). Wait before retrying; check https://www.cloudflarestatus.com/. This is not a Laravel or VNPay payment error.');
        process.exitCode = 1;
    }
    console.log('Run npm run tunnel in this window to start it again.');
} finally {
    cloudflared?.kill();
    process.removeListener('SIGINT', stopTunnel);
    process.removeListener('SIGTERM', stopTunnel);
}
