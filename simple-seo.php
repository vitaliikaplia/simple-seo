<?php
/**
 * Plugin Name: Simple SEO
 * Description: A lightweight SEO plugin for WordPress.
 * Version: 0.62.0
 * Author: Vitalii Kaplia
 * Author URI: https://kaplia.pro/
 * Update URI: https://github.com/vitaliikaplia/simple-seo
 * Requires at least: 7.0
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 * Text Domain: simple-seo
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// WordPress refuses to activate or update the plugin on PHP older than 8.1, but PHP can be downgraded
// after activation. Show a notice and load nothing instead of a fatal error; this file parses on PHP 7.
if ( PHP_VERSION_ID < 80100 ) {
	$simple_seo_old_php = static function () {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>Simple SEO requires PHP 8.1 or newer (current: ',
			esc_html( PHP_VERSION ), '). The plugin was not loaded.</p></div>';
	};
	add_action( 'admin_notices', $simple_seo_old_php );
	unset( $simple_seo_old_php );
	return;
}

define( 'SIMPLE_SEO_VERSION', '0.62.0' );
define( 'SIMPLE_SEO_FILE', __FILE__ );
define( 'SIMPLE_SEO_DIR', plugin_dir_path( __FILE__ ) );
define( 'SIMPLE_SEO_URL', plugin_dir_url( __FILE__ ) );
define( 'SIMPLE_SEO_BASENAME', plugin_basename( __FILE__ ) );

require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-settings.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-access.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-fields.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-context.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-head.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-variables.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-text-width.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-titles.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-content.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-readability.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-analysis.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-scores.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-bulk.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-indexing.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-social.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-special.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-wp-loc.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-sitemaps.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-primary-term.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-breadcrumbs.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-faq.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-schema.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-videos.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-local.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-images.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-integrations.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-search-console.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-dataforseo.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-google-ads.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-keywords.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-indexnow.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-rest.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-abilities.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-monitor.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-redirects.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-audit.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-links.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-suggestions.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-ai.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-woocommerce.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-files.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-cleanup.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-llms.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-html-markdown.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-markdown.php';
require_once SIMPLE_SEO_DIR . 'includes/compat/class-simple-seo-yoast-compat.php';
require_once SIMPLE_SEO_DIR . 'includes/functions.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-github-updater.php';
require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-plugin.php';

register_activation_hook( __FILE__, array( 'Simple_SEO_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Simple_SEO_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Simple_SEO_Plugin', 'init' ) );
