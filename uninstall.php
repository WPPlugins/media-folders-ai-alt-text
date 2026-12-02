<?php
/**
 * Uninstall handler for Media Folders & AI Alt Text.
 *
 * Removes the plugin's own options only. Folder taxonomy terms and
 * attachment data (including alt text) are intentionally left
 * untouched, so uninstalling never destroys the user's media
 * organization or accessibility work.
 *
 * @package MediaFoldersAIAltText
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'medifoai_openai_api_key' );
delete_option( 'medifoai_auto_generate_on_upload' );
delete_option( 'medifoai_alt_text_language' );
