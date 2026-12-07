<?php
/**
 * Redirects of Simple SEO, switched on in the settings: an address of the site that leads nowhere
 * is sent where it moved — one address to another, or everything under a path ("/old/*") to the
 * same place under another one — or answered as gone (410, 451). A page under the SEO menu lists
 * them, the monitor of 404s makes one from an address it counted, and a published post, page or
 * term whose address changes leaves a redirect from the old address to the new one. WP-CLI (wp
 * simple-seo redirects) and the abilities for AI agents list, add, change and delete them too.
 *
 * Off while the theme has redirects of its own (the Redirect rules of WP Base): two sets of rules
 * would answer the same addresses.
 *
 * A page that opens costs nothing: rules are looked for only when WordPress has found nothing for
 * an address, in one query by the hashes of the address and of the paths above it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Simple_SEO_Redirects {
	public const OPTION = 'simple_seo_redirects';

	/** The table after the prefix of the site's tables. */
	public const TABLE = 'simple_seo_redirects';

	/** The version of the table made, in a row of its own. */
	public const DB_OPTION  = 'simple_seo_redirects_db';
	public const DB_VERSION = '1';

	public const PAGE = 'simple-seo-redirects';

	/** What a rule may answer: four redirects, and two answers that the page is gone. */
	public const CODES = array( 301, 302, 307, 308, 410, 451 );

	/** The answers that send nowhere. */
	public const GONE = array( 410, 451 );

	/** Characters of an address kept. */
	public const MAX_LENGTH = 2048;

	public const PER_PAGE = 50;

	private const NONCE = 'simple_seo_redirects';

	/** @var string The page's hook suffix. */
	private static string $hook = '';

	/** Whether a rule answered this request. */
	private static bool $answered = false;

	/** @var array<string, string> The addresses of posts and terms before an update: "post:ID" or "term:ID" => address. */
	private static array $before = array();

	public static function init(): void {
		// Autoloaded: every 404 reads it.
		Simple_SEO_Settings::register(
			self::OPTION,
			array(
				'enabled' => false,
				'moved'   => true,
			),
			array( self::class, 'sanitize' ),
			true
		);

		// Before WordPress guesses another page for an address not found (redirect_canonical, 10),
		// before the redirects of a theme (10) and before the monitor counts the 404 (PHP_INT_MAX).
		add_action( 'template_redirect', array( self::class, 'serve' ), 9 );
		add_action( 'pre_post_update', array( self::class, 'remember_post' ) );
		add_action( 'post_updated', array( self::class, 'post_moved' ), 10, 2 );
		add_action( 'edit_terms', array( self::class, 'remember_term' ), 10, 2 );
		add_action( 'edited_term', array( self::class, 'term_moved' ), 10, 3 );

		if ( is_admin() ) {
			add_action( 'init', array( self::class, 'add_admin_tab' ), 6 );
			// After the page of 404s (22).
			add_action( 'admin_menu', array( self::class, 'add_menu' ), 23 );
			add_action( 'admin_post_' . self::NONCE, array( self::class, 'handle' ) );
		}
	}

	/**
	 * The switches. While the theme has redirects of its own the form cannot change them, and what
	 * was saved stays for the day the theme has none.
	 *
	 * @param array<string, mixed> $input
	 * @return array{enabled: bool, moved: bool}
	 */
	public static function sanitize( array $input ): array {
		if ( self::theme_rules() ) {
			$input = Simple_SEO_Settings::get( self::OPTION );
		}

		return array(
			'enabled' => ! empty( $input['enabled'] ),
			'moved'   => ! empty( $input['moved'] ),
		);
	}

	/** Whether the theme has redirects of its own (the Redirect rules of WP Base). */
	public static function theme_rules(): bool {
		/**
		 * Whether the theme has redirects of its own: Simple SEO's cannot be switched on then.
		 *
		 * @param bool $has The post type of the Redirect rules of WP Base is there.
		 */
		return (bool) apply_filters( 'simple_seo_theme_redirects', post_type_exists( Simple_SEO_Monitor::RULES ) );
	}

	/** Whether the redirects answer: switched on, and the theme has none of its own. */
	public static function active(): bool {
		return (bool) Simple_SEO_Settings::value( self::OPTION, 'enabled' ) && ! self::theme_rules();
	}

	/** Whether a published post or term whose address changes leaves a redirect. */
	public static function moving(): bool {
		return self::active() && (bool) Simple_SEO_Settings::value( self::OPTION, 'moved' );
	}

	public static function table(): string {
		return $GLOBALS['wpdb']->prefix . self::TABLE;
	}

	/** Make the table, once for each version of it. */
	public static function install(): void {
		global $wpdb;

		if ( self::DB_VERSION === get_option( self::DB_OPTION ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source_hash char(32) NOT NULL,
  source varchar(2048) NOT NULL,
  target varchar(2048) NOT NULL DEFAULT '',
  code smallint(3) unsigned NOT NULL DEFAULT 301,
  origin varchar(20) NOT NULL DEFAULT 'manual',
  hits bigint(20) unsigned NOT NULL DEFAULT 0,
  last_hit datetime DEFAULT NULL,
  created datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY source_hash (source_hash)
) " . $wpdb->get_charset_collate() . ';'
		);
		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}

	/*
	 * Addresses.
	 */

	/**
	 * An address as rules match it: the path from the site's domain, decoded, without the slash at
	 * the end (but "/"), then its arguments without those of trackers, sorted; all in lower case.
	 * A path that ends in "/*" stands for everything under it and keeps no arguments. '' for what is
	 * no address of this site, and for "/*" (every address).
	 */
	public static function key( string $address ): string {
		$address = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $address ) );
		if ( str_starts_with( $address, '//' ) || preg_match( '#^[a-z][a-z0-9+.-]*:#i', $address ) ) {
			$parts = wp_parse_url( str_starts_with( $address, '//' ) ? 'http:' . $address : $address );
			if ( ! is_array( $parts ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? 'http' ) ), array( 'http', 'https' ), true ) || strtolower( (string) ( $parts['host'] ?? '' ) ) !== self::host() ) {
				return '';
			}
			$address = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		}

		$address = explode( '#', $address, 2 )[0];
		if ( '' === $address ) {
			return '';
		}
		$parts = explode( '?', str_starts_with( $address, '/' ) ? $address : '/' . $address, 2 );
		$path  = (string) preg_replace( '#/{2,}#', '/', mb_strtolower( rawurldecode( $parts[0] ) ) );
		if ( str_ends_with( $path, '/*' ) ) {
			return '/*' === $path ? '' : mb_substr( $path, 0, self::MAX_LENGTH );
		}
		$path = '/' === $path ? '/' : rtrim( $path, '/' );

		$pairs = array();
		foreach ( explode( '&', $parts[1] ?? '' ) as $pair ) {
			if ( '' !== $pair && ! preg_match( Simple_SEO_Monitor::TRACKERS, urldecode( explode( '=', $pair, 2 )[0] ) ) ) {
				$pairs[] = mb_strtolower( urldecode( $pair ) );
			}
		}
		sort( $pairs );

		return mb_substr( ( '' === $path ? '/' : $path ) . ( $pairs ? '?' . implode( '&', $pairs ) : '' ), 0, self::MAX_LENGTH );
	}

	/**
	 * The keys of the rules that may answer an address, the closest first: the address with its
	 * arguments, the path alone, then "/*" of the path and of each path above it.
	 *
	 * @return string[]
	 */
	public static function candidates( string $uri ): array {
		$key = self::key( $uri );
		if ( '' === $key || str_ends_with( $key, '/*' ) ) {
			return array();
		}

		$path = explode( '?', $key, 2 )[0];
		$keys = array( $key, $path );
		if ( '/' !== $path ) {
			$segments = explode( '/', trim( $path, '/' ) );
			for ( $i = count( $segments ); $i > 0; $i-- ) {
				$keys[] = '/' . implode( '/', array_slice( $segments, 0, $i ) ) . '/*';
			}
		}

		return array_values( array_unique( $keys ) );
	}

	/** The host of the site, in lower case. */
	private static function host(): string {
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/** The scheme, host and port of the site: what a path is put after. */
	private static function origin(): string {
		$home = wp_parse_url( home_url() );

		return ( $home['scheme'] ?? 'https' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
	}

	/** The path and arguments of an address of this site; '' for an address elsewhere. */
	private static function path( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ( isset( $parts['host'] ) && strtolower( $parts['host'] ) !== self::host() ) ) {
			return '';
		}

		return ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}

	/**
	 * Where a rule may send: a path of this site (from its domain) or an http(s) address; '' for
	 * anything else.
	 */
	public static function clean_target( string $target ): string {
		$target = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $target ) );
		if ( '' === $target || ( ! str_starts_with( $target, '/' ) && ! preg_match( '#^https?://[^/]#i', $target ) ) || str_starts_with( $target, '//' ) ) {
			return '';
		}

		return mb_substr( esc_url_raw( $target, array( 'http', 'https' ) ), 0, self::MAX_LENGTH );
	}

	/*
	 * Answering.
	 */

	/**
	 * The rule that answers an address, the closest of those that match it.
	 *
	 * @return array{id: int, source: string, target: string, code: int}|null
	 */
	public static function find( string $uri ): ?array {
		global $wpdb;

		$hashes = array_map( 'md5', self::candidates( $uri ) );
		if ( ! $hashes ) {
			return null;
		}

		// A table not made yet must not print a database error on the page of a visitor.
		$suppress = $wpdb->suppress_errors();
		$rows     = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT id, source_hash, source, target, code FROM ' . self::table() . ' WHERE source_hash IN (' . implode( ', ', array_fill( 0, count( $hashes ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the table's own name and one placeholder a hash.
				$hashes
			),
			ARRAY_A
		);
		$wpdb->suppress_errors( $suppress );

		$rows = array_column( $rows, null, 'source_hash' );
		foreach ( $hashes as $hash ) {
			if ( isset( $rows[ $hash ] ) ) {
				return array(
					'id'     => (int) $rows[ $hash ]['id'],
					'source' => (string) $rows[ $hash ]['source'],
					'target' => (string) $rows[ $hash ]['target'],
					'code'   => (int) $rows[ $hash ]['code'],
				);
			}
		}

		return null;
	}

	/**
	 * Where a rule sends a request: a target that ends in "*" gets what follows the rule's "/*" in
	 * the path asked for; the arguments asked for go along when neither the rule nor the target has
	 * any. A path of this site becomes a whole address.
	 *
	 * @param array{source: string, target: string} $rule
	 */
	public static function location( array $rule, string $uri ): string {
		$target = (string) $rule['target'];
		if ( '' === $target ) {
			return '';
		}

		$parts = explode( '?', explode( '#', $uri, 2 )[0], 2 );
		if ( str_ends_with( $target, '*' ) ) {
			$rest = '';
			if ( str_ends_with( $rule['source'], '/*' ) ) {
				$depth = count( explode( '/', trim( substr( $rule['source'], 0, -2 ), '/' ) ) );
				$rest  = implode( '/', array_slice( explode( '/', trim( $parts[0], '/' ) ), $depth ) );
				if ( '' !== $rest && str_ends_with( $parts[0], '/' ) ) {
					$rest .= '/';
				}
			}
			$target = substr( $target, 0, -1 ) . $rest;
		}

		if ( '' !== ( $parts[1] ?? '' ) && ! str_contains( $rule['source'], '?' ) && ! str_contains( $target, '?' ) ) {
			$target .= '?' . $parts[1];
		}

		return str_starts_with( $target, '/' ) ? self::origin() . $target : $target;
	}

	/**
	 * How a request for an address not found is answered: the rule, its code and where it sends ('' for
	 * the codes of a page gone); null when no rule answers, or one would send the address to itself.
	 *
	 * @return array{id: int, code: int, location: string}|null
	 */
	public static function resolve( string $uri ): ?array {
		$rule = self::find( $uri );
		if ( ! $rule ) {
			return null;
		}

		$gone     = in_array( $rule['code'], self::GONE, true );
		$location = $gone ? '' : self::location( $rule, $uri );
		if ( ! $gone && ( '' === $location || self::key( $location ) === self::key( $uri ) ) ) {
			return null;
		}

		return array(
			'id'       => $rule['id'],
			'code'     => $rule['code'],
			'location' => $location,
		);
	}

	/** A GET or HEAD of an address WordPress found nothing for: the rule that answers it, if any. */
	public static function serve(): void {
		if ( ! is_404() || ! in_array( strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ), array( 'GET', 'HEAD' ), true ) || ! self::active() ) {
			return;
		}

		$answer = self::resolve( wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched against the rules.
		if ( ! $answer ) {
			return;
		}

		self::$answered = true;
		self::count( $answer['id'] );
		if ( '' === $answer['location'] ) {
			// The page of a 404 with the code of a page gone; WordPress would guess another page.
			status_header( $answer['code'] );
			add_filter( 'do_redirect_guess_404_permalink', '__return_false' );
			return;
		}

		if ( wp_redirect( $answer['location'], $answer['code'], 'Simple SEO' ) ) { // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- where the site's owner sends it.
			exit;
		}
	}

	/** Whether a rule answered this request (the monitor of 404s does not count it then). */
	public static function answered(): bool {
		return self::$answered;
	}

	/** One more time a rule answered. */
	private static function count( int $id ): void {
		global $wpdb;

		$suppress = $wpdb->suppress_errors();
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET hits = hits + 1, last_hit = %s WHERE id = %d', gmdate( 'Y-m-d H:i:s' ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table's own name.
		$wpdb->suppress_errors( $suppress );
	}

	/*
	 * The rules.
	 */

	/**
	 * Add a rule or change one: from an address of this site to another address, or a code of a page
	 * gone. A rule of a page that moved (origin "moved") replaces one from the same address; a rule
	 * made by hand does not. Then rules that sent to its address send where it sends, and one that
	 * sent its target back to it is gone: chains and loops only slow search engines down.
	 *
	 * @param array<string, mixed> $rule source, target, code.
	 * @param string               $origin manual or moved.
	 * @return int|WP_Error The rule's ID.
	 */
	public static function save( array $rule, int $id = 0, string $origin = 'manual' ) {
		global $wpdb;

		$source = self::key( (string) ( $rule['source'] ?? '' ) );
		$code   = (int) ( $rule['code'] ?? 301 );
		$gone   = in_array( $code, self::GONE, true );
		$target = $gone ? '' : self::clean_target( (string) ( $rule['target'] ?? '' ) );
		$prefix = str_ends_with( $source, '/*' );
		$to     = '' === $target ? '' : self::key( rtrim( $target, '*' ) );

		$error = '';
		if ( '' === $source || '/' === $source || str_contains( $prefix ? substr( $source, 0, -2 ) : $source, '*' ) ) {
			$error = 'source';
		} elseif ( ! in_array( $code, self::CODES, true ) ) {
			$error = 'code';
		} elseif ( ! $gone && ( '' === $target || str_contains( rtrim( $target, '*' ), '*' ) ) ) {
			$error = 'target';
		} elseif ( ! $gone && str_ends_with( $target, '*' ) && ! $prefix ) {
			$error = 'star';
		} elseif ( '' !== $to && ( $to === $source || ( $prefix && str_starts_with( explode( '?', $to, 2 )[0] . '/', substr( $source, 0, -1 ) ) ) ) ) {
			// The address itself, or the path a rule of "/*" sends away from or a place under it.
			$error = 'loop';
		}
		if ( '' !== $error ) {
			return new WP_Error( 'simple_seo_redirect_' . $error, self::message( $error ) );
		}

		$table    = self::table();
		$hash     = md5( $source );
		$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE source_hash = %s", $hash ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table's own name.
		if ( $existing && $existing !== $id ) {
			if ( 'moved' !== $origin ) {
				return new WP_Error( 'simple_seo_redirect_exists', self::message( 'exists' ) );
			}
			$id = $existing;
		}
		if ( $id && ! self::row( $id ) ) {
			return new WP_Error( 'simple_seo_redirect_missing', self::message( 'missing' ) );
		}

		$data = array(
			'source_hash' => $hash,
			'source'      => $source,
			'target'      => $target,
			'code'        => $code,
		);
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		if ( $id ) {
			$saved = false !== $wpdb->update( $table, $data + ( 'moved' === $origin ? array( 'origin' => 'moved' ) : array() ), array( 'id' => $id ) );
		} else {
			$saved = (bool) $wpdb->insert(
				$table,
				$data + array(
					'origin'  => 'moved' === $origin ? 'moved' : 'manual',
					'created' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			$id    = (int) $wpdb->insert_id;
		}
		if ( ! $saved || ! $id ) {
			return new WP_Error( 'simple_seo_redirect_failed', self::message( 'failed' ) );
		}

		if ( '' !== $to && ! $prefix ) {
			foreach ( (array) $wpdb->get_results( "SELECT id, source, target FROM {$table} WHERE target <> '' AND id <> " . (int) $id, ARRAY_A ) as $other ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table's own name and a number.
				$other_to = self::key( rtrim( (string) $other['target'], '*' ) );
				if ( $other['source'] === $to && $other_to === $source ) {
					$wpdb->delete( $table, array( 'id' => (int) $other['id'] ) );
				} elseif ( $other_to === $source && ! str_ends_with( (string) $other['target'], '*' ) && self::key( $target ) !== $other['source'] ) {
					$wpdb->update( $table, array( 'target' => $target ), array( 'id' => (int) $other['id'] ) );
				}
			}
		}
		// phpcs:enable

		self::changed( array( $source ) );

		return $id;
	}

	/**
	 * Add a rule, or change one by its ID, as WP-CLI and the abilities give it: what is given (from,
	 * to, code) takes the place of what the rule had; a new one answers 301 unless told otherwise.
	 *
	 * @param array<string, mixed> $changes from, to, code.
	 * @return int|WP_Error The rule's ID.
	 */
	public static function put( array $changes, int $id = 0 ) {
		$row = $id ? self::row( $id ) : array(
			'source' => '',
			'target' => '',
			'code'   => 301,
		);
		if ( null === $row ) {
			return new WP_Error( 'simple_seo_redirect_missing', self::message( 'missing' ) );
		}

		return self::save(
			array(
				'source' => (string) ( $changes['from'] ?? $row['source'] ),
				'target' => (string) ( $changes['to'] ?? $row['target'] ),
				'code'   => (int) ( $changes['code'] ?? $row['code'] ),
			),
			$id
		);
	}

	/** Delete a rule; false when there is none. */
	public static function delete( int $id ): bool {
		global $wpdb;

		$row = self::row( $id );
		if ( ! $row ) {
			return false;
		}
		$wpdb->delete( self::table(), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		self::changed( array( (string) $row['source'] ) );

		return true;
	}

	/**
	 * The addresses some rules answer have changed: a page cache that kept their "not found" may drop it.
	 *
	 * @param string[] $sources Keys of the rules (key()).
	 */
	private static function changed( array $sources ): void {
		/**
		 * Redirects of these addresses were added, changed or deleted.
		 *
		 * @param string[] $sources Paths of the site, a path ending in "/*" for everything under it.
		 */
		do_action( 'simple_seo_redirects_changed', $sources );
	}

	/** What went wrong with a rule, for a person. */
	public static function message( string $error ): string {
		$messages = array(
			'source'  => __( 'From must be an address of this site other than its home page, such as /old-page/, or a path with everything under it, such as /old-blog/*.', 'simple-seo' ),
			'code'    => __( 'Choose what the address answers.', 'simple-seo' ),
			'target'  => __( 'To must be an address of this site from the slash after its domain, such as /new-page/, or a whole address that starts with https://.', 'simple-seo' ),
			'star'    => __( 'A * at the end of To is for a From that ends in /*: what follows that path goes after it.', 'simple-seo' ),
			'loop'    => __( 'To would send the address back to itself.', 'simple-seo' ),
			'exists'  => __( 'There is a redirect from this address already: change that one.', 'simple-seo' ),
			'missing' => __( 'This redirect is gone.', 'simple-seo' ),
			'failed'  => __( 'The redirect could not be saved.', 'simple-seo' ),
		);

		return $messages[ $error ] ?? $messages['failed'];
	}

	/**
	 * A rule by its ID.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function row( int $id ): ?array {
		global $wpdb;

		$suppress = $wpdb->suppress_errors();
		$row      = $wpdb->get_row( $wpdb->prepare( 'SELECT id, source, target, code, origin, hits, last_hit, created FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table's own name.
		$wpdb->suppress_errors( $suppress );

		return is_array( $row ) ? self::typed( $row ) : null;
	}

	/**
	 * A page of the rules, the newest first; a search looks in From and To.
	 *
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	public static function rows( string $search = '', int $page = 1, int $per_page = self::PER_PAGE ): array {
		global $wpdb;

		$table = self::table();
		$where = '1 = 1';
		if ( '' !== $search ) {
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			$where .= $wpdb->prepare( ' AND ( source LIKE %s OR target LIKE %s OR source LIKE %s )', $like, $like, '%' . $wpdb->esc_like( mb_strtolower( $search ) ) . '%' );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the table's own name and parts prepared above.
		$suppress = $wpdb->suppress_errors();
		$total    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" );
		$rows     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, source, target, code, origin, hits, last_hit, created FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, max( 0, $page - 1 ) * $per_page ), ARRAY_A );
		$wpdb->suppress_errors( $suppress );
		// phpcs:enable

		return array(
			'rows'  => array_map( array( self::class, 'typed' ), $rows ),
			'total' => $total,
		);
	}

	/**
	 * The rules from addresses kept by the monitor of 404s: address => the rule's ID.
	 *
	 * @param string[] $urls
	 * @return array<string, int>
	 */
	public static function for_addresses( array $urls ): array {
		global $wpdb;

		$keys = array();
		foreach ( $urls as $url ) {
			$key = self::key( $url );
			if ( '' !== $key ) {
				$keys[ md5( $key ) ] = $url;
			}
		}
		if ( ! $keys ) {
			return array();
		}

		$suppress = $wpdb->suppress_errors();
		$rows     = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, source_hash FROM ' . self::table() . ' WHERE source_hash IN (' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ')', array_keys( $keys ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the table's own name and one placeholder a hash.
		$wpdb->suppress_errors( $suppress );

		$found = array();
		foreach ( $rows as $row ) {
			$found[ $keys[ $row['source_hash'] ] ] = (int) $row['id'];
		}

		return $found;
	}

	/**
	 * A rule as WP-CLI and the abilities give it, From and To by those names.
	 *
	 * @param array<string, mixed> $row As row() and rows() give it, typed.
	 * @return array{id: int, from: string, to: string, code: int, origin: string, hits: int, last_hit: string, created: string}
	 */
	public static function item( array $row ): array {
		return array(
			'id'       => $row['id'],
			'from'     => $row['source'],
			'to'       => $row['target'],
			'code'     => $row['code'],
			'origin'   => $row['origin'],
			'hits'     => $row['hits'],
			'last_hit' => $row['last_hit'],
			'created'  => $row['created'],
		);
	}

	/** Why the rules answer nothing now; '' while they answer. */
	public static function idle(): string {
		if ( self::theme_rules() ) {
			return __( 'Your theme already has its own redirects, so those of Simple SEO cannot be switched on.', 'simple-seo' );
		}

		return self::active() ? '' : __( 'The redirects are switched off on the Redirects tab of the settings: no rule answers until they are switched on.', 'simple-seo' );
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function typed( array $row ): array {
		return array(
			'id'       => (int) $row['id'],
			'source'   => (string) $row['source'],
			'target'   => (string) $row['target'],
			'code'     => (int) $row['code'],
			'origin'   => (string) $row['origin'],
			'hits'     => (int) $row['hits'],
			'last_hit' => (string) ( $row['last_hit'] ?? '' ),
			'created'  => (string) $row['created'],
		);
	}

	/*
	 * Posts and terms that move.
	 */

	/** Before a published post is saved: its address. */
	public static function remember_post( int $post_id ): void {
		if ( ! self::moving() ) {
			return;
		}

		$post = get_post( $post_id );
		if ( $post instanceof WP_Post && 'publish' === $post->post_status && is_post_type_viewable( $post->post_type ) ) {
			self::$before[ 'post:' . $post_id ] = self::path( (string) get_permalink( $post ) );
		}
	}

	/** After: a post still published at another address leaves a redirect from the old one. */
	public static function post_moved( int $post_id, WP_Post $post ): void {
		$old = self::$before[ 'post:' . $post_id ] ?? '';
		unset( self::$before[ 'post:' . $post_id ] );
		if ( '' === $old || 'publish' !== $post->post_status ) {
			return;
		}

		$children = is_post_type_hierarchical( $post->post_type ) && get_posts(
			array(
				'post_type'   => $post->post_type,
				'post_parent' => $post_id,
				'post_status' => 'publish',
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
		self::moved( $old, self::path( (string) get_permalink( $post ) ), $children );
	}

	/** Before a term is saved: its address. */
	public static function remember_term( int $term_id, string $taxonomy ): void {
		if ( ! self::moving() || ! is_taxonomy_viewable( $taxonomy ) ) {
			return;
		}

		$link = get_term_link( $term_id, $taxonomy );
		if ( is_string( $link ) ) {
			self::$before[ 'term:' . $term_id ] = self::path( $link );
		}
	}

	/** After: a term at another address leaves a redirect from the old one. */
	public static function term_moved( int $term_id, int $tt_id, string $taxonomy ): void {
		$old = self::$before[ 'term:' . $term_id ] ?? '';
		unset( self::$before[ 'term:' . $term_id ] );
		if ( '' === $old ) {
			return;
		}

		$link     = get_term_link( $term_id, $taxonomy );
		$children = is_taxonomy_hierarchical( $taxonomy ) && get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'parent'     => $term_id,
				'hide_empty' => false,
				'number'     => 1,
				'fields'     => 'ids',
			)
		);
		self::moved( $old, is_string( $link ) ? self::path( $link ) : '', (bool) $children );
	}

	/**
	 * A redirect from the old address of a post or term to its new one; with pages or terms under
	 * it, everything under the old path goes under the new one as well.
	 */
	private static function moved( string $old, string $new, bool $children ): void {
		$from = self::key( $old );
		if ( '' === $new || '' === $from || '/' === $from || str_contains( $from, '?' ) || $from === self::key( $new ) ) {
			return;
		}

		self::save(
			array(
				'source' => $old,
				'target' => $new,
				'code'   => 301,
			),
			0,
			'moved'
		);
		if ( $children ) {
			self::save(
				array(
					'source' => rtrim( $from, '/' ) . '/*',
					'target' => rtrim( explode( '?', $new, 2 )[0], '/' ) . '/*',
					'code'   => 301,
				),
				0,
				'moved'
			);
		}
	}

	/*
	 * The screens.
	 */

	public static function add_admin_tab(): void {
		Simple_SEO_Admin::add_tab( 'redirects', __( 'Redirects', 'simple-seo' ), array( self::OPTION ), array( self::class, 'render_tab' ), 35, 'crawl' );
	}

	/** The page of the rules: only while they answer. */
	public static function add_menu(): void {
		if ( ! self::active() ) {
			return;
		}

		$hook = add_submenu_page(
			Simple_SEO_Admin::PAGE,
			__( 'Redirects', 'simple-seo' ),
			__( 'Redirects', 'simple-seo' ),
			Simple_SEO_Access::CAP_SETTINGS,
			self::PAGE,
			array( self::class, 'render_page' )
		);
		if ( is_string( $hook ) ) {
			self::$hook = $hook;
		}
	}

	/** The page's hook suffix; '' before the menu is built or while the redirects are off. */
	public static function hook(): string {
		return self::$hook;
	}

	/**
	 * The address of the page with what differs from its default.
	 *
	 * @param array<string, mixed> $args s, paged, edit, source.
	 */
	public static function page_url( array $args = array() ): string {
		$query = array( 'page' => self::PAGE );
		if ( '' !== (string) ( $args['s'] ?? '' ) ) {
			$query['s'] = rawurlencode( (string) $args['s'] );
		}
		if ( (int) ( $args['paged'] ?? 1 ) > 1 ) {
			$query['paged'] = (int) $args['paged'];
		}
		if ( (int) ( $args['edit'] ?? 0 ) > 0 ) {
			$query['edit'] = (int) $args['edit'];
		}
		if ( '' !== (string) ( $args['source'] ?? '' ) ) {
			$query['source'] = rawurlencode( (string) $args['source'] );
		}

		return add_query_arg( $query, admin_url( 'admin.php' ) );
	}

	public static function render_page(): void {
		if ( ! current_user_can( Simple_SEO_Access::CAP_SETTINGS ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'simple-seo' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- navigation, and a form filled again.
		$get   = wp_unslash( $_GET );
		$view  = array(
			's'     => trim( sanitize_text_field( (string) ( $get['s'] ?? '' ) ) ),
			// absint() would turn -4 into page 4.
			'paged' => max( 1, (int) ( $get['paged'] ?? 1 ) ),
		);
		$found = self::rows( $view['s'], $view['paged'] );
		$edit  = self::row( absint( $get['edit'] ?? 0 ) );
		// Addresses as typed, escaped where printed: sanitize_text_field() would drop their %XX.
		$form = array(
			'id'     => $edit ? $edit['id'] : 0,
			'source' => trim( wp_strip_all_tags( (string) ( $get['source'] ?? ( $edit['source'] ?? '' ) ) ) ),
			'target' => trim( wp_strip_all_tags( (string) ( $get['target'] ?? ( $edit['target'] ?? '' ) ) ) ),
			'code'   => (int) ( $get['code'] ?? ( $edit['code'] ?? 301 ) ),
		);
		$done  = sanitize_key( (string) ( $get['simple-seo-done'] ?? '' ) );
		$error = sanitize_key( (string) ( $get['simple-seo-error'] ?? '' ) );
		// phpcs:enable
		$nonce = self::NONCE;

		require SIMPLE_SEO_DIR . 'includes/views/redirects.php';
	}

	/** A form of the page: save a rule or delete one. */
	public static function handle(): void {
		if ( ! current_user_can( Simple_SEO_Access::CAP_SETTINGS ) || ! self::active() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'simple-seo' ), 403 );
		}
		check_admin_referer( self::NONCE );

		$input = wp_unslash( $_POST );
		$view  = array(
			's'     => sanitize_text_field( (string) ( $input['s'] ?? '' ) ),
			'paged' => max( 1, (int) ( $input['paged'] ?? 1 ) ),
		);
		$id    = absint( $input['id'] ?? 0 );

		if ( 'delete' === ( $input['do'] ?? '' ) ) {
			$url = add_query_arg( 'simple-seo-done', self::delete( $id ) ? 'deleted' : 'nothing', self::page_url( $view ) );
		} else {
			$rule  = array(
				'source' => (string) ( $input['source'] ?? '' ),
				'target' => (string) ( $input['target'] ?? '' ),
				'code'   => (int) ( $input['code'] ?? 301 ),
			);
			$saved = self::save( $rule, $id );
			if ( is_wp_error( $saved ) ) {
				$url = add_query_arg(
					array(
						'simple-seo-error' => substr( $saved->get_error_code(), strlen( 'simple_seo_redirect_' ) ),
						'target'           => rawurlencode( $rule['target'] ),
						'code'             => $rule['code'],
					),
					self::page_url( $view + array( 'edit' => $id, 'source' => $rule['source'] ) )
				);
			} else {
				$url = add_query_arg( 'simple-seo-done', $id ? 'changed' : 'added', self::page_url( $view ) );
			}
		}

		wp_safe_redirect( $url );
		exit;
	}

	public static function render_tab(): void {
		$settings = Simple_SEO_Settings::get( self::OPTION );
		$theme    = self::theme_rules();
		$active   = self::active();

		require SIMPLE_SEO_DIR . 'includes/views/tab-redirects.php';
	}
}
