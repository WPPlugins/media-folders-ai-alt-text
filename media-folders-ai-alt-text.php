<?php
/**
 * Plugin Name:       Media Folders & AI Alt Text
 * Description:       Organize your Media Library into folders and generate accessible, SEO-friendly alt text for images with AI (bring your own OpenAI API key).
 * Version:           1.0.1
 * Author:            Farhat Ullah
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       media-folders-ai-alt-text
 * Domain Path:       /languages
 * Requires at least: 5.8
 * Requires PHP:      7.4
 *
 * @package MediaFoldersAIAltText
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MEDIFOAI_VERSION', '1.0.1' );
define( 'MEDIFOAI_PLUGIN_FILE', __FILE__ );
define( 'MEDIFOAI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MEDIFOAI_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once MEDIFOAI_PLUGIN_DIR . 'includes/class-medifoai-folders.php';
require_once MEDIFOAI_PLUGIN_DIR . 'includes/class-medifoai-ai-alt-text.php';

/**
 * Load the plugin text domain for translations.
 */
function medifoai_load_textdomain() {
	load_plugin_textdomain(
		'media-folders-ai-alt-text',
		false,
		dirname( plugin_basename( MEDIFOAI_PLUGIN_FILE ) ) . '/languages'
	);
}
add_action( 'init', 'medifoai_load_textdomain' );

/**
 * Activation: register the folder taxonomy so its rewrite/query setup
 * exists, then flush rewrite rules.
 */
function medifoai_activate() {
	Medifoai_Folders::register_taxonomy();
	flush_rewrite_rules();
}
register_activation_hook( __FILE__, 'medifoai_activate' );

/**
 * Deactivation: flush rewrite rules only. No data is removed here;
 * see uninstall.php for option cleanup.
 */
function medifoai_deactivate() {
	flush_rewrite_rules();
}
register_deactivation_hook( __FILE__, 'medifoai_deactivate' );

/**
 * Boot the plugin components.
 */
function medifoai_init_components() {
	new Medifoai_Folders();
	new Medifoai_AI_Alt_Text();
}
add_action( 'plugins_loaded', 'medifoai_init_components' );
