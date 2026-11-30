# CLAUDE.md

Guía para Claude Code en este repositorio. Quien te habla suele ser una diseñadora web que quiere pasar diseños de Figma a WordPress editables en Elementor. Habla en español, frases cortas, paso a paso, y di siempre qué tiene que pulsar ella en WordPress o en Figma.

## Qué es esto

- **PagePort** (`plugin/pageport`): plugin de WordPress con tres entradas.
  1. **Figma a Elementor nativo** (`includes/class-figma.php`, `includes/class-figma-converter.php`): lee un frame con la API REST de Figma y el token personal guardado en PagePort, Figma. Cada capa pasa a contenedor Flexbox o widget nativo (Heading, Text Editor, Button, Image, Divider).
  2. **Build estático en ZIP** (`pageport.php`): HTML, Vite o Next.js exportado. Cada `.html` es una página. "Convertir a Elementor" (`includes/class-elementor.php`) la parte en widgets "Sección PagePort" (`includes/class-section-widget.php`) con sus textos, imágenes y enlaces como campos (`includes/class-fields.php`).
  3. **Hacer editable** (`includes/class-editable-admin.php`): páginas o entradas que ya están en WordPress con HTML propio pasan a secciones PagePort en "modo tema" (`MODE_THEME`). Incluye secciones globales (`includes/class-globals.php`), "Nueva página con este diseño" y "Volver al original".
- **cli/**: `pack.mjs` (ZIP del plugin o de una web) y `deploy-hostinger.mjs` (instalación por la API de Hostinger).
- **figma-plugin/**: plugin de desarrollo de Figma que dibuja la landing y el blog de ejemplo con auto layout.
- **examples/**: webs en HTML para practicar la ruta del ZIP.

## Comandos

```bash
node cli/pack.mjs plugin/pageport --out pageport.zip --keep-root    # ZIP del plugin para subirlo a WordPress
node cli/pack.mjs examples/pengu-lab --out pengu-lab.zip            # ZIP de una web (si tiene package.json, hace el build antes)
node cli/deploy-hostinger.mjs --domain midominio.com                # Instala o actualiza el plugin por la API de Hostinger
bash tests/serve.sh 8.3 latest 9620                                 # WordPress de prueba con Elementor en http://127.0.0.1:9620
node tests/figma-test.mjs http://127.0.0.1:9620                     # 59 comprobaciones de la importación desde Figma (API simulada)
```

`deploy-hostinger.mjs` lee el token de la variable `HOSTINGER_API_TOKEN`. Si no está, pide a la usuaria que la defina ella en PowerShell (`$env:HOSTINGER_API_TOKEN = "..."`) y que abra Claude Code en esa misma ventana. El token se crea en hpanel.hostinger.com/api.

## Cómo ayudar en cada ruta

1. **Figma directo.**
   - **Antes de importar:** revisa con ella que el diseño cumple lo de `docs/estilo-diseno-web.md`, sección 5 (auto layout, nombres "Button" y "Badge", hipervínculos, Google Fonts).
   - **Importar:** ella pega el enlace del frame en PagePort, Figma.
2. **Figma, IA y HTML.**
   - **Conectar Figma:** con el MCP de Figma (`claude plugin install figma@claude-plugins-official`).
   - **Leer:** `get_metadata` primero, después `get_design_context` solo de la sección que toque.
   - **Escribir:** HTML y CSS planos con variables en `:root`, sin React ni Tailwind. Una carpeta por web.
   - **Subir:** se empaqueta con `pack.mjs`, se sube en PagePort y se pulsa "Convertir a Elementor".
3. **Hacer editable:** PagePort, Hacer editable, marcar páginas, "Hacer editables las marcadas".

Para comprobar el resultado, compara capturas de la página antes y después (escritorio de 1440 px y móvil de 390 px). Una página convertida tiene que verse igual.

## Reglas

- **Nunca** pidas, escribas, imprimas ni guardes en archivos un token de Figma o de Hostinger.
  - **Token de Figma:** ella lo pega en PagePort, Figma, donde se guarda cifrado.
  - **Token de Hostinger:** va en una variable de entorno.
- **Cupo de Figma gratis:** 20 lecturas de archivo al mes por la API y 20 llamadas al mes del MCP. Antes de importar o de pedir contexto a Figma, avisa de que gasta cupo y pide solo lo necesario.
- **El plugin tiene que seguir funcionando en PHP 7.4:** sin `match`, `?->`, `str_contains` ni funciones flecha. Los textos de la interfaz van en español y con el text domain `vibe2wp`.
- **Para visitantes, sin Elementor:** en páginas que solo tienen secciones PagePort, el visitante no carga CSS ni JS de Elementor y recibe el HTML original de cada sección (`unwrap_pure_content`). No rompas eso.
- **Antes de dar por bueno un cambio en el plugin:** pasa `tests/figma-test.mjs` y revisa una página convertida en el editor de Elementor (clic en un texto, escribir, publicar).
- **Nada inventado en los ejemplos:** ni cifras ni testimonios.

## Problemas conocidos

- **Aviso falso al abrir:** Elementor marca "cambios sin guardar" nada más abrir una página convertida. Salir sin guardar no rompe nada.
- **Listados estáticos:** las últimas entradas del blog no se actualizan solas en una página convertida. Hace falta un widget de lista de Elementor.
- **Lo que no pasa de Figma:**
  - El grid de Figma llega convertido por posición, no como grid de Elementor.
  - Rotaciones, desenfoques y modos de fusión se ignoran.
  - Los iconos dentro de botones no se importan.
- **Fuentes:** las que no son de Google Fonts hay que subirlas en Elementor, Fuentes personalizadas.

Manual completo del plugin: `docs/manual-pageport.md`.
