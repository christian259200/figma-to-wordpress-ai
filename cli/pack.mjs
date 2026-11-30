#!/usr/bin/env node
// Builds a project (Next.js, Vite, CRA, Astro or plain HTML) and packs the static output into a ZIP for the PagePort plugin.
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';

const args = process.argv.slice(2);
const flag = (name) => args.includes(name);
const option = (name) => (args.includes(name) ? args[args.indexOf(name) + 1] : undefined);
const positional = args.filter((a, i) => !a.startsWith('--') && args[i - 1] !== '--out');

if (flag('--help')) {
  console.log('Uso: node pack.mjs [carpeta-del-proyecto] [--out archivo.zip] [--no-build] [--keep-root]');
  process.exit(0);
}

const project = path.resolve(positional[0] ?? '.');
const SKIP = new Set(['node_modules', '.git', '.next', '.vercel', '.DS_Store']);
const BUILD_DIRS = ['out', 'dist', 'build', '.output/public'];

function fail(message) {
  console.error(`\n✖ ${message}\n`);
  process.exit(1);
}

function walk(dir, base = dir, files = []) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    if (SKIP.has(entry.name)) continue;
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) walk(full, base, files);
    else if (entry.isFile() && !entry.name.endsWith('.zip')) files.push(path.relative(base, full).split(path.sep).join('/'));
  }
  return files;
}

const hasHtml = (dir) => fs.existsSync(dir) && walk(dir).some((f) => /\.html?$/i.test(f));

function findSource() {
  const pkgPath = path.join(project, 'package.json');
  if (!fs.existsSync(pkgPath)) {
    if (!flag('--keep-root') && !hasHtml(project)) fail(`No hay archivos .html en ${project}`);
    return project;
  }
  const pkg = JSON.parse(fs.readFileSync(pkgPath, 'utf8'));
  if (!pkg.scripts?.build) return project;

  if (!flag('--no-build')) {
    const run = (cmd) => {
      console.log(`\n> ${cmd}`);
      if (spawnSync(cmd, { cwd: project, stdio: 'inherit', shell: true }).status !== 0) fail(`Falló: ${cmd}`);
    };
    if (!fs.existsSync(path.join(project, 'node_modules'))) run('npm install');
    run('npm run build');
  }

  const found = BUILD_DIRS.map((d) => path.join(project, d)).find(hasHtml);
  if (found) return found;

  const deps = { ...pkg.dependencies, ...pkg.devDependencies };
  if (deps.next) {
    fail(
      "Next.js no generó la carpeta out/. Añade a next.config:\n\n  output: 'export',\n  images: { unoptimized: true },\n\nLas rutas API, server actions y middleware no se pueden exportar a WordPress."
    );
  }
  fail(`No encuentro el build estático (busqué: ${BUILD_DIRS.join(', ')}).`);
}

const CRC_TABLE = Array.from({ length: 256 }, (_, n) => {
  let c = n;
  for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
  return c >>> 0;
});

function crc32(buf) {
  let c = 0xffffffff;
  for (let i = 0; i < buf.length; i++) c = CRC_TABLE[(c ^ buf[i]) & 0xff] ^ (c >>> 8);
  return (c ^ 0xffffffff) >>> 0;
}

function writeZip(sourceDir, files, prefix, outFile) {
  const out = fs.openSync(outFile, 'w');
  const central = [];
  let offset = 0;

  for (const rel of files) {
    const data = fs.readFileSync(path.join(sourceDir, rel));
    const deflated = zlib.deflateRawSync(data, { level: 9 });
    const stored = deflated.length >= data.length;
    const body = stored ? data : deflated;
    const name = Buffer.from(prefix + rel, 'utf8');

    const header = Buffer.alloc(30);
    header.writeUInt32LE(0x04034b50, 0);
    header.writeUInt16LE(20, 4);
    header.writeUInt16LE(0x0800, 6);
    header.writeUInt16LE(stored ? 0 : 8, 8);
    header.writeUInt16LE(0, 10);
    header.writeUInt16LE(0x21, 12);
    header.writeUInt32LE(crc32(data), 14);
    header.writeUInt32LE(body.length, 18);
    header.writeUInt32LE(data.length, 22);
    header.writeUInt16LE(name.length, 26);
    header.writeUInt16LE(0, 28);

    const entry = Buffer.alloc(46);
    entry.writeUInt32LE(0x02014b50, 0);
    entry.writeUInt16LE(20, 4);
    header.copy(entry, 6, 4, 30);
    entry.writeUInt32LE(offset, 42);
    central.push(entry, name);

    fs.writeSync(out, header);
    fs.writeSync(out, name);
    fs.writeSync(out, body);
    offset += 30 + name.length + body.length;
  }

  const directory = Buffer.concat(central);
  const end = Buffer.alloc(22);
  end.writeUInt32LE(0x06054b50, 0);
  end.writeUInt16LE(files.length, 8);
  end.writeUInt16LE(files.length, 10);
  end.writeUInt32LE(directory.length, 12);
  end.writeUInt32LE(offset, 16);
  fs.writeSync(out, directory);
  fs.writeSync(out, end);
  fs.closeSync(out);
}

if (!fs.existsSync(project)) fail(`No existe la carpeta ${project}`);

const source = findSource();
const files = walk(source).sort();
if (files.length > 65535) fail('Demasiados archivos para un ZIP estándar.');

const outFile = path.resolve(option('--out') ?? `${path.basename(project)}.zip`);
const prefix = flag('--keep-root') ? `${path.basename(source)}/` : '';
writeZip(source, files, prefix, outFile);

const mb = (fs.statSync(outFile).size / 1048576).toFixed(2);
console.log(`\n✔ ${outFile}\n  ${files.length} archivos, ${mb} MB (origen: ${path.relative(process.cwd(), source) || '.'})`);
console.log(flag('--keep-root')
  ? '  Súbelo en WordPress: Plugins, Añadir nuevo, Subir plugin.\n'
  : '  Súbelo en WordPress: menú PagePort, Importar build.\n');
