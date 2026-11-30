# figma-to-wordpress-ai

Turn Figma designs into editable WordPress pages with Claude Code and the PagePort plugin.

Material de la mentoría "De Figma a WordPress con IA" (30/11/2026). Todo está pensado para hacerlo desde **Claude Code**: abre esta carpeta con Claude Code y pídele lo que necesites; `CLAUDE.md` le explica cómo funciona el repositorio.

## Qué hay aquí

| Carpeta | Qué es |
|---|---|
| `plugin/pageport` | **PagePort**, el plugin de WordPress: importa diseños de Figma, webs en HTML (ZIP) y hace editables en Elementor las páginas ya publicadas |
| `cli/pack.mjs` | Crea el ZIP del plugin o de una web hecha en HTML |
| `cli/deploy-hostinger.mjs` | Instala o actualiza el plugin en una web de Hostinger por su API |
| `figma-plugin` | Plugin de Figma de ejemplo: dibuja una landing y un blog con auto layout, listos para importar |
| `examples/pengu-lab` | La landing y el blog de la clase, en HTML (ruta 2) |
| `examples/demo-agencia` | Otra web de ejemplo para practicar la importación en ZIP |
| `docs` | Guía paso a paso (Word), guía de estilo de diseño, lista de preparación y manual completo del plugin |
| `tests` | Pruebas automáticas con WordPress Playground y la API de Figma simulada |

## Solo quiero el plugin

Descarga **[pageport-1.3.0.zip](https://github.com/christian259200/figma-to-wordpress-ai/releases/latest)** (en Releases) y súbelo en WordPress: Plugins, Añadir nuevo plugin, Subir plugin.

No uses el botón verde "Code, Download ZIP" para instalarlo: ese ZIP trae todo el proyecto y WordPress responde "No se encontraron plugins".

## Empezar (10 minutos)

```bash
git clone https://github.com/christian259200/figma-to-wordpress-ai.git
cd figma-to-wordpress-ai
claude
```

Después, en Claude Code:

1. "Crea el ZIP del plugin" y súbelo en WordPress: Plugins, Añadir nuevo plugin, Subir plugin.
   O, si tu web está en Hostinger: "Instala PagePort en midominio.com con la API de Hostinger" (necesita la variable `HOSTINGER_API_TOKEN`; mira la guía).
2. En WordPress: PagePort, Figma, pega tu token personal de Figma y guárdalo.
3. En Figma, clic derecho en un frame, Copy link to selection, y pégalo en PagePort, Figma.

La guía completa, con lo que hay que pulsar en cada pantalla, está en [`docs/Guia-PagePort-Figma-WordPress.docx`](docs/Guia-PagePort-Figma-WordPress.docx).

## Las tres rutas

| Ruta | Cuándo | Resultado en Elementor |
|---|---|---|
| **1. Figma directo** (PagePort, Figma) | Diseños con auto layout | Widgets nativos: todo editable, también estilo y estructura |
| **2. Figma, Claude Code y HTML** (ZIP, Convertir a Elementor) | Diseños complejos | Diseño idéntico; se editan textos, imágenes y enlaces |
| **3. Hacer editable** (PagePort, Hacer editable) | Webs que ya están en WordPress | El mismo diseño, editable bloque a bloque |

## Requisitos

- WordPress 6.8 o superior, PHP 7.4 o superior, Elementor (la versión gratis basta).
- Node.js LTS para `cli/`.
- Figma gratis sirve. Límites del plan gratis (comprobados el 30/11/2026): 20 lecturas de archivo al mes por la API (cada importación gasta 2) y 20 llamadas al mes del MCP de Figma.

## Seguridad

- Los tokens (Figma, Hostinger) nunca van en archivos del repositorio ni en el chat: variables de entorno o el campo cifrado de PagePort.
- `.gitignore` ya excluye `.env`, claves y ZIPs.

## Licencia

PagePort se distribuye bajo GPL-2.0-or-later, como WordPress. Autor: Christian Monge.
