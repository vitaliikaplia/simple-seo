<?php
/**
 * Plugin lifecycle and subsystem orchestration.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Simple_SEO_Plugin {
	public const VERSION_OPTION = 'simple_seo_version';

	private static bool $initialized = false;

	public static function init(): void {
		if ( self::$initialized ) {
			return;
		}
		self::$initialized = true;

		add_action( 'init', array( self::class, 'load_textdomain' ), 0 );
		add_action( 'init', array( self::class, 'maybe_upgrade' ), 20 );

		Simple_SEO_Access::init();
		Simple_SEO_Fields::init();
		Simple_SEO_Head::init();
		Simple_SEO_Variables::init();
		Simple_SEO_Titles::init();
		Simple_SEO_Indexing::init();
		Simple_SEO_Social::init();
		Simple_SEO_Special::init();
		Simple_SEO_WP_Loc::init();
		Simple_SEO_Sitemaps::init();
		Simple_SEO_Primary_Term::init();
		Simple_SEO_Breadcrumbs::init();
		Simple_SEO_FAQ::init();
		Simple_SEO_Schema::init();
		Simple_SEO_Videos::init();
		Simple_SEO_Local::init();
		Simple_SEO_Images::init();
		Simple_SEO_Integrations::init();
		Simple_SEO_Files::init();
		Simple_SEO_Cleanup::init();
		Simple_SEO_Llms::init();
		Simple_SEO_Markdown::init();
		Simple_SEO_Analysis::init();
		Simple_SEO_Scores::init();
		Simple_SEO_Bulk::init();
		Simple_SEO_Search_Console::init();
		Simple_SEO_Keywords::init();
		Simple_SEO_IndexNow::init();
		Simple_SEO_Monitor::init();
		Simple_SEO_Redirects::init();
		Simple_SEO_Audit::init();
		Simple_SEO_Links::init();
		Simple_SEO_Suggestions::init();
		Simple_SEO_AI::init();
		Simple_SEO_WooCommerce::init();
		Simple_SEO_REST::init();
		Simple_SEO_Abilities::init();
		Simple_SEO_Yoast_Compat::init();

		if ( is_admin() ) {
			require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-admin.php';
			require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-editor.php';
			require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-snippet.php';
			require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-share.php';
			self::load_import();

			Simple_SEO_Admin::init();
			Simple_SEO_Editor::init();
			Simple_SEO_Import::init();
			Simple_SEO_Transfer::init();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			self::load_import();
			require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-cli.php';
			Simple_SEO_CLI::register();
		}

		new Simple_SEO_GitHub_Updater();
	}

	/** The imports from other SEO plugins, the removal of their data and the settings file: for the admin and WP-CLI. */
	public static function load_import(): void {
		require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-import-source.php';
		require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-yoast-import.php';
		require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-rank-math-import.php';
		require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-aioseo-import.php';
		require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-source-cleanup.php';
		require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-yoast-cleanup.php';
		require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-rank-math-cleanup.php';
		require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-aioseo-cleanup.php';
		require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-import.php';
		require_once SIMPLE_SEO_DIR . 'includes/class-simple-seo-transfer.php';
	}

	/**
	 * Another active SEO plugin, by name; '' when there is none.
	 *
	 * While one is active Simple SEO prints nothing on the site, so pages never get two titles,
	 * two descriptions or two canonicals during a switch-over. Its settings and fields stay usable.
	 */
	public static function conflicting_plugin(): string {
		$plugins = array(
			'WPSEO_VERSION'              => 'Yoast SEO',
			'RANK_MATH_VERSION'          => 'Rank Math',
			'AIOSEO_VERSION'             => 'All in One SEO',
			'SEOPRESS_VERSION'           => 'SEOPress',
			'THE_SEO_FRAMEWORK_VERSION'  => 'The SEO Framework',
			'SLIM_SEO_VER'               => 'Slim SEO',
		);

		$found = '';
		foreach ( $plugins as $constant => $name ) {
			if ( defined( $constant ) ) {
				$found = $name;
				break;
			}
		}

		/**
		 * The active SEO plugin Simple SEO steps aside for; return '' to print anyway.
		 *
		 * @param string $found Plugin name, '' when none was found.
		 */
		return (string) apply_filters( 'simple_seo_conflicting_plugin', $found );
	}

	public static function load_textdomain(): void {
		load_plugin_textdomain( 'simple-seo', false, dirname( SIMPLE_SEO_BASENAME ) . '/languages' );
	}

	/** An update does not run the activation hook: per-version migrations go here. */
	public static function maybe_upgrade(): void {
		if ( SIMPLE_SEO_VERSION === get_option( self::VERSION_OPTION ) ) {
			return;
		}

		Simple_SEO_Settings::install();
		Simple_SEO_Monitor::install();
		Simple_SEO_Redirects::install();
		Simple_SEO_Audit::install();
		Simple_SEO_Links::install();
		// New versions may bring new addresses (the sitemaps in 0.7.0); the rules are registered on init by now.
		flush_rewrite_rules( false );
		update_option( self::VERSION_OPTION, SIMPLE_SEO_VERSION, true );
	}

	public static function activate( bool $network_wide = false ): void {
		Simple_SEO_Monitor::install();
		Simple_SEO_Redirects::install();
		Simple_SEO_Audit::install();
		Simple_SEO_Links::install();
		Simple_SEO_Sitemaps::register_rewrites();
		Simple_SEO_Llms::register_rewrites();
		flush_rewrite_rules( false );
	}

	/**
	 * WordPress builds the rewrite rules again on the next request, without the sitemap and llms.txt
	 * addresses; a batch of IndexNow waiting is not sent, the monitor of 404s forgets nothing
	 * while the plugin is off (its addresses stay until it is deleted), and an audit running takes
	 * no more steps, nor are its links checked again (its report stays; run it again once the plugin
	 * is back).
	 */
	public static function deactivate( bool $network_wide = false ): void {
		delete_option( 'rewrite_rules' );
		wp_clear_scheduled_hook( Simple_SEO_IndexNow::EVENT );
		wp_clear_scheduled_hook( Simple_SEO_Monitor::EVENT );
		wp_clear_scheduled_hook( Simple_SEO_Audit::EVENT );
		wp_clear_scheduled_hook( Simple_SEO_Links::RETRY );
		wp_unschedule_hook( Simple_SEO_Videos::EVENT );
		Simple_SEO_Audit::unlock();
	}
}
