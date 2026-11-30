<?php
/**
 * Removes the stored Figma token on uninstall. Imported pages, files and media stay in place.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'pageport_figma_token' );
delete_option( 'pageport_figma_account' );
