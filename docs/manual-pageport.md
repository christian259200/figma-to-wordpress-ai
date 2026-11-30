# PagePort

Plugin de WordPress que lleva diseños hechos fuera de WordPress a páginas reales, sin rehacerlos a mano.

Dos formas de entrada:

| Entrada | Resultado |
|---|---|
| **Diseño de Figma** (enlace a un archivo o a un frame) | Página de Elementor con contenedores, títulos, textos, imágenes y botones nativos, editables desde el panel de Elementor |
| **Build estático** en ZIP (HTML, Vite, React, Next.js, plantillas hechas con IA) | Una página de WordPress por cada `.html`, con el diseño intacto, editable en modo visual, en Elementor o en HTML |

![Página importada desde Figma, vista en escritorio](docs/figma-import-desktop.png)

## Requisitos

- WordPress 6.8 o superior, PHP 7.4 o superior.
- Elementor con contenedores Flexbox activos (vienen activos por defecto) para la importación desde Figma. Probado con Elementor 4.4.2.
- Un usuario administrador (permisos `manage_options` y `unfiltered_html`).

## Instalación

1. Genera el ZIP del plugin (5 segundos):

   ```bash
   node cli/pack.mjs plugin/pageport --out pageport.zip --keep-root
   ```

2. En WordPress: Plugins, Añadir nuevo, Subir plugin, `pageport.zip`, Activar.
3. Aparece el menú **PagePort** con tres pantallas: **PagePort** (ZIP), **Figma** y **Hacer editable**.

### Instalar con la API de Hostinger (sin entrar en WordPress)

Si la web está en Hostinger, el plugin se sube y se activa con un comando:

```powershell
$env:HOSTINGER_API_TOKEN = "tu-token"   # hPanel, hpanel.hostinger.com/api, Generate new token
node cli/deploy-hostinger.mjs --domain tudominio.com
```

Sube los archivos de `plugin/pageport` por la API de archivos de Hostinger y pide la instalación, que mueve la carpeta a `wp-content/plugins/pageport` y activa el plugin. Si ya estaba instalado, lo actualiza. El token no se imprime ni se guarda; bórralo de hPanel al terminar si era de un solo uso.

## Importar desde Figma

### 1. Crea un token personal en Figma (2 minutos)

En Figma: menú de tu cuenta, **Settings**, **Security**, **Personal access tokens**, **Generate new token**. Dale el permiso **File content: read** (lectura de archivos). Si además le das **Current user: read**, el plugin te dirá con qué cuenta está conectado.

### 2. Guárdalo en WordPress (1 minuto)

PagePort, Figma, pega el token en **Token personal** y pulsa **Guardar token**.

- Se guarda cifrado (AES-256-GCM con las claves de `wp-config.php`) y fuera del autoload.
- Solo lo usa el servidor, en la cabecera `X-Figma-Token` de las llamadas a `api.figma.com`. Nunca se envía al navegador ni al almacenamiento de imágenes de Figma.
- La pantalla no lo vuelve a mostrar: solo dice "token guardado". Para cambiarlo, pega otro; para quitarlo, **Borrar token**.
- Alternativa para agencias: define `PAGEPORT_FIGMA_TOKEN` en `wp-config.php` y el campo desaparece.
- Al desinstalar el plugin se borra el token.

### 3. Importa el diseño (1 minuto por página)

1. En Figma, clic derecho en el frame de la página, **Copy link to selection**. Sirve también el enlace del archivo: se importa su primer frame.
2. En PagePort, Figma: pega el enlace, elige título, plantilla y estado, y pulsa **Importar desde Figma**.
3. Abre la página con **Editar con Elementor**.

Cada sección del frame es un contenedor de primer nivel y el panel Estructura de Elementor muestra los nombres de capa de Figma.

![Página importada abierta en Elementor: el título es un widget Heading nativo](docs/figma-import-elementor.png)

**Volver a importar** (en la lista de páginas importadas) sustituye el contenido de Elementor por el diseño actual de Figma. Las imágenes ya descargadas se reutilizan. Los cambios hechos en Elementor se pierden, por eso pide confirmación.

### Qué se convierte en qué

| En Figma | En Elementor |
|---|---|
| Frame con auto layout (horizontal o vertical) | Contenedor Flexbox con su dirección, hueco, padding, alineación y wrap |
| Frame o grupo sin auto layout | Contenedor; las capas se ordenan en filas y columnas según su posición |
| Sección a ancho completo con márgenes laterales iguales | Contenedor "Boxed" con el ancho de contenido del diseño |
| Rectángulo con imagen que cubre el frame | Imagen de fondo del contenedor (con la capa de color de encima como overlay) |
| Relleno sólido o degradado lineal y radial | Fondo clásico o degradado |
| Radio, borde y sombra | Radio, borde y sombra del contenedor, la imagen o el botón |
| Texto de 20 px o más, o texto corto en negrita | Widget **Heading** (el más grande de la página es `h1`; luego `h2`, `h3`, `h4`) |
| Resto de textos | Widget **Text Editor** con párrafos, listas, negritas, cursivas, colores y enlaces |
| Frame con un solo texto y relleno o borde, o capa llamada "Button", "Btn", "CTA" o "Botón" | Widget **Button** con texto, enlace, colores, borde, radio y padding |
| Rectángulo o elipse con imagen | Widget **Image** desde la mediateca |
| Vectores, iconos, logos y capas marcadas para exportar | Widget **Image** con un PNG a 2x renderizado por Figma |
| Línea o rectángulo de 3 px de alto o menos | Widget **Divider** |
| Capa con "Absolute position" | Elemento con posición absoluta, anclado a la esquina más cercana |
| Capas ocultas | No se importan |

Tipografía: familia, tamaño, peso, interlineado, espaciado, mayúsculas, cursiva y subrayado. Las fuentes de Google se cargan solas desde Elementor.

Adaptación a pantallas: los anchos de las filas van en porcentaje, las filas anchas pasan a columna en móvil, los títulos grandes bajan de tamaño en tablet y móvil y los paddings grandes se reducen.

### Cómo preparar el diseño para que salga mejor

- Usa auto layout en las secciones y en los grupos de elementos. Es lo que más se nota.
- Llama "Button" (o "CTA", "Botón") a los botones que no tengan relleno o borde.
- Pon el enlace a los textos y botones con la opción de hipervínculo de Figma; si no hay, el botón queda con `#`.
- Marca para exportar los iconos o ilustraciones complejas: se importan como imagen.
- Llama "Badge", "Tag" o "Etiqueta" a las etiquetas que parecen botones y no lo son.

### Límites conocidos

- Las imágenes se copian a la mediateca: hasta 120 por importación.
- El grid layout de Figma se convierte por la posición de las capas, no como grid de Elementor. Rotaciones, desenfoques y modos de fusión se ignoran.
- Los iconos dentro de botones no se importan; el botón conserva texto y estilo.
- Componentes y variantes se importan como contenedores normales, sin enlace al componente.
- Fuentes que no están en Google Fonts (por ejemplo, Switzer) necesitan cargarse en Elementor, Fuentes personalizadas.

## Importar un build estático (ZIP)

Para páginas hechas con IA (v0, Lovable, Bolt), HTML a mano, Vite o Next.js.

```bash
node cli/pack.mjs "C:/ruta/al/proyecto" --out landing-cliente.zip
```

Detecta `package.json`, ejecuta `npm run build` y empaqueta `out/`, `dist/` o `build/`. Si es HTML plano, empaqueta la carpeta tal cual. Con `--no-build` usa el build que ya exista.

En WordPress: PagePort, subir el ZIP, nombre, Importar. `index.html` pasa a ser la página `/nombre/` y el resto cuelgan de ella. Marca "Crear todas las páginas en la raíz" si es una web completa. Reimportar con el mismo nombre actualiza los archivos y conserva páginas y URLs.

| Proyecto | Qué hace falta |
|---|---|
| HTML + CSS + JS | Nada |
| Vite, CRA, Astro | Nada. Con React Router usa `HashRouter` o una ruta por archivo |
| Next.js | En `next.config`: `output: 'export'` e `images: { unoptimized: true }` |

No se pueden pasar rutas API, server actions, middleware ni SSR dinámico: WordPress sirve archivos estáticos.

Tres formas de editar lo importado:

| Modo | Para quién | Qué permite |
|---|---|---|
| **Editar visual** | Cualquier editor | Clic en un texto para cambiarlo, clic en una imagen para subir otra, cambiar enlaces |
| **Convertir a Elementor** | Clientes que usan Elementor | Cada sección es un widget "Sección PagePort" con sus textos, imágenes y enlaces en el panel. "Volver al diseño original" lo deshace |
| **Editar HTML** | Desarrolladores | Código completo |

Seguridad del ZIP: solo se extraen tipos de archivo web (`.php` y similares se descartan) y se rechazan rutas fuera de la carpeta de destino.

## Hacer editable una web que ya está en WordPress

Para webs hechas con IA o con código que ya son páginas y entradas de WordPress (un tema a medida, un generador, un import), pero que el cliente no puede tocar sin romper el diseño.

1. PagePort, **Hacer editable**. La lista muestra cada página con su estado: diseño fijo, editable en Elementor, hecha con Elementor o vacía.
2. Marca las páginas (o entradas) y pulsa **Hacer editables las marcadas**, o **Hacer editable** en una sola fila.
3. Ábrelas con **Editar con Elementor**.

Qué ve el cliente en Elementor:

- Cada sección del diseño es un widget **Sección PagePort** con el nombre de la sección en el panel Estructura.
- Clic en un texto del lienzo para cambiarlo ahí mismo. En el panel, cada campo lleva su papel: Título, Botón, Entradilla, Pregunta, Imagen, Enlace.
- El cuerpo de los artículos se edita como texto enriquecido (negritas, listas, enlaces), por tramos, sin tocar tarjetas ni componentes que haya en medio.
- **Nueva página con este diseño** crea un borrador con la misma maqueta para escribir otra entrada o servicio.
- **Volver al original** deshace la conversión de esa página.

Fidelidad: el HTML de cada sección se guarda tal cual y solo cambian los textos, imágenes y enlaces que edite el cliente. El CSS de Elementor va en una capa de cascada (`@layer`) para que no pise el diseño, y el plugin neutraliza solo las variables de Elementor que chocan con las del tema. Probado en una web de 32 páginas: 0,0 % de píxeles distintos antes y después en 41 capturas de escritorio y móvil.

Peso: si una página solo tiene secciones PagePort, el visitante no descarga CSS ni JavaScript de Elementor, ni jQuery. Un widget nativo de Elementor en la página los vuelve a cargar.

Marcado: en esas páginas el visitante recibe el HTML original de cada sección, sin los envoltorios de Elementor. Así siguen funcionando los estilos del tema que dependen de la estructura, como `.entry-content > p` o `h2 + p`, habituales en los artículos de blog.

### Secciones globales (cabecera y pie)

En **Hacer editable**, apartado **Secciones globales**, pega el HTML de la cabecera o el pie, dale un nombre interno (por ejemplo `header-es`) y pulsa **Crear y abrir en Elementor**. Se guarda como plantilla de Elementor: se edita una vez y cambia en todas las páginas.

En el tema, una línea:

```php
<?php echo pageport_has_global( 'header-es' ) ? pageport_global( 'header-es' ) : $cabecera_de_siempre; ?>
```

También como shortcode: `[pageport_global key="header-es"]`.

Para que "Nueva página con este diseño" copie también ajustes propios del tema (idioma, clase del body), añade sus claves con el filtro `pageport_duplicate_meta_keys`.

### Límites conocidos

- Elementor marca la página como "cambios sin guardar" nada más abrirla, aunque no se haya tocado nada. Salir sin guardar no cambia nada.
- Los listados (últimas entradas del blog, por ejemplo) quedan como estaban en el diseño: una entrada nueva no aparece sola en ellos. Para eso hace falta un widget de lista dinámica de Elementor o del tema.

## Pruebas

Las pruebas levantan un WordPress desechable con [WordPress Playground](https://wordpress.github.io/wordpress-playground/), Elementor y Hello Elementor, y simulan la API de Figma con el diseño de `tests/fixtures/figma` (mismas respuestas que la API REST real, rechaza cualquier token que no sea el de prueba).

```bash
node tests/fixtures/build-figma-fixture.mjs   # regenera el diseño de prueba (opcional)
bash tests/serve.sh 8.3 latest 9620           # WordPress en http://127.0.0.1:9620
node tests/figma-test.mjs http://127.0.0.1:9620
```

59 comprobaciones: enlaces de Figma, cifrado del token, que el token no aparezca en la página, la mediateca, el panel ni el HTML público, que no se envíe al almacenamiento de imágenes, tipos de widget, estilos, layout, reimportación sin duplicar imágenes y errores en lenguaje claro.

Último resultado (25/11/2026): 59/59 en PHP 8.3 y en PHP 7.4, WordPress 7.1.5 y Elementor 4.4.2. Además, en el navegador: token guardado desde el panel, importación desde el formulario, edición de un título y un botón en Elementor y publicación con el cambio visible en la web.

1.3.0 (28/11/2026), instalada desde el ZIP en un WordPress 7.1.5 limpio con Elementor 4.4.2 y Hello Elementor: 59/59 en PHP 8.3; página con HTML hecha editable con 0,0 % de píxeles distintos antes y después; "Volver al original" también al 0,0 %; edición en el lienzo guardada en su campo; "Nueva página con este diseño" abre Elementor; ZIP de `examples/demo-agencia` importado y convertido; el visitante no descarga CSS ni JS de Elementor ni jQuery.

30/11/2026, artículo de blog hecho editable dentro de un tema que da estilo al texto con selectores de hijo directo: antes de la corrección perdía márgenes y separadores; ahora 0,0 % en escritorio y móvil, en PHP 8.3 y 7.4. La edición en el lienzo se sigue guardando en su campo. Landing en ZIP convertida: 0,0 % en escritorio y móvil, 43 textos editables en el lienzo y el cambio publicado llega al visitante.

![La misma página en un móvil de 390 px](docs/figma-import-mobile.png)

Los archivos de `tests/mu-plugins` son solo para pruebas: no se incluyen en el ZIP del plugin.

## Estructura

```
plugin/pageport/           Plugin de WordPress
  pageport.php             Importación de ZIP, render y pantallas
  includes/class-figma.php            Token, API de Figma, imágenes y pantalla Figma
  includes/class-figma-converter.php  Nodos de Figma a elementos de Elementor
  includes/class-elementor.php        Modo Elementor de las páginas ZIP
  includes/class-editor.php           Editor visual de las páginas ZIP
  includes/class-fields.php           Campos editables de una sección HTML (textos, texto enriquecido, imágenes, enlaces)
  includes/class-section-widget.php   Widget "Sección PagePort" de Elementor
  includes/class-editable-admin.php   Pantalla "Hacer editable"
  includes/class-globals.php          Secciones globales, pageport_global() y shortcode
cli/pack.mjs               Empaqueta un proyecto o el propio plugin en ZIP
cli/deploy-hostinger.mjs   Instala o actualiza el plugin en una web de Hostinger por su API
examples/demo-agencia/     Web de ejemplo para probar la importación de ZIP
tests/                     WordPress Playground, mock de Figma y pruebas
docs/                      Capturas
```

## Cambios

- **1.3.0**: pantalla "Hacer editable" para webs ya en WordPress; edición en el lienzo con campos por papel; texto enriquecido en artículos; secciones globales; "Nueva página con este diseño"; sin CSS ni JS de Elementor para el visitante en páginas solo PagePort.
- **1.2.0**: importación desde Figma a Elementor nativo; token cifrado; `uninstall.php` que borra el token.
- **1.1.0**: editor visual y modo Elementor para las páginas importadas desde ZIP.
