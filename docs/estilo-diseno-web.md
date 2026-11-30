---
name: estilo-diseno-web
description: >
  Guía de estilo para diseñar webs y landings de servicios que no parezcan hechas con IA, se pasen de Figma a
  WordPress sin perder fidelidad y queden editables en Elementor. Úsala al diseñar en Figma, al pedir a la IA
  que construya una página desde un diseño y al revisar el resultado antes de entregarlo al cliente.
---

# Estilo de diseño web: de Figma a WordPress editable

Para usarla como skill de Claude Code, guarda este archivo como `~/.claude/skills/estilo-diseno-web/SKILL.md`. También sirve como checklist impreso.

## 1. Cinco reglas que no se negocian

1. **Una página, una acción.** Antes de abrir Figma, escribe en una línea qué tiene que hacer el visitante: "reservar una llamada de 30 minutos", no "contactar". Cada sección empuja hacia esa acción.
2. **Nada inventado.**
   - **Qué no:** ni cifras, ni testimonios, ni logos de clientes, ni premios que no existan.
   - **Si falta algo:** escribe `[PENDIENTE: qué falta]` y no entregues hasta resolverlo.
3. **Datos en vez de adjetivos.** "Respuesta en menos de 5 minutos" vende; "atención excepcional" no.
4. **Sistema antes que píxeles.** Primero colores, tipos y espaciado. Si un valor no está en la escala, o lo añades a la escala o no lo usas.
5. **Contenido real desde el primer boceto.** El lorem ipsum esconde los problemas de diseño. Usa los textos del cliente, aunque sean provisionales.

## 2. El sistema (15 minutos, una sola vez por cliente)

**Color: reparto 60-30-10.**

| Papel | Ejemplo | Uso |
|---|---|---|
| Fondo (60 %) | Crema `#F6F3EC` o blanco | Fondo general |
| Tinta (30 %) | Azul casi negro `#0E1B2C` | Textos, secciones oscuras |
| Acento (10 %) | Azul `#1F4FD8` | Solo botones principales y enlaces |
| Detalle | Lima `#D7F25A` | Etiquetas, iconos, un toque por pantalla |

Contraste mínimo 4,5:1 para texto normal y 3:1 para texto grande. Compruébalo con el plugin "Contrast" de Figma.

**Tipografía: dos familias como máximo, de Google Fonts.**

- **Familias:** una con carácter para títulos (por ejemplo DM Serif Display) y una sans legible para el resto (DM Sans, Inter).
- **Por qué de Google Fonts:** Elementor las carga solas. Una fuente que no esté ahí hay que subirla a mano en Elementor, Fuentes personalizadas.
- **Escala de escritorio:** H1 de 56 a 68 px, H2 de 40 a 48, H3 de 22 a 24, texto de 17 a 20, etiquetas de 13.
- **En móvil:** los títulos bajan un 30 a 40 %.
- **Interlineado:** 1,05 en titulares grandes, 1,5 a 1,65 en texto.

**Espaciado: múltiplos de 4.**

- **Escala:** 4, 8, 12, 16, 24, 32, 48, 64, 96.
- **Secciones:** 96 px arriba y abajo en escritorio, 64 en móvil.
- **Lateral:** 120 px a 1440 de ancho.

**Radios por papel:** botones redondos (999), tarjetas 20, contenedores grandes 28. Siempre los mismos.

## 3. Estructura de una landing de servicios

| Sección | Trabajo | Qué lleva |
|---|---|---|
| Cabecera | Orientar | Logo, 3 enlaces como máximo, botón de la acción |
| Hero | Prometer y probar | Etiqueta del sector, titular con el resultado, subtítulo con el cómo, botón principal y uno secundario, una prueba visual (captura del producto, foto real, ejemplo del resultado) |
| Servicios | Responder "qué hacéis" | 3 tarjetas: icono, nombre, una frase concreta |
| Proceso | Quitar miedo | 3 pasos con plazo real ("Primer flujo en 2 a 3 semanas") |
| Prueba | Dar confianza | Reseñas con nombre y nota, casos con cifra, logos con permiso |
| Preguntas | Resolver objeciones | 4 a 6 preguntas que el cliente hace de verdad |
| CTA final | Cerrar | Pregunta que duela + botón |
| Pie | Datos legales | Contacto, aviso legal, privacidad |

Primera pantalla: titular, subtítulo y botón visibles sin hacer scroll, también en un móvil de 390 px.

## 4. Artículo de blog

- **Columna:** de 680 a 720 px de ancho; texto de 18 a 19 px con interlineado 1,65.
- **Cabecera:** categoría, título, autor, fecha y tiempo de lectura.
- **Ritmo:** un H2 cada 250 a 350 palabras; listas para enumerar, una cita destacada como mucho.
- **Cierre:** una caja de llamada a la acción al final, del color de detalle.
- **Escritura:** con texto normal de WordPress (párrafos, H2, listas), no con cajas dibujadas. Así el cliente lo puede editar como texto enriquecido.

## 5. Figma preparado para pasar a WordPress

Esto decide si el paso a WordPress sale fiel y editable o hay que rehacerlo:

1. **Frame de página de 1440 px de ancho.** Un frame por página, con nombre claro ("Landing", "Blog post").
2. **Auto layout en todo.** Cada sección, cada fila y cada tarjeta. Nada colocado a mano con coordenadas. Es lo que más se nota en el resultado.
3. **Secciones a ancho completo** con el mismo padding a izquierda y derecha. Se convierten en contenedores "boxed" de Elementor.
4. **Nombres de capa que dicen qué son:**
   - **Botones:** "Button", con el texto dentro.
   - **Etiquetas:** "Badge", para que no se confundan con botones.
   - **Iconos:** "Icon".
5. **Enlaces reales** con la opción de hipervínculo de Figma, en botones y textos. Sin enlace, el botón sale con `#`.
6. **Iconos e ilustraciones** marcados para exportar (Export, PNG 2x) o en SVG.
7. **Componentes** para lo que se repite (tarjeta, paso, pregunta). Cambias uno y cambian todos.
8. **Evita** rotaciones, desenfoques, modos de fusión y grupos sin auto layout. No se trasladan bien.
9. **Imágenes** como relleno de un rectángulo o un frame, con el tamaño final, no recortes enormes.

## 6. Pedir la página a la IA sin gastar tokens de más

Crea un `CLAUDE.md` en la carpeta del proyecto con las reglas fijas:

```markdown
- Salida: HTML y CSS estáticos, un .html por página, css/style.css, img/.
- Sin React ni Tailwind: va a WordPress.
- Colores, tipos y espaciados como variables CSS en :root.
- Cada sección es un <section> con una clase propia. Textos reales del diseño.
- Figma: get_metadata antes que get_design_context, y solo de la sección que pida.
```

Después:
1. **Arranque:** pasa el enlace de un frame (clic derecho, Copy link to selection) y pide solo la lista de secciones y las variables de color y tipo.
2. **Secciones:** pide sección por sección.
3. **Revisión:** una captura al final, no en cada paso.
4. **Siguiente página:** conversación nueva (`/clear`).

Ojo al cupo: con el plan gratis de Figma, el MCP da 20 llamadas al mes.

## 7. Lo que delata una web hecha con IA (y cómo evitarlo)

| Señal | Alternativa |
|---|---|
| Degradado morado a azul en el hero | Un color de marca plano y una foto o captura real |
| Iconos genéricos o emojis como decoración | Iconos de una sola familia, o ninguno |
| Todo centrado | Texto alineado a la izquierda; centrar solo el CTA final |
| Titulares vacíos ("Impulsa tu negocio") | El resultado concreto para ese cliente |
| Tres tarjetas iguales con frases intercambiables | Tarjetas con un dato o un ejemplo que solo vale para ese negocio |
| Sombras grandes y difusas en todo | Bordes finos de 1 px y una sola sombra para lo que flota |
| Cristal esmerilado, brillos, animaciones en todo | Un movimiento con propósito como mucho |

Prueba rápida: tapa el logo. Si la web podría ser de cualquier empresa del sector, no está terminada.

## 8. Revisión antes de entregar (10 minutos)

- **Medidas:**
  - [ ] Móvil de 390 px: sin scroll horizontal, botones de al menos 44 px de alto, titular legible.
  - [ ] Contraste correcto en todos los textos, también sobre fondos de color.
  - [ ] Las fuentes cargan (no sale la tipografía de reserva del sistema).
- **Contenido:**
  - [ ] Cada botón lleva a un sitio real.
  - [ ] Imágenes con texto alternativo y en WebP, menos de 200 KB las grandes.
  - [ ] Título de la página de 60 caracteres como mucho y meta descripción de 120 a 160.
  - [ ] No queda ningún `[PENDIENTE]` ni texto de ejemplo.
- **En WordPress:**
  - [ ] Entra como usuario Editor y cambia un título y una imagen en Elementor: si no puedes, el cliente tampoco.
  - [ ] Compara escritorio y móvil con el diseño de Figma, lado a lado.

## 9. Qué ruta usar para pasar a WordPress

| Situación | Ruta | Resultado |
|---|---|---|
| Diseño limpio con auto layout | Figma directo a Elementor (importador con token de Figma) | Widgets nativos: el cliente puede cambiar textos, colores y estructura |
| Diseño complejo (grid, animaciones, efectos) | Figma, IA y HTML, y luego importar el ZIP | Fidelidad total: el cliente cambia textos, imágenes y enlaces |
| Web ya en WordPress hecha con código | Hacerla editable | El mismo diseño, editable bloque a bloque |

Regla práctica: empieza por la directa. Lo que no salga bien, solo esa sección, por la ruta de la IA.
