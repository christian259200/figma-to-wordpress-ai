#!/usr/bin/env node
// Writes a demo landing page in the exact shape of the Figma REST API (GET /v1/files/:key/nodes)
// plus the PNG files the mock serves for image fills and rendered layers.
// Usage: node tests/fixtures/build-figma-fixture.mjs
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';
import { fileURLToPath } from 'node:url';

const OUT = path.join(path.dirname(fileURLToPath(import.meta.url)), 'figma');
fs.mkdirSync(path.join(OUT, 'images'), { recursive: true });

const hex = (h, a = 1) => {
  const n = parseInt(h.replace('#', ''), 16);
  return { r: ((n >> 16) & 255) / 255, g: ((n >> 8) & 255) / 255, b: (n & 255) / 255, a };
};
const solid = (h, opacity) => ({ blendMode: 'NORMAL', type: 'SOLID', color: hex(h), ...(opacity !== undefined ? { opacity } : {}) });
const box = (x, y, width, height) => ({ x, y, width, height });
let seq = 100;
const nid = () => `${seq++}:${seq++}`;

const font = 'DM Sans';
function text(name, chars, x, y, w, h, s = {}) {
  const fontSize = s.size ?? 16;
  return {
    id: s.id ?? nid(),
    name,
    type: 'TEXT',
    absoluteBoundingBox: box(x, y, w, h),
    fills: [solid(s.color ?? '#1B1B1B')],
    characters: chars,
    style: {
      fontFamily: font,
      fontPostScriptName: null,
      fontWeight: s.weight ?? 400,
      fontSize,
      textAutoResize: s.hug ? 'WIDTH_AND_HEIGHT' : 'HEIGHT',
      textAlignHorizontal: s.align ?? 'LEFT',
      textAlignVertical: 'TOP',
      letterSpacing: s.tracking ?? 0,
      lineHeightPx: s.lh ?? Math.round(fontSize * 1.25),
      lineHeightPercentFontSize: ((s.lh ?? Math.round(fontSize * 1.25)) / fontSize) * 100,
      lineHeightUnit: 'PIXELS',
      ...(s.upper ? { textCase: 'UPPER' } : {}),
      ...(s.underline ? { textDecoration: 'UNDERLINE' } : {}),
      ...(s.link ? { hyperlink: { type: 'URL', url: s.link } } : {}),
      ...(s.paragraph ? { paragraphSpacing: s.paragraph } : {}),
    },
    characterStyleOverrides: s.overrides ?? [],
    styleOverrideTable: s.table ?? {},
    lineTypes: s.lineTypes ?? chars.split('\n').map(() => 'NONE'),
    lineIndentations: chars.split('\n').map(() => (s.lineTypes ? 1 : 0)),
    ...(s.sizingH ? { layoutSizingHorizontal: s.sizingH, layoutSizingVertical: 'HUG' } : {}),
    ...(s.visible === false ? { visible: false } : {}),
    ...(s.absolute ? { layoutPositioning: 'ABSOLUTE' } : {}),
  };
}

function button(name, label, x, y, w, h, s) {
  const padX = (w - s.textW) / 2;
  const padY = (h - 20) / 2;
  return {
    id: nid(),
    name,
    type: 'INSTANCE',
    absoluteBoundingBox: box(x, y, w, h),
    fills: s.fill ? [solid(s.fill)] : [],
    strokes: s.stroke ? [solid(s.stroke)] : [],
    strokeWeight: s.stroke ? 1.5 : 0,
    strokeAlign: 'INSIDE',
    cornerRadius: s.radius ?? 999,
    layoutMode: 'HORIZONTAL',
    primaryAxisSizingMode: 'AUTO',
    counterAxisSizingMode: 'AUTO',
    primaryAxisAlignItems: 'CENTER',
    counterAxisAlignItems: 'CENTER',
    paddingLeft: padX,
    paddingRight: padX,
    paddingTop: padY,
    paddingBottom: padY,
    itemSpacing: 8,
    layoutSizingHorizontal: 'HUG',
    layoutSizingVertical: 'HUG',
    effects: [],
    children: [text('Label', label, x + padX, y + padY, s.textW, 20, { weight: 600, color: s.color, hug: true, link: s.link })],
  };
}

function vectorIcon(id, name, x, y, size, color) {
  return {
    id,
    name,
    type: 'FRAME',
    absoluteBoundingBox: box(x, y, size, size),
    fills: [],
    layoutMode: 'NONE',
    children: [
      { id: id.replace(':', ':9'), name: 'Vector', type: 'VECTOR', absoluteBoundingBox: box(x + 6, y + 6, size - 12, size - 12), fills: [solid(color)] },
    ],
  };
}

const W = 1440;
const PAD = 120;

// 1. Navigation
const nav = {
  id: '10:0', name: 'Nav', type: 'FRAME', absoluteBoundingBox: box(0, 0, W, 88), fills: [solid('#F7F7F0')],
  layoutMode: 'HORIZONTAL', primaryAxisAlignItems: 'SPACE_BETWEEN', counterAxisAlignItems: 'CENTER',
  paddingLeft: PAD, paddingRight: PAD, paddingTop: 24, paddingBottom: 24, itemSpacing: 24,
  layoutSizingHorizontal: 'FILL', layoutSizingVertical: 'HUG',
  children: [
    {
      id: '10:1', name: 'Logo', type: 'GROUP', absoluteBoundingBox: box(PAD, 24, 140, 40), fills: [],
      children: [
        { id: '10:2', name: 'Mark', type: 'VECTOR', absoluteBoundingBox: box(PAD, 24, 40, 40), fills: [solid('#1455C8')] },
        { id: '10:3', name: 'Wordmark', type: 'VECTOR', absoluteBoundingBox: box(PAD + 52, 34, 88, 20), fills: [solid('#111111')] },
      ],
    },
    {
      id: '10:4', name: 'Links', type: 'FRAME', absoluteBoundingBox: box(576, 34, 240, 20), fills: [],
      layoutMode: 'HORIZONTAL', itemSpacing: 32, counterAxisAlignItems: 'CENTER', primaryAxisSizingMode: 'AUTO', counterAxisSizingMode: 'AUTO',
      layoutSizingHorizontal: 'HUG', layoutSizingVertical: 'HUG',
      children: [
        text('Servicios', 'Servicios', 576, 34, 70, 20, { weight: 500, hug: true, link: 'https://example.com/servicios' }),
        text('Casos', 'Casos', 678, 34, 48, 20, { weight: 500, hug: true }),
        text('Precios', 'Precios', 758, 34, 58, 20, { weight: 500, hug: true }),
      ],
    },
    button('Button/Primary', 'Reservar llamada', 1132, 22, 188, 44, { fill: '#1455C8', color: '#FFFFFF', textW: 140, link: 'https://example.com/reservar' }),
  ],
};

// 2. Hero: no auto layout, background photo with a dark overlay, text and buttons placed by hand.
const hero = {
  id: '20:0', name: 'Hero', type: 'FRAME', absoluteBoundingBox: box(0, 88, W, 640), fills: [], layoutMode: 'NONE',
  layoutSizingHorizontal: 'FILL', layoutSizingVertical: 'FIXED', clipsContent: true,
  children: [
    {
      id: '20:1', name: 'Hero photo', type: 'RECTANGLE', absoluteBoundingBox: box(0, 88, W, 640),
      fills: [
        { blendMode: 'NORMAL', type: 'IMAGE', scaleMode: 'FILL', imageRef: 'a1b2c3d4e5f6heroimage00000000000000001' },
        solid('#0B1530', 0.55),
      ],
    },
    text('Eyebrow', 'Agencia de marketing con IA', PAD, 238, 330, 20, { size: 14, weight: 700, color: '#E9F13A', tracking: 2, upper: true, hug: true }),
    text('Title', 'Diseños de Figma convertidos en páginas que tu equipo puede editar', PAD, 274, 760, 128, { size: 56, weight: 700, color: '#FFFFFF', lh: 64 }),
    text('Intro', 'Pasa de la maqueta a WordPress sin rehacer nada: secciones, textos, imágenes y botones quedan como bloques nativos de Elementor.', PAD, 426, 620, 60, { size: 20, color: '#E6E8EE', lh: 30 }),
    button('Button/Accent', 'Ver casos', PAD, 518, 150, 52, { fill: '#E9F13A', color: '#111111', textW: 94, radius: 12 }),
    button('Button/Ghost', 'Hablar con nosotros', 286, 518, 220, 52, { stroke: '#FFFFFF', color: '#FFFFFF', textW: 164, radius: 12 }),
  ],
};

// 3. Services: auto layout, three cards in a row.
const cardsY = 1024;
const cards = ['SEO', 'Ads', 'Web'].map((label, i) => {
  const x = PAD + i * (384 + 24);
  const kids = [
    vectorIcon(`30:${i + 1}1`, `Icon/${label}`, x + 32, cardsY + 32, 48, ['#1455C8', '#E0A100', '#2E9E6A'][i]),
    text('Card title', ['SEO que se mide', 'Anuncios con datos', 'Webs que convierten'][i], x + 32, cardsY + 96, 320, 28, { size: 22, weight: 600, sizingH: 'FILL' }),
    text(
      'Card body',
      [
        'Auditamos tu web y detectamos lo que frena tus ventas en buscadores.',
        'Campañas en Meta y Google con creatividades probadas cada semana.',
        'Del diseño en Figma a una página que tu equipo edita en minutos.',
      ][i],
      x + 32, cardsY + 140, 320, 72,
      i === 0
        ? { color: '#555555', lh: 24, sizingH: 'FILL', overrides: Array.from({ length: 29 }, (_, k) => (k >= 19 ? 1 : 0)), table: { 1: { fontWeight: 700 } } }
        : { color: '#555555', lh: 24, sizingH: 'FILL' }
    ),
  ];
  if (i === 0) {
    kids.push({
      id: '30:90', name: 'Badge', type: 'FRAME', absoluteBoundingBox: box(x + 384 - 24 - 64, cardsY + 24, 64, 24), layoutPositioning: 'ABSOLUTE',
      fills: [solid('#E9F13A')], cornerRadius: 999, layoutMode: 'HORIZONTAL', primaryAxisAlignItems: 'CENTER', counterAxisAlignItems: 'CENTER', paddingLeft: 10, paddingRight: 10, paddingTop: 4, paddingBottom: 4,
      children: [text('Badge text', 'Nuevo', x + 384 - 24 - 54, cardsY + 28, 44, 16, { size: 12, weight: 700, hug: true })],
    });
  }
  return {
    id: `30:${i + 1}0`, name: `Card ${label}`, type: 'FRAME', absoluteBoundingBox: box(x, cardsY, 384, 244),
    fills: [solid('#F7F7F0')], strokes: [solid('#E5E5DC')], strokeWeight: 1, strokeAlign: 'INSIDE', cornerRadius: 16,
    effects: [{ type: 'DROP_SHADOW', visible: true, color: { r: 0, g: 0, b: 0, a: 0.06 }, blendMode: 'NORMAL', offset: { x: 0, y: 8 }, radius: 24, spread: 0 }],
    layoutMode: 'VERTICAL', itemSpacing: 16, paddingLeft: 32, paddingRight: 32, paddingTop: 32, paddingBottom: 32,
    layoutSizingHorizontal: 'FILL', layoutSizingVertical: 'HUG', layoutGrow: 1,
    children: kids,
  };
});
const services = {
  id: '30:0', name: 'Services', type: 'FRAME', absoluteBoundingBox: box(0, 728, W, 636), fills: [solid('#FFFFFF')],
  layoutMode: 'VERTICAL', itemSpacing: 48, counterAxisAlignItems: 'CENTER', paddingLeft: PAD, paddingRight: PAD, paddingTop: 96, paddingBottom: 96,
  layoutSizingHorizontal: 'FILL', layoutSizingVertical: 'HUG',
  children: [
    text('Section title', 'Qué hacemos', 595, 824, 250, 48, { size: 40, weight: 700, align: 'CENTER', hug: true, lh: 48 }),
    text('Hidden note', 'Nota interna que no se publica', 595, 880, 250, 20, { visible: false }),
    text('Section intro', 'Tres servicios conectados para que cada euro de marketing tenga un número detrás.', 400, 920, 640, 56, { size: 18, color: '#555555', align: 'CENTER', lh: 28 }),
    {
      id: '30:5', name: 'Cards', type: 'FRAME', absoluteBoundingBox: box(PAD, cardsY, 1200, 244), fills: [],
      layoutMode: 'HORIZONTAL', itemSpacing: 24, counterAxisAlignItems: 'MIN', layoutSizingHorizontal: 'FILL', layoutSizingVertical: 'HUG',
      children: cards,
    },
  ],
};

// 4. Image beside text.
const split = {
  id: '40:0', name: 'How we work', type: 'FRAME', absoluteBoundingBox: box(0, 1364, W, 612), fills: [solid('#F7F7F0')],
  layoutMode: 'HORIZONTAL', itemSpacing: 64, counterAxisAlignItems: 'CENTER', paddingLeft: PAD, paddingRight: PAD, paddingTop: 96, paddingBottom: 96,
  layoutSizingHorizontal: 'FILL', layoutSizingVertical: 'HUG',
  children: [
    {
      id: '40:1', name: 'Team photo', type: 'RECTANGLE', absoluteBoundingBox: box(PAD, 1460, 560, 420), cornerRadius: 24,
      fills: [{ blendMode: 'NORMAL', type: 'IMAGE', scaleMode: 'FILL', imageRef: 'f6e5d4c3b2a1teamimage00000000000000002' }],
      layoutSizingHorizontal: 'FIXED', layoutSizingVertical: 'FIXED',
    },
    {
      id: '40:2', name: 'Copy', type: 'FRAME', absoluteBoundingBox: box(744, 1540, 576, 260), fills: [],
      layoutMode: 'VERTICAL', itemSpacing: 20, layoutSizingHorizontal: 'FILL', layoutSizingVertical: 'HUG', layoutGrow: 1,
      children: [
        text('Title', 'Cómo trabajamos', 744, 1540, 576, 44, { size: 36, weight: 700, lh: 44, sizingH: 'FILL' }),
        text('Steps', 'Brief y diseño en Figma\nImportación a WordPress en minutos\nTu equipo edita con Elementor', 744, 1604, 576, 84, { size: 18, color: '#333333', lh: 28, sizingH: 'FILL', lineTypes: ['UNORDERED', 'UNORDERED', 'UNORDERED'] }),
        text('Case link', 'Lee el caso completo', 744, 1708, 160, 24, { weight: 500, color: '#1455C8', underline: true, hug: true, link: 'https://example.com/caso' }),
        button('Button/Outline', 'Descargar guía', 744, 1752, 170, 48, { stroke: '#1455C8', color: '#1455C8', textW: 114, radius: 10 }),
      ],
    },
  ],
};

const divider = {
  id: '50:0', name: 'Divider', type: 'LINE', absoluteBoundingBox: box(PAD, 1976, 1200, 0), strokes: [solid('#E5E5DC')], strokeWeight: 1, fills: [],
};

// 5. Call to action with a brand gradient.
const cta = {
  id: '60:0', name: 'CTA', type: 'FRAME', absoluteBoundingBox: box(0, 1976, W, 288),
  fills: [{
    blendMode: 'NORMAL', type: 'GRADIENT_LINEAR',
    gradientHandlePositions: [{ x: 0, y: 0.5 }, { x: 1, y: 0.5 }, { x: 0, y: 1 }],
    gradientStops: [{ color: hex('#1455C8'), position: 0 }, { color: hex('#ADC2D8'), position: 0.6 }, { color: hex('#E9F13A'), position: 1 }],
  }],
  layoutMode: 'VERTICAL', itemSpacing: 24, counterAxisAlignItems: 'CENTER', paddingLeft: PAD, paddingRight: PAD, paddingTop: 80, paddingBottom: 80,
  layoutSizingHorizontal: 'FILL', layoutSizingVertical: 'HUG',
  children: [
    text('CTA title', '¿Tienes el diseño en Figma?', 440, 2056, 560, 48, { size: 40, weight: 700, color: '#FFFFFF', align: 'CENTER', hug: true, lh: 48 }),
    button('Button/White', 'Empezar ahora', 630, 2128, 180, 56, { fill: '#FFFFFF', color: '#1455C8', textW: 112, radius: 999 }),
  ],
};

// 6. Footer.
const footer = {
  id: '70:0', name: 'Footer', type: 'FRAME', absoluteBoundingBox: box(0, 2264, W, 84), fills: [solid('#111111')],
  layoutMode: 'HORIZONTAL', primaryAxisAlignItems: 'SPACE_BETWEEN', counterAxisAlignItems: 'CENTER', paddingLeft: PAD, paddingRight: PAD, paddingTop: 32, paddingBottom: 32,
  layoutSizingHorizontal: 'FILL', layoutSizingVertical: 'HUG',
  children: [
    text('Copyright', '© 2026 Estudio Demo', PAD, 2296, 160, 20, { size: 14, color: '#AAAAAA', hug: true }),
    text('Email', 'hola@estudio-demo.example', 1120, 2296, 200, 20, { size: 14, color: '#AAAAAA', hug: true, link: 'mailto:hola@estudio-demo.example' }),
  ],
};

const root = {
  id: '1:2', name: 'Landing Demo', type: 'FRAME', absoluteBoundingBox: box(0, 0, W, 2348), fills: [solid('#F7F7F0')],
  layoutMode: 'VERTICAL', itemSpacing: 0, counterAxisAlignItems: 'CENTER', primaryAxisSizingMode: 'AUTO', counterAxisSizingMode: 'FIXED',
  paddingLeft: 0, paddingRight: 0, paddingTop: 0, paddingBottom: 0, clipsContent: true, exportSettings: [],
  children: [nav, hero, services, split, divider, cta, footer],
};

const nodes = {
  name: 'Estudio Demo',
  lastModified: '2026-11-20T10:00:00Z',
  thumbnailUrl: '',
  version: '1234567890',
  role: 'owner',
  editorType: 'figma',
  nodes: { '1:2': { document: root, components: {}, componentSets: {}, schemaVersion: 0, styles: {} } },
};
const strip = ({ children, ...rest }) => rest;
const file = {
  name: 'Estudio Demo',
  lastModified: nodes.lastModified,
  version: nodes.version,
  document: {
    id: '0:0', name: 'Document', type: 'DOCUMENT',
    children: [{ id: '0:1', name: 'Página 1', type: 'CANVAS', children: [strip(root), { ...strip(root), id: '1:3', name: 'Landing Mobile' }] }],
  },
};
fs.writeFileSync(path.join(OUT, 'nodes.json'), JSON.stringify(nodes, null, 1));
fs.writeFileSync(path.join(OUT, 'file.json'), JSON.stringify(file, null, 1));

// ---------- PNG files ----------
const CRC = Array.from({ length: 256 }, (_, n) => {
  let c = n;
  for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
  return c >>> 0;
});
const crc32 = (buf) => {
  let c = 0xffffffff;
  for (const b of buf) c = CRC[(c ^ b) & 255] ^ (c >>> 8);
  return (c ^ 0xffffffff) >>> 0;
};
function chunk(type, data) {
  const len = Buffer.alloc(4);
  len.writeUInt32BE(data.length);
  const td = Buffer.concat([Buffer.from(type), data]);
  const crc = Buffer.alloc(4);
  crc.writeUInt32BE(crc32(td));
  return Buffer.concat([len, td, crc]);
}
function png(file, w, h, px) {
  const raw = Buffer.alloc((w * 4 + 1) * h);
  for (let y = 0; y < h; y++) {
    raw[y * (w * 4 + 1)] = 0;
    for (let x = 0; x < w; x++) {
      const [r, g, b, a = 255] = px(x, y);
      const o = y * (w * 4 + 1) + 1 + x * 4;
      raw[o] = r; raw[o + 1] = g; raw[o + 2] = b; raw[o + 3] = a;
    }
  }
  const ihdr = Buffer.alloc(13);
  ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4);
  ihdr[8] = 8; ihdr[9] = 6; ihdr[10] = 0; ihdr[11] = 0; ihdr[12] = 0;
  const out = Buffer.concat([
    Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]),
    chunk('IHDR', ihdr), chunk('IDAT', zlib.deflateSync(raw, { level: 9 })), chunk('IEND', Buffer.alloc(0)),
  ]);
  fs.writeFileSync(path.join(OUT, 'images', file), out);
}
const mix = (a, b, t) => Math.round(a + (b - a) * Math.max(0, Math.min(1, t)));
const blob = (x, y, cx, cy, r) => Math.max(0, 1 - Math.hypot(x - cx, y - cy) / r);

png('hero.png', 1440, 640, (x, y) => {
  const t = x / 1440;
  const glow = blob(x, y, 1100, 200, 520) * 0.9 + blob(x, y, 300, 600, 420) * 0.6;
  return [mix(20, 233, glow * 0.7 * t + 0.1), mix(85, 241, glow * 0.6), mix(200, 58, glow * t), 255];
});
png('team.png', 560, 420, (x, y) => {
  const g = blob(x, y, 180, 160, 260) + blob(x, y, 420, 300, 220) * 0.8;
  const desk = y > 300 ? 0.35 : 0;
  return [mix(173, 250, g) - desk * 60, mix(194, 220, g) - desk * 60, mix(216, 150, g) - desk * 80, 255];
});
png('logo.png', 280, 80, (x, y) => {
  if (Math.hypot(x - 40, y - 40) < 38) return [20, 85, 200, 255];
  if (x > 104 && x < 276 && y > 22 && y < 58 && (Math.floor((x - 104) / 22) % 2 === 0 || y > 46)) return [17, 17, 17, 255];
  return [0, 0, 0, 0];
});
[['#1455C8', 0], ['#E0A100', 1], ['#2E9E6A', 2]].forEach(([c, i]) => {
  const { r, g, b } = hex(c);
  png(`icon-${i + 1}.png`, 96, 96, (x, y) => {
    const inShape = i === 0 ? Math.hypot(x - 48, y - 48) < 36 : i === 1 ? x > 14 && x < 82 && y > 14 && y < 82 : y > 14 && y < 82 && Math.abs(x - 48) < (y - 14) / 2 + 2;
    return inShape ? [r * 255, g * 255, b * 255, 255] : [0, 0, 0, 0];
  });
});
console.log('Fixture written to', OUT);
