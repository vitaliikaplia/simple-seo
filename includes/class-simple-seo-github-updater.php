<?php
/**
 * Native WordPress plugin updates from the public GitHub repository.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Simple_SEO_GitHub_Updater {
	private const REPOSITORY = 'vitaliikaplia/simple-seo';
	private const BRANCH = 'master';
	private const SLUG = 'simple-seo';
	private const CACHE_KEY = 'simple_seo_github_update_data';
	private const CACHE_TTL = 12 * HOUR_IN_SECONDS;
	private const FAILURE_TTL = HOUR_IN_SECONDS;

	private bool $remote_check_performed = false;

	/** @var array<string, int|string>|null */
	private ?array $remote_check_result = null;

	public function __construct() {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'filter_update_plugins_transient' ) );
		add_filter( 'site_transient_update_plugins', array( $this, 'filter_update_plugins_transient' ) );
		add_filter( 'plugins_api', array( $this, 'filter_plugins_api' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( $this, 'normalize_github_source_directory' ), 11, 4 );
		add_action( 'delete_site_transient_update_plugins', array( $this, 'clear_cached_update_data' ) );
		add_action( 'upgrader_process_complete', array( $this, 'clear_cache_after_update' ), 10, 2 );
	}

	/**
	 * Never materialize an update transient that WordPress does not have.
	 *
	 * Returning a fresh stdClass for a missing transient turns core's `false` into a
	 * truthy value. delete_plugins() checks the raw value, so it would then take its
	 * "there is update data" branch and write back a transient with no last_checked.
	 *
	 * @param mixed $transient
	 * @return mixed
	 */
	public function filter_update_plugins_transient( mixed $transient ): mixed {
		if ( ! is_object( $transient ) || empty( $transient->checked ) || ! is_array( $transient->checked ) ) {
			return $transient;
		}

		$local_version = $transient->checked[ SIMPLE_SEO_BASENAME ] ?? SIMPLE_SEO_VERSION;
		$remote_data   = $this->get_remote_update_data( $this->should_force_check() );
		if ( null === $remote_data ) {
			return $transient;
		}

		if ( empty( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		if ( empty( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
			$transient->no_update = array();
		}

		$update = $this->build_update_response( $remote_data );
		if ( version_compare( $remote_data['version'], (string) $local_version, '>' ) ) {
			$transient->response[ SIMPLE_SEO_BASENAME ] = $update;
			unset( $transient->no_update[ SIMPLE_SEO_BASENAME ] );
		} else {
			$transient->no_update[ SIMPLE_SEO_BASENAME ] = $update;
			unset( $transient->response[ SIMPLE_SEO_BASENAME ] );
		}

		return $transient;
	}

	/**
	 * Supply the standard WordPress plugin-details modal for this GitHub plugin.
	 *
	 * @param mixed $result
	 * @param mixed $args
	 * @return mixed
	 */
	public function filter_plugins_api( mixed $result, string $action, mixed $args ): mixed {
		if (
			'plugin_information' !== $action
			|| ! is_object( $args )
			|| empty( $args->slug )
			|| self::SLUG !== $args->slug
		) {
			return $result;
		}

		$remote_data = $this->get_remote_update_data( $this->should_force_check() );
		$version     = $remote_data['version'] ?? SIMPLE_SEO_VERSION;

		return (object) array(
			'name'          => 'Simple SEO',
			'slug'          => self::SLUG,
			'version'       => $version,
			'author'        => 'Vitalii Kaplia',
			'homepage'      => $this->get_repository_url(),
			'requires'      => '7.0',
			'requires_php'  => '8.1',
			'download_link' => $remote_data['package'] ?? $this->get_package_url(),
			'sections'      => array(
				'description' => '<p>' . esc_html__( 'A lightweight SEO plugin for WordPress.', 'simple-seo' ) . '</p>',
				'changelog'   => '<p>' . esc_html__( 'Version 0.64.3: the import from Yoast SEO keeps breadcrumbs without a category as they were. Version 0.64.2: no deprecation notice in the log on PHP 8.6. Version 0.64.1: with wp-loc, the import from Yoast SEO, Rank Math or AIOSEO in another admin language no longer skips a text of the default language. Version 0.64.0: the redirects from WP-CLI (wp simple-seo redirects) and for AI agents through Simple MCP. Version 0.63.0: all the settings in one JSON file, to download and to import on another site (the Settings file tab, wp simple-seo settings). Version 0.62.0: a Google News sitemap of the posts of the last two days, and the YouTube videos embedded in posts in the Schema graph (VideoObject), each switched on in the settings. Version 0.61.0: how a link to the page looks when shared on Facebook and X, above the social fields of the SEO block of posts and terms, redone as you type and as the image changes, with where the image comes from and a warning when there is none or it is small. Version 0.60.0: a panel of Simple SEO in the sidebar of the block editor (the SEO and readability scores, a page hidden from search engines, what to fix first and a button that opens the SEO block) and, before publishing, all there is to fix. Version 0.59.0: more of Search Console — the SEO box of a post shows how Google indexes it (in the index or not and why, the last crawl, the canonical Google chose, sitemaps, rich results, a link to the inspection), and the Search Console page lists the queries close to the top (positions 8–20) and the pages losing clicks. Version 0.58.0: redirects of its own, switched on in the settings — from an address that leads nowhere to where it moved, or everything under a path, with 301, 302, 307, 308, 410 or 451 — made on a page of the SEO menu or from the list of 404s in a click, and left by a published post, page or term whose address changes; greyed out while the theme has redirects of its own. Version 0.57.1: on a site with a static front page and no posts page, the breadcrumbs of a category no longer put a post before it. Version 0.57.0: the variables in the fields shown as chips with what they become on the page. Version 0.56.0: the desktop and mobile switch of the preview as a pill of icons. Version 0.55.0: the fields of the SEO block in one width and one spacing. Version 0.54.0: the sections of the SEO block as one accordion, one open at a time. Version 0.53.0: the SEO block of a post in sections that fold. Version 0.52.0: the searches of the keyword research to download as a CSV table or a TXT list. Version 0.51.0: volumes, competition and cost per click of the searches from the Keyword Planner of Google Ads, free. Version 0.50.0: volumes, difficulty, cost per click and Google Trends of the searches from DataForSEO. Version 0.49.0: keyword research — the searches around a phrase from Google’s suggestions and Search Console, its questions and topics, and the structure of an article by the AI. Version 0.48.0: the groups of the settings fold, the menu scrolls with the page, and the AI tab opens at once. Version 0.47.0: the settings in groups in a menu on the left, sub-tabs on top, on a white panel. Version 0.46.0: fewer queries to the database on the site and in the admin. Version 0.45.0: Markdown versions of pages for AI assistants and agents (llmstxt.org), switched on in the llms.txt tab, each kind of page with its parts; pages and llms.txt link to them. Version 0.44.0: the WooCommerce shop takes the SEO fields and title of its page; the trails of products go through the shop and their categories; the cart, the checkout and the account and hidden products are out of search and the sitemaps. Version 0.43.0: WooCommerce products in the Schema graph (WooCommerce’s own product data tied to the page, the seller and the brand) and in Open Graph; the return policy of the shop. Version 0.42.0: AI writes the alt texts of images from what it sees in them: a button in the media library, the empty ones in bulk editing, and each new image in the background. Version 0.41.0: the SEO block writes the SEO title, the meta description and the focus keyphrase with AI, through the provider connected in Settings → Connectors; the variables of the template stay. Version 0.40.0: the SEO block suggests internal links: the other pages of this site that the text mentions by their keyphrase or title, without a link to them yet. Version 0.39.0: the audit lists the pages no other page links to. Version 0.38.0: the audit checks the links on the pages too, on this site and elsewhere: the broken ones, the links of this site that redirect, and a check a day later of those that did not answer. Version 0.37.0: an audit of the pages of the sitemap as a visitor sees them: titles and descriptions missing or the same, H1 headings, images without alt text, canonical addresses, noindex and pages that do not open, in the background on a page of the SEO menu. Version 0.36.0: a monitor of pages not found: the addresses that answer 404, how many times and where the visitors came from, without IP addresses, on a page of the SEO menu, and a draft redirect of the WP Base theme from one in a click. Version 0.35.0: tools for AI agents through Simple MCP: the SEO fields of posts and terms, the pages without a title or description of their own, the analysis, Search Console, the settings and IndexNow. Version 0.34.0: WP-CLI commands (wp simple-seo) for the SEO fields of posts and terms, the analysis, the imports and IndexNow, and the SEO fields of every post type and taxonomy in the REST API. Version 0.33.0: IndexNow: a page published, changed, moved or taken down is sent to Bing a minute later, so search engines visit it sooner; and Yandex is no longer supported. Version 0.32.0: Google Search Console in the admin: the clicks, impressions, CTR and position of the site with its top queries and pages on a page of the SEO menu, and those of each post in its SEO box, read with the key of a service account of Google. Version 0.31.0: the Integrations tab: codes of webmaster tools on the home page, taken from Yoast SEO, Rank Math and All in One SEO, and the tags of Google Analytics, Google Tag Manager, Meta Pixel and TikTok Pixel, loaded on the visitor\'s first move and waiting for consent when asked. Version 0.30.0: the description made from the text of a post and the length checks of the content analysis go by the width search results give, not by a number of characters. Version 0.29.0: alt texts and titles of images from their names, on upload and in bulk editing for the images already uploaded. Version 0.28.0: Local SEO: the type of the organization, its address, phone, opening hours and place on the map in the Schema graph, taken from Rank Math, Yoast SEO, All in One SEO or the theme. Version 0.27.0: JSON-LD of its own for a post or a term, added to its graph. Version 0.26.0: the type of page and of article of each post and post type, and FAQ pages from the questions and answers of theme blocks, accordions or the new block Questions and answers. Version 0.25.0: Schema structured data, one JSON-LD graph of the site, whom it represents, the page, the article and the breadcrumb trail, in the mode Auto silent where the theme prints its own. Version 0.24.0: bulk editing of SEO titles and descriptions in a table, for whoever edits the SEO fields. Version 0.23.0: readability of the text with a score of its own, and a column with the SEO and readability scores in the lists of posts. Version 0.22.0: the import takes the keyphrases of Yoast SEO, Rank Math and All in One SEO too. Version 0.21.0: content analysis in the SEO block of posts: a focus keyphrase and more, checks of the page for them and a score. Version 0.20.0: groundwork for the content analysis: Simple SEO reads the text of a page from any editor, ACF and Builder blocks included. Version 0.19.0: a search result preview above the SEO fields of posts and terms, on a computer and on a phone, redone as you type. Version 0.18.0: the Import tab takes over the settings and the SEO fields of All in One SEO too, and removes what AIOSEO left in the database. Version 0.17.0: the Import tab takes over the settings and the SEO fields of Rank Math too, and removes what Rank Math left in the database. Version 0.16.0: the Import tab also removes what Yoast SEO left in the database once its data is imported, part by part, after a backup is confirmed. Version 0.15.0: the Import tab takes over the settings of Yoast SEO and the SEO fields of posts and terms, leaving Simple SEO\'s own values as they are. Version 0.14.0: the Yoast SEO post meta themes read and write (_yoast_wpseo_title, _yoast_wpseo_metadesc and the like) is Simple SEO\'s own fields. Version 0.13.0: the Yoast SEO filters themes hook into (title, description, Open Graph, robots, breadcrumbs, sitemaps) change Simple SEO\'s output. Version 0.12.0: themes made for Yoast SEO keep working without it: wpseo_replace_vars(), yoast_breadcrumb() and WPSEO_Primary_Term are answered by Simple SEO. Version 0.11.0: llms.txt for AI assistants, built from the pages search engines may show, one for each language under wp-loc. Version 0.10.0: the Clean-up tab removes the WordPress version, shortlink, discovery links, emoji script and feed links from pages, each by its own switch. Version 0.9.0: robots.txt and .htaccess edited on the Files tab, with a history of versions; a .htaccess that takes the site down is put back at once. Version 0.8.0: breadcrumbs for themes (PHP, Twig, shortcode) with their own tab, and the primary category of a post. Version 0.7.0: XML sitemap at the addresses Yoast SEO used, a sitemap for each language under wp-loc. Version 0.6.0: settings for the home page, the 404 page and password-protected content. Version 0.5.0: Open Graph and X card. Version 0.4.0: canonical address, noindex and nofollow. Version 0.3.0: page title and meta description from fields and templates. While another SEO plugin is active, nothing is printed.', 'simple-seo' ) . '</p>',
			),
		);
	}

	/**
	 * GitHub branch archives unpack as simple-seo-master. Rename the
	 * temporary source to the currently installed plugin directory so updates
	 * also preserve activation when the first install kept GitHub's ZIP suffix.
	 *
	 * @param mixed               $source
	 * @param mixed               $remote_source
	 * @param mixed               $upgrader
	 * @param array<string,mixed> $hook_extra
	 * @return mixed
	 */
	public function normalize_github_source_directory( mixed $source, mixed $remote_source, mixed $upgrader, array $hook_extra = array() ): mixed {
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		if ( empty( $hook_extra['plugin'] ) || SIMPLE_SEO_BASENAME !== $hook_extra['plugin'] ) {
			return $source;
		}

		$source_path         = untrailingslashit( (string) $source );
		$source_name         = basename( $source_path );
		$installed_directory = $this->get_installed_directory();
		if ( $installed_directory === $source_name ) {
			return trailingslashit( $source_path );
		}
		if ( self::SLUG !== $source_name && ! str_starts_with( $source_name, self::SLUG . '-' ) ) {
			return $source;
		}

		$target = trailingslashit( dirname( $source_path ) ) . $installed_directory;
		if ( $target === $source_path ) {
			return $source;
		}

		global $wp_filesystem;

		if ( $wp_filesystem && $wp_filesystem->exists( $target ) ) {
			$wp_filesystem->delete( $target, true );
		} elseif ( file_exists( $target ) || is_link( $target ) ) {
			$this->delete_directory( $target );
		}

		if ( $wp_filesystem && $wp_filesystem->move( $source_path, $target, true ) ) {
			return trailingslashit( $target );
		}
		if ( @rename( $source_path, $target ) ) {
			return trailingslashit( $target );
		}

		return $source;
	}

	/** @param mixed $upgrader @param array<string,mixed> $hook_extra */
	public function clear_cache_after_update( mixed $upgrader, array $hook_extra ): void {
		if ( 'update' !== ( $hook_extra['action'] ?? '' ) || 'plugin' !== ( $hook_extra['type'] ?? '' ) ) {
			return;
		}

		$plugins = isset( $hook_extra['plugins'] )
			? (array) $hook_extra['plugins']
			: array( $hook_extra['plugin'] ?? '' );
		if ( in_array( SIMPLE_SEO_BASENAME, $plugins, true ) ) {
			$this->clear_cached_update_data();
		}
	}

	public function clear_cached_update_data(): void {
		delete_site_transient( self::CACHE_KEY );
		$this->remote_check_performed = false;
		$this->remote_check_result    = null;
	}

	/** @return array<string, int|string>|null */
	private function get_remote_update_data( bool $force = false ): ?array {
		if ( $this->remote_check_performed ) {
			return $this->remote_check_result;
		}

		if ( ! $force ) {
			$cached = get_site_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return ! empty( $cached['version'] ) ? $cached : null;
			}
		}

		$this->remote_check_performed = true;
		$response = wp_remote_get(
			$this->get_remote_plugin_file_url(),
			array(
				'timeout'             => 10,
				'redirection'         => 3,
				'limit_response_size' => 65536,
				'headers'             => array(
					'Accept'     => 'text/plain',
					'User-Agent' => 'Simple-SEO/' . SIMPLE_SEO_VERSION,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->cache_failed_check();
			return null;
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		if ( $status_code < 200 || $status_code >= 300 ) {
			$this->cache_failed_check();
			return null;
		}

		$version = $this->parse_plugin_version( (string) wp_remote_retrieve_body( $response ) );
		if ( null === $version ) {
			$this->cache_failed_check();
			return null;
		}

		$data = array(
			'version'      => $version,
			'package'      => $this->get_package_url(),
			'url'          => $this->get_repository_url(),
			'branch'       => self::BRANCH,
			'last_checked' => time(),
		);

		$this->remote_check_result = $data;
		set_site_transient( self::CACHE_KEY, $data, self::CACHE_TTL );

		return $data;
	}

	/** @param array<string, int|string> $remote_data */
	private function build_update_response( array $remote_data ): stdClass {
		return (object) array(
			'id'           => $this->get_repository_url(),
			'slug'         => self::SLUG,
			'plugin'       => SIMPLE_SEO_BASENAME,
			'new_version'  => $remote_data['version'],
			'url'          => $remote_data['url'],
			'package'      => $remote_data['package'],
			'requires'     => '7.0',
			'requires_php' => '8.1',
		);
	}

	private function parse_plugin_version( string $plugin_file_contents ): ?string {
		if ( ! preg_match( '/^[ \t\/*#@]*Version:\s*([^\r\n]+)/mi', $plugin_file_contents, $matches ) ) {
			return null;
		}

		$version = trim( $matches[1] );
		if ( '' === $version || strlen( $version ) > 64 ) {
			return null;
		}

		return preg_match( '/^[0-9][0-9A-Za-z._+-]*$/D', $version ) ? $version : null;
	}

	private function should_force_check(): bool {
		$force_check = isset( $_GET['force-check'] )
			? sanitize_text_field( wp_unslash( $_GET['force-check'] ) )
			: '';

		return is_admin() && current_user_can( 'update_plugins' ) && '1' === $force_check;
	}

	private function cache_failed_check(): void {
		set_site_transient(
			self::CACHE_KEY,
			array(
				'version'      => '',
				'last_checked' => time(),
			),
			self::FAILURE_TTL
		);
	}

	private function delete_directory( string $directory ): void {
		if ( is_link( $directory ) || is_file( $directory ) ) {
			@unlink( $directory );
			return;
		}
		if ( ! is_dir( $directory ) ) {
			return;
		}

		$items = scandir( $directory );
		if ( ! is_array( $items ) ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$this->delete_directory( $directory . DIRECTORY_SEPARATOR . $item );
		}
		@rmdir( $directory );
	}

	private function get_remote_plugin_file_url(): string {
		return sprintf(
			'https://raw.githubusercontent.com/%s/%s/simple-seo.php',
			self::REPOSITORY,
			$this->get_url_branch()
		);
	}

	private function get_package_url(): string {
		return sprintf(
			'https://github.com/%s/archive/refs/heads/%s.zip',
			self::REPOSITORY,
			$this->get_url_branch()
		);
	}

	private function get_repository_url(): string {
		return 'https://github.com/' . self::REPOSITORY;
	}

	private function get_installed_directory(): string {
		$directory = dirname( SIMPLE_SEO_BASENAME );
		if ( '.' === $directory || '' === $directory ) {
			return self::SLUG;
		}

		$directory = basename( str_replace( '\\', '/', $directory ) );
		return '' !== $directory && '.' !== $directory ? $directory : self::SLUG;
	}

	private function get_url_branch(): string {
		return implode( '/', array_map( 'rawurlencode', explode( '/', self::BRANCH ) ) );
	}
}
