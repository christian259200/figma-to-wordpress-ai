#!/usr/bin/env bash
# Start a disposable WordPress Playground site with Elementor, the plugin and the Figma mock.
# Usage: bash tests/serve.sh [php-version] [wp-version] [port]
set -e
PHP="${1:-8.3}"
WP="${2:-latest}"
PORT="${3:-9620}"
P="$(cd "$(dirname "$0")/.." && pwd -W 2>/dev/null || pwd)"
export MSYS_NO_PATHCONV=1
export MSYS2_ARG_CONV_EXCL='*'
exec npx -y @wp-playground/cli@3.1.66 server --php="$PHP" --wp="$WP" --port="$PORT" --login \
	--mount-dir-before-install "$P/plugin/pageport" "/wordpress/wp-content/plugins/pageport" \
	--mount-dir-before-install "$P/tests/mu-plugins" "/wordpress/wp-content/mu-plugins" \
	--mount-dir-before-install "$P/tests" "/tests" \
	--blueprint "${BLUEPRINT:-$P/tests/blueprint.json}" \
	--define-bool WP_DEBUG true --define-bool WP_DEBUG_LOG true --define-bool WP_DEBUG_DISPLAY "${DEBUG_DISPLAY:-false}" --define-bool AUTOMATIC_UPDATER_DISABLED true --define-bool DISABLE_WP_CRON true
