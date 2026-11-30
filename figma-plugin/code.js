// Builds the "Landing" and "Blog post" frames used to try PagePort (Figma to editable Elementor pages).
// Run it in any Figma design file (Plugins, Development, Import plugin from manifest). It replaces only the frames it creates.

const SITE = 'https://example.com';

async function main() {
  for (const n of [...figma.currentPage.children]) {
    if (['Landing', 'Blog post', 'Componentes'].includes(n.name)) n.remove();
  }

  const fonts = await figma.listAvailableFontsAsync();
  const has = (fam, st) => fonts.some(f => f.fontName.family === fam && f.fontName.style === st);
  const pick = (fams, styles) => { for (const fam of fams) for (const s of styles) if (has(fam, s)) return { family: fam, style: s }; return null; };
  const SANS = ['DM Sans', 'Inter'];
  const REG = pick(SANS, ['Regular']);
  const MED = pick(SANS, ['Medium', 'Regular']);
  const SEMI = pick(SANS, ['SemiBold', 'Semi Bold', 'Bold']);
  const SERIF = pick(['DM Serif Display', 'Playfair Display'], ['Regular']) || pick(SANS, ['Bold']);
  await Promise.all([REG, MED, SEMI, SERIF].map(f => figma.loadFontAsync(f)));

  const hex = h => ({ r: parseInt(h.slice(1, 3), 16) / 255, g: parseInt(h.slice(3, 5), 16) / 255, b: parseInt(h.slice(5, 7), 16) / 255 });
  const solid = (h, o) => o == null ? { type: 'SOLID', color: hex(h) } : { type: 'SOLID', color: hex(h), opacity: o };
  const C = { bg: '#F6F3EC', ink: '#0E1B2C', ink2: '#4A5568', blue: '#1F4FD8', lime: '#D7F25A', white: '#FFFFFF', line: '#E3DED2' };
  const EXPORT = [{ format: 'PNG', constraint: { type: 'SCALE', value: 2 } }];

  function AL(parent, dir, props) {
    const f = figma.createFrame();
    f.layoutMode = dir;
    f.primaryAxisSizingMode = 'AUTO';
    f.counterAxisSizingMode = 'AUTO';
    f.fills = [];
    for (const k of Object.keys(props || {})) f[k] = props[k];
    if (parent) parent.appendChild(f);
    return f;
  }
  function T(parent, chars, o) {
    o = o || {};
    const t = figma.createText();
    t.fontName = o.font || REG;
    t.characters = chars;
    t.fontSize = o.size || 17;
    t.fills = [solid(o.color || C.ink)];
    if (o.lh) t.lineHeight = { unit: 'PERCENT', value: o.lh };
    if (o.ls != null) t.letterSpacing = { unit: 'PERCENT', value: o.ls };
    if (o.upper) t.textCase = 'UPPER';
    if (o.align) t.textAlignHorizontal = o.align;
    if (o.name) t.name = o.name;
    parent.appendChild(t);
    if (o.width === 'fill') { t.textAutoResize = 'HEIGHT'; t.layoutSizingHorizontal = 'FILL'; }
    else if (o.width) { t.resize(o.width, t.height); t.textAutoResize = 'HEIGHT'; }
    return t;
  }
  function Btn(parent, label, kind, href) {
    const b = AL(parent, 'HORIZONTAL', { name: 'Button', paddingLeft: 26, paddingRight: 26, paddingTop: 15, paddingBottom: 15, cornerRadius: 999, primaryAxisAlignItems: 'CENTER', counterAxisAlignItems: 'CENTER' });
    if (kind === 'primary') b.fills = [solid(C.blue)];
    else if (kind === 'lime') b.fills = [solid(C.lime)];
    else { b.strokes = [solid(C.ink)]; b.strokeWeight = 1.5; }
    const t = T(b, label, { font: SEMI, size: 16, color: kind === 'primary' ? C.white : C.ink, name: 'Label' });
    if (href) t.hyperlink = { type: 'URL', value: href.startsWith('http') ? href : SITE + href };
    return b;
  }
  function Section(parent, name, o) {
    o = o || {};
    const s = AL(parent, 'VERTICAL', { name, paddingLeft: 120, paddingRight: 120, paddingTop: o.pt == null ? 96 : o.pt, paddingBottom: o.pb == null ? 96 : o.pb, itemSpacing: o.gap || 40 });
    s.layoutSizingHorizontal = 'FILL';
    if (o.fill) s.fills = [solid(o.fill)];
    return s;
  }
  const svg = d => `<svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="${d}" stroke="#0E1B2C" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>`;
  const ICONS = [
    ['Captación', svg('M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z')],
    ['Agenda', svg('M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z')],
    ['Seguimiento', svg('M3 12a9 9 0 1 0 3-6.7L3 8M3 3v5h5M12 7v5l3 2')]
  ];

  const comps = AL(null, 'HORIZONTAL', { name: 'Componentes', itemSpacing: 40, paddingLeft: 40, paddingRight: 40, paddingTop: 40, paddingBottom: 40 });
  comps.fills = [solid('#FFFFFF')];
  comps.x = 3200; comps.y = 0;
  const iconComps = ICONS.map(([name, s]) => {
    const c = figma.createComponent();
    c.name = 'Icon/' + name;
    c.layoutMode = 'HORIZONTAL'; c.primaryAxisAlignItems = 'CENTER'; c.counterAxisAlignItems = 'CENTER';
    c.primaryAxisSizingMode = 'FIXED'; c.counterAxisSizingMode = 'FIXED';
    c.resize(52, 52); c.cornerRadius = 999; c.fills = [solid(C.lime)];
    const v = figma.createNodeFromSvg(s); v.name = 'icon'; v.resize(24, 24); c.appendChild(v);
    c.exportSettings = EXPORT;
    comps.appendChild(c);
    return c;
  });
  const card = figma.createComponent();
  card.name = 'Service card';
  card.layoutMode = 'VERTICAL'; card.primaryAxisSizingMode = 'AUTO'; card.counterAxisSizingMode = 'FIXED';
  card.resize(380, 100);
  card.itemSpacing = 18; card.paddingLeft = card.paddingRight = card.paddingTop = card.paddingBottom = 32;
  card.cornerRadius = 20; card.fills = [solid(C.white)]; card.strokes = [solid(C.line)]; card.strokeWeight = 1;
  comps.appendChild(card);
  const cardIcon = iconComps[0].createInstance(); cardIcon.name = 'Icon'; cardIcon.exportSettings = EXPORT; card.appendChild(cardIcon);
  T(card, 'Título del servicio', { font: SEMI, size: 22, name: 'Title', width: 'fill' });
  T(card, 'Descripción breve del servicio en dos líneas.', { size: 17, color: C.ink2, lh: 150, name: 'Text', width: 'fill' });

  const step = figma.createComponent();
  step.name = 'Step';
  step.layoutMode = 'VERTICAL'; step.primaryAxisSizingMode = 'AUTO'; step.counterAxisSizingMode = 'FIXED';
  step.resize(380, 100);
  step.itemSpacing = 12; step.paddingTop = 28; step.fills = []; step.strokes = [solid(C.ink)];
  step.strokeTopWeight = 2; step.strokeBottomWeight = 0; step.strokeLeftWeight = 0; step.strokeRightWeight = 0;
  comps.appendChild(step);
  T(step, '01', { font: SERIF, size: 44, color: C.blue, name: 'Number' });
  T(step, 'Paso', { font: SEMI, size: 22, name: 'Title', width: 'fill' });
  T(step, 'Qué pasa en este paso.', { size: 17, color: C.ink2, lh: 150, name: 'Text', width: 'fill' });

  const setText = (inst, name, chars) => { const n = inst.findOne(x => x.type === 'TEXT' && x.name === name); if (n) n.characters = chars; };

  function Nav(parent) {
    const nav = Section(parent, 'Header', { pt: 28, pb: 28 });
    nav.layoutMode = 'HORIZONTAL'; nav.primaryAxisAlignItems = 'SPACE_BETWEEN'; nav.counterAxisAlignItems = 'CENTER'; nav.layoutSizingHorizontal = 'FILL'; nav.layoutSizingVertical = 'HUG';
    const logo = AL(nav, 'HORIZONTAL', { name: 'Logo', itemSpacing: 10, counterAxisAlignItems: 'CENTER' });
    const dot = figma.createEllipse(); dot.resize(14, 14); dot.fills = [solid(C.blue)]; dot.name = 'Dot'; logo.appendChild(dot);
    T(logo, 'Pengu Lab', { font: SEMI, size: 20 });
    const links = AL(nav, 'HORIZONTAL', { name: 'Menu', itemSpacing: 36, counterAxisAlignItems: 'CENTER' });
    for (const [l, h] of [['Servicios', '/#servicios'], ['Cómo trabajamos', '/#proceso'], ['Blog', '/como-responder-consulta-5-minutos/']]) {
      const t = T(links, l, { font: MED, size: 16, color: C.ink2 }); t.hyperlink = { type: 'URL', value: SITE + h };
    }
    Btn(links, 'Reservar llamada', 'primary', '/#contacto');
  }
  function Footer(parent) {
    const f = Section(parent, 'Footer', { pt: 40, pb: 40, fill: C.ink });
    f.layoutMode = 'HORIZONTAL'; f.primaryAxisAlignItems = 'SPACE_BETWEEN'; f.counterAxisAlignItems = 'CENTER'; f.layoutSizingHorizontal = 'FILL'; f.layoutSizingVertical = 'HUG';
    T(f, '© 2026 Pengu Lab. Página de prueba de PagePort.', { size: 15, color: '#AEB7C6' });
    T(f, 'hola@pengulab.test', { size: 15, color: '#AEB7C6' });
  }
  function Page(name, x) {
    const p = AL(null, 'VERTICAL', { name });
    p.resize(1440, 100); p.primaryAxisSizingMode = 'AUTO'; p.counterAxisSizingMode = 'FIXED';
    p.fills = [solid(C.bg)]; p.x = x; p.y = 0;
    return p;
  }

  const landing = Page('Landing', 0);
  Nav(landing);
  const hero = Section(landing, 'Hero', { pt: 64, pb: 104 });
  hero.layoutMode = 'HORIZONTAL'; hero.itemSpacing = 72; hero.counterAxisAlignItems = 'CENTER'; hero.layoutSizingHorizontal = 'FILL'; hero.layoutSizingVertical = 'HUG';
  const heroText = AL(hero, 'VERTICAL', { name: 'Hero text', itemSpacing: 28 });
  heroText.layoutSizingHorizontal = 'FILL';
  const badge = AL(heroText, 'HORIZONTAL', { name: 'Badge', paddingLeft: 14, paddingRight: 14, paddingTop: 8, paddingBottom: 8, cornerRadius: 999 });
  badge.fills = [solid(C.lime)];
  T(badge, 'Automatización con IA para despachos', { font: SEMI, size: 13, ls: 6, upper: true });
  T(heroText, 'Tu despacho responde en minutos, también a las 11 de la noche.', { font: SERIF, size: 68, lh: 104, ls: -1, name: 'Title', width: 'fill' });
  T(heroText, 'Un asistente que atiende cada consulta nueva, la clasifica por área y te la deja en la agenda. Tú solo entras cuando hay un cliente de verdad.', { size: 20, color: C.ink2, lh: 155, width: 520 });
  const ctas = AL(heroText, 'HORIZONTAL', { name: 'Buttons', itemSpacing: 14 });
  Btn(ctas, 'Reservar llamada', 'primary', '/#contacto');
  Btn(ctas, 'Ver cómo funciona', 'outline', '/#proceso');
  const inbox = AL(hero, 'VERTICAL', { name: 'Inbox', itemSpacing: 14, paddingLeft: 28, paddingRight: 28, paddingTop: 28, paddingBottom: 28, cornerRadius: 28 });
  inbox.fills = [solid(C.ink)];
  inbox.counterAxisSizingMode = 'FIXED'; inbox.resize(500, inbox.height);
  T(inbox, 'Bandeja de hoy', { font: SEMI, size: 15, color: '#AEB7C6', ls: 4, upper: true });
  for (const [who, what, when] of [
    ['Laura G.', 'Despido sin preaviso, pide cita esta semana.', 'Respondido en 2 min'],
    ['Marcos R.', 'Herencia con tres hermanos, quiere presupuesto.', 'Cita el jueves a las 10:00'],
    ['Ana P.', 'Accidente de tráfico, consulta a las 23:14.', 'Respondido en 1 min']
  ]) {
    const m = AL(inbox, 'VERTICAL', { name: 'Message', itemSpacing: 6, paddingLeft: 20, paddingRight: 20, paddingTop: 18, paddingBottom: 18, cornerRadius: 16 });
    m.fills = [solid('#FFFFFF', 0.08)]; m.layoutSizingHorizontal = 'FILL';
    T(m, who, { font: SEMI, size: 17, color: C.white });
    T(m, what, { size: 16, color: '#D5DBE5', lh: 145, width: 'fill' });
    const tag = AL(m, 'HORIZONTAL', { name: 'Tag', paddingLeft: 10, paddingRight: 10, paddingTop: 4, paddingBottom: 4, cornerRadius: 999 });
    tag.fills = [solid(C.lime)];
    T(tag, when, { font: MED, size: 13 });
  }

  const serv = Section(landing, 'Servicios', { gap: 48 });
  const sh = AL(serv, 'VERTICAL', { name: 'Section header', itemSpacing: 16 });
  T(sh, 'Qué automatizamos', { font: SERIF, size: 48, lh: 110, name: 'Title' });
  T(sh, 'Tres flujos que quitan horas de teléfono y correo a cualquier despacho pequeño.', { size: 19, color: C.ink2, lh: 155, width: 640 });
  const cards = AL(serv, 'HORIZONTAL', { name: 'Cards', itemSpacing: 24 });
  cards.layoutSizingHorizontal = 'FILL';
  [['Captación', 'Responde al momento en la web, WhatsApp y correo, y separa consultas serias de curiosos.'],
   ['Agenda', 'Propone hueco, confirma la cita y manda recordatorio el día antes, sin llamadas.'],
   ['Seguimiento', 'Escribe a quien pidió presupuesto y no contestó, a los 2 y a los 7 días.']].forEach(([t, d], i) => {
    const inst = card.createInstance();
    cards.appendChild(inst); inst.layoutSizingHorizontal = 'FILL';
    setText(inst, 'Title', t); setText(inst, 'Text', d);
    const ic = inst.findOne(x => x.type === 'INSTANCE' && x.name === 'Icon');
    if (ic && i > 0) ic.swapComponent(iconComps[i]);
  });

  const proc = Section(landing, 'Proceso', { gap: 48, fill: C.white });
  T(proc, 'Cómo trabajamos', { font: SERIF, size: 48, lh: 110, name: 'Title' });
  const steps = AL(proc, 'HORIZONTAL', { name: 'Steps', itemSpacing: 32 });
  steps.layoutSizingHorizontal = 'FILL';
  [['01', 'Llamada de 30 minutos', 'Vemos cómo te llegan hoy las consultas y dónde se pierden.'],
   ['02', 'Primer flujo en 2 a 3 semanas', 'Lo montamos con tus textos, tus áreas y tu agenda.'],
   ['03', 'Revisión al mes', 'Miramos qué consultas entraron y qué ajustar.']].forEach(([n, t, d]) => {
    const inst = step.createInstance();
    steps.appendChild(inst); inst.layoutSizingHorizontal = 'FILL';
    setText(inst, 'Number', n); setText(inst, 'Title', t); setText(inst, 'Text', d);
  });

  const cta = Section(landing, 'CTA', { fill: C.blue, gap: 24 });
  cta.counterAxisAlignItems = 'CENTER';
  T(cta, '¿Cuántas consultas se te escaparon este mes?', { font: SERIF, size: 52, lh: 108, color: C.white, align: 'CENTER', width: 820, name: 'Title' });
  T(cta, 'En 30 minutos te decimos qué automatizar primero. Sin compromiso.', { size: 20, color: '#DCE5FF', align: 'CENTER', width: 640 });
  Btn(cta, 'Reservar llamada', 'lime', '/#contacto');
  Footer(landing);

  const blog = Page('Blog post', 1600);
  Nav(blog);
  const head = Section(blog, 'Article header', { pt: 56, pb: 40, gap: 22 });
  head.counterAxisAlignItems = 'CENTER';
  const cat = AL(head, 'HORIZONTAL', { name: 'Badge', paddingLeft: 14, paddingRight: 14, paddingTop: 8, paddingBottom: 8, cornerRadius: 999 });
  cat.fills = [solid(C.lime)];
  T(cat, 'Automatización', { font: SEMI, size: 13, ls: 6, upper: true });
  T(head, 'Cómo responder a una consulta en 5 minutos sin vivir pegado al móvil', { font: SERIF, size: 56, lh: 108, align: 'CENTER', width: 860, name: 'Title' });
  T(head, 'Christian Monge · 30 nov 2026 · 4 min de lectura', { font: MED, size: 15, color: C.ink2, align: 'CENTER' });
  const body = Section(blog, 'Article body', { pt: 24, pb: 96, gap: 24 });
  body.counterAxisAlignItems = 'CENTER';
  const col = AL(body, 'VERTICAL', { name: 'Content', itemSpacing: 22 });
  col.counterAxisSizingMode = 'FIXED'; col.resize(720, col.height);
  const P = txt => T(col, txt, { size: 19, lh: 165, width: 'fill' });
  const H2 = txt => T(col, txt, { font: SERIF, size: 34, lh: 115, width: 'fill' });
  P('Quien escribe a un despacho a las once de la noche no está mirando una sola web. Está mirando tres. El primero que contesta con algo útil suele quedarse la cita.');
  P('La buena noticia: no hace falta contratar a nadie para contestar rápido. Hace falta decidir qué se responde solo, qué se agenda solo y qué te llega a ti.');
  H2('Qué puede responder un asistente sin ti');
  const list = T(col, 'Confirmar que la consulta ha llegado y cuándo la verás.\nPreguntar el área (laboral, familia, tráfico) y lo urgente que es.\nOfrecer dos huecos de tu agenda para una primera llamada.', { size: 19, lh: 165, width: 'fill', name: 'List' });
  list.setRangeListOptions(0, list.characters.length, { type: 'UNORDERED' });
  H2('Qué tiene que llegarte a ti');
  P('Todo lo que pida opinión jurídica. El asistente no aconseja: recoge datos, ordena y te deja la ficha lista para que tu primera llamada vaya al grano.');
  const quote = AL(col, 'HORIZONTAL', { name: 'Quote', itemSpacing: 20 });
  quote.layoutSizingHorizontal = 'FILL';
  const bar = figma.createRectangle(); bar.name = 'Bar'; bar.resize(4, 40); bar.fills = [solid(C.blue)]; quote.appendChild(bar); bar.layoutSizingVertical = 'FILL';
  T(quote, 'Contestar rápido no es contestar todo. Es que nadie se quede sin respuesta.', { font: SERIF, size: 26, lh: 130, width: 'fill' });
  H2('Por dónde empezar esta semana');
  P('Elige un solo canal, el que más consultas te trae, y automatiza solo la primera respuesta. En dos semanas sabrás cuántas consultas entraban fuera de horario.');
  const box = AL(col, 'VERTICAL', { name: 'CTA box', itemSpacing: 16, paddingLeft: 32, paddingRight: 32, paddingTop: 32, paddingBottom: 32, cornerRadius: 20 });
  box.fills = [solid(C.lime)]; box.layoutSizingHorizontal = 'FILL';
  T(box, '¿Lo montamos en tu despacho?', { font: SEMI, size: 24, width: 'fill' });
  T(box, 'Llamada de 30 minutos para ver tu caso.', { size: 18, color: C.ink, width: 'fill' });
  Btn(box, 'Reservar llamada', 'primary', '/#contacto');
  Footer(blog);

  figma.viewport.scrollAndZoomIntoView([landing, blog]);
  figma.notify('Listo: frames "Landing" y "Blog post". Clic derecho en uno, Copy link to selection, y pégalo en PagePort.');
}

main().then(() => figma.closePlugin()).catch(e => figma.closePlugin('Error: ' + e.message));
