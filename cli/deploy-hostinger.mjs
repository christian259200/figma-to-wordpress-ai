#!/usr/bin/env node
// Installs (or updates) the PagePort plugin on a WordPress site hosted at Hostinger, through the Hostinger API.
// Usage:  HOSTINGER_API_TOKEN=... node cli/deploy-hostinger.mjs --domain example.com [--plugin plugin/pageport]
// The token is read from the environment and never printed.
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';

const API = 'https://developers.hostinger.com';
const args = process.argv.slice(2);
const option = (name, fallback) => (args.includes(name) ? args[args.indexOf(name) + 1] : fallback);
const domain = option('--domain');
const pluginDir = path.resolve(option('--plugin', 'plugin/pageport'));
const slug = path.basename(pluginDir);
const token = process.env.HOSTINGER_API_TOKEN || '';

function fail(message) {
  console.error(`\n✖ ${message}\n`);
  process.exit(1);
}
if (!domain) fail('Falta el dominio: --domain tudominio.com');
if (!token) fail('Falta la variable HOSTINGER_API_TOKEN (hPanel, Perfil, API).');
if (!fs.existsSync(path.join(pluginDir, `${slug}.php`))) fail(`No encuentro ${slug}.php en ${pluginDir}`);

async function api(method, route, body) {
  const res = await fetch(API + route, {
    method,
    headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json', Accept: 'application/json' },
    body: body ? JSON.stringify(body) : undefined,
  });
  const text = await res.text();
  if (!res.ok) fail(`Hostinger respondió ${res.status} en ${route}: ${text.slice(0, 300)}`);
  return text ? JSON.parse(text) : null;
}

function walk(dir, base = dir, out = []) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) walk(full, base, out);
    else if (entry.isFile()) out.push(path.relative(base, full).split(path.sep).join('/'));
  }
  return out;
}

async function tusUpload(up, remotePath, data) {
  const url = `${up.url.replace(/\/$/, '')}/${remotePath}?override=true`;
  const headers = { 'X-Auth': up.auth_key, 'X-Auth-Rest': up.rest_auth_key, 'Tus-Resumable': '1.0.0' };
  for (let attempt = 1; attempt <= 3; attempt++) {
    try {
      const create = await fetch(url, { method: 'POST', headers: { ...headers, 'Upload-Length': String(data.length), 'Upload-Offset': '0' } });
      if (![200, 201, 204].includes(create.status)) throw new Error(`create ${create.status}`);
      const patch = await fetch(url, { method: 'PATCH', headers: { ...headers, 'Content-Type': 'application/offset+octet-stream', 'Upload-Offset': '0' }, body: data });
      if (![200, 204].includes(patch.status) || Number(patch.headers.get('upload-offset')) !== data.length) throw new Error(`upload ${patch.status}`);
      return;
    } catch (error) {
      if (attempt === 3) fail(`No se pudo subir ${remotePath}: ${error.message}`);
    }
  }
}

// 1. The hosting account that owns the domain.
const sites = await api('GET', `/api/hosting/v1/websites?domain=${encodeURIComponent(domain)}`);
const site = (sites && (sites.data || sites))[0];
if (!site || !site.username) fail(`El token no tiene acceso a ${domain}. Comprueba el dominio y que el token sea de esa cuenta.`);
const username = site.username;

// 2. Upload every plugin file to a fresh folder.
const up = await api('POST', '/api/hosting/v1/files/upload-urls', { username, domain });
const folder = `${slug}-${crypto.randomBytes(4).toString('hex')}`;
const files = walk(pluginDir);
let done = 0;
for (const rel of files) {
  await tusUpload(up, `wp-content/plugins/${folder}/${rel}`, fs.readFileSync(path.join(pluginDir, rel)));
  done++;
}
console.log(`✔ ${done} archivos subidos a wp-content/plugins/${folder}`);

// 3. Hostinger moves the folder to wp-content/plugins/<slug> and activates the plugin.
const result = await api('POST', `/api/hosting/v1/accounts/${username}/websites/${domain}/wordpress/plugins/deploy`, { slug, plugin_path: folder });
console.log(`✔ Instalación pedida a Hostinger: ${(result && result.message) || 'OK'}`);
console.log(`  Comprueba en ${domain}/wp-admin, Plugins, que "${slug}" está activo (tarda menos de un minuto).\n`);
