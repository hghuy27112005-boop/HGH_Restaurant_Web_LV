import fs from 'node:fs';
import path from 'node:path';

export function rewriteEnv(source, values) {
    const newline = source.includes('\r\n') ? '\r\n' : '\n';
    const remaining = new Map(Object.entries(values));
    const lines = source.split(/\r?\n/).map(line => {
        const match = line.match(/^\s*([A-Z0-9_]+)\s*=/);
        if (!match || !Object.hasOwn(values, match[1])) return line;
        // Drop duplicate settings so dotenv cannot keep an older hostname.
        if (!remaining.has(match[1])) return null;
        remaining.delete(match[1]);
        return `${match[1]}=${values[match[1]]}`;
    }).filter(line => line !== null);
    for (const [key, value] of remaining) lines.splice(lines.at(-1) === '' ? lines.length - 1 : lines.length, 0, `${key}=${value}`);
    return lines.join(newline);
}

export function tunnelSettings(url, backendSource) {
    const parsed = new URL(url);
    if (parsed.protocol !== 'https:' || !/^[a-z0-9-]+\.trycloudflare\.com$/.test(parsed.hostname)
        || parsed.port || parsed.username || parsed.password || parsed.pathname !== '/' || parsed.search || parsed.hash) {
        throw new Error('Expected the HTTPS origin of the current Quick Tunnel.');
    }
    const origin = parsed.origin;
    const current = backendSource.match(/^SANCTUM_STATEFUL_DOMAINS\s*=\s*(.*)$/m)?.[1] || '';
    const domains = current.trim().replace(/^["']|["']$/g, '').split(',').map(value => value.trim())
        .filter(value => value && !value.endsWith('.trycloudflare.com'));
    const backend = {
        APP_URL: origin, APP_FRONTEND_URL: origin, ASSET_URL: origin,
        SANCTUM_STATEFUL_DOMAINS: [...new Set([...domains, parsed.hostname])].join(','),
        VNPAY_RETURN_URL: `${origin}/vnpay/return`,
        VNPAY_IPN_URL: `${origin}/vnpay/ipn`,
    };
    for (const key of ['GOOGLE_REDIRECT_URL', 'FACEBOOK_REDIRECT_URL']) {
        const previous = backendSource.match(new RegExp(`^${key}=(.*)$`, 'm'))?.[1];
        if (previous !== undefined) backend[key] = previous.replace(/(?:<your-tunnel>|[a-z0-9-]+)\.trycloudflare\.com/gi, parsed.hostname);
    }
    return { backend, frontend: {
        VITE_MODE: 'cloudflared', VITE_API_URL: `${origin}/api`, VITE_CLOUDFLARED_URL: origin, APP_URL: origin,
    } };
}

export function syncTunnelEnv(directories, url) {
    const sources = Object.fromEntries(['backend', 'frontend'].map(key => {
        const filename = path.join(directories[key], '.env');
        return [key, fs.readFileSync(fs.existsSync(filename) ? filename : `${filename}.cloudflared.backup`, 'utf8')];
    }));
    const values = tunnelSettings(url, sources.backend);
    for (const key of ['backend', 'frontend']) {
        const filename = path.join(directories[key], '.env');
        const temp = `${filename}.cloudflared.${process.pid}.tmp`;
        try {
            fs.writeFileSync(temp, rewriteEnv(sources[key], values[key]), { mode: 0o600, flag: 'wx' });
            fs.renameSync(temp, filename);
        } finally {
            fs.rmSync(temp, { force: true });
        }
    }
}

export function isProvisioningFailure(message) {
    return /failed to parse quick Tunnel ID|quick tunnel provisioning failed|status (?:429|5\d\d)|Tunnelstore request failed/i.test(message);
}
