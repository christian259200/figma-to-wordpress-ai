# Mensaje para el alumno (listo para pegar)

Hola! Genial, ese es justo el enfoque de la sesión: de Figma a WordPress con IA, fiel al diseño, editable en Elementor y gastando los menos tokens posibles. Trabajaremos sobre un proyecto tuyo real.

Para no perder tiempo el lunes, déjate esto listo antes. Son unos 60 minutos en total.

**1. Cuentas (15 min)**

- **Figma.** Con el plan gratis (Starter) basta para la importación directa a Elementor. Si usas el MCP de Figma con Claude, el plan gratis solo da 20 llamadas al mes, así que no lo gastes antes de la clase. Con Professional y asiento Full (16 €/mes en pago anual, 20 € en mensual) o asiento Dev (12 € o 15 €) tienes 200 llamadas al día.
- **Token personal de Figma.** En Figma: menú de tu cuenta, Settings, Security, Personal access tokens, Generate new token. Marca solo el permiso de lectura de archivos (File content: read, `file_content:read`). Caduca como mucho a los 90 días. Guárdalo en tu gestor de contraseñas. No me lo mandes: lo pegarás tú en WordPress durante la clase.
- **Claude con Claude Code.** Plan Pro: 18 €/mes, o 15 €/mes en pago anual (impuestos aparte). Si ya trabajas mucho con IA, Max cuesta 90 €/mes. El plan gratis no incluye Claude Code.

**2. Programas (25 min)**

- **Claude Code.** Puedes usar la app de escritorio de Claude (Mac y Windows) o instalarlo en la terminal:
  - Windows (PowerShell): `irm https://claude.ai/install.ps1 | iex`
  - Mac: `curl -fsSL https://claude.ai/install.sh | bash`
  - Ábrelo una vez e inicia sesión con tu cuenta de Claude.
- **El MCP oficial de Figma dentro de Claude Code.** En la terminal: `claude plugin install figma@claude-plugins-official`. Reinicia Claude Code, escribe `/plugin`, entra en figma y pulsa sign in. Dale acceso con tu cuenta de Figma.
- **Node.js LTS** (versión 26) desde nodejs.org. Lo necesita la herramienta que empaqueta las webs para WordPress.
- **Local** (localwp.com, gratis) para tener WordPress en tu ordenador. Crea un sitio nuevo llamado `mentoria`, con PHP 8.3 si te lo ofrece. Apunta el usuario y la contraseña del admin en tu gestor de contraseñas.
- **Opcional:** VS Code (gratis) para ver el código, y Google Chrome.

**3. Dentro de tu WordPress local (10 min)**

- **Plugins:** instala y activa **Elementor** (la versión gratis basta) y el tema **Hello Elementor**.
- **PagePort:** está en el repositorio github.com/christian259200/figma-to-wordpress-ai. Lo instalamos juntos en 2 minutos.

**4. El diseño (10 min)**

- **El ejemplo:** elige una página de un proyecto real en Figma, mejor una landing o una home.
- **Auto layout:** si puedes, que las secciones lo usen. Es lo que más se nota en el resultado.
- **Lo que no esté listo:** lo preparamos juntos.
- **El enlace:** ten a mano el de esa página. Clic derecho en el frame, Copy link to selection.

Si algo falla al instalar, mándame una captura antes del lunes y lo resolvemos. Así la sesión entera va a lo importante.

Nos vemos el lunes!

---

*Precios y requisitos comprobados el 28/11/2026 en figma.com/pricing, la ayuda de Figma sobre el servidor MCP, developers.figma.com (límites del MCP y permisos de los tokens), claude.com/pricing, code.claude.com/docs/en/setup, localwp.com/releases, nodejs.org y wordpress.org/plugins/elementor (Elementor 4.4.2).*
