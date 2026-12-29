<?php
/**
 * Search Console (decisions/integrations): the data of Google Search Console in the admin — the
 * clicks, impressions, CTR and position of the site with its top queries and pages, the queries
 * close to the top and the pages losing clicks, on a page under the SEO menu; those of a post and
 * how Google indexes it (URL Inspection) in its SEO box.
 *
 * Simple SEO reads them as a service account of Google: its JSON key is pasted on the Search
 * Console tab, and the account is added to the property in Search Console as a user. The token is
 * a JWT signed with the account's private key (RS256, openssl) and exchanged at Google for an
 * access token for an hour; no library of Google. The private key is kept encrypted with a key
 * made from the salts of the site (wp-config.php), so a copy of the database alone does not give
 * it away, and it is never shown again. Google's answers are cached for some hours: Search
 * Console updates its data once a day, two or three days late.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Simple_SEO_Search_Console {
	public const OPTION = 'simple_seo_search_console';

	/** The page of the data under the SEO menu. */
	public const PAGE = 'simple-seo-search-console';

	/** Read access to Search Console, nothing else. */
	public const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';

	public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

	public const API = 'https://www.googleapis.com/webmasters/v3/';

	/** URL Inspection: how Google indexes one address of a property. */
	public const INSPECT = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

	/** Transients: the token, the properties the account sees and the answers of Google. */
	public const CACHE = 'simple_seo_gsc_';

	/** How long an answer of Google is kept, in seconds (6 hours). */
	public const TTL = 21600;

	/** How long the list of properties is kept, in seconds: an account just added shows up soon. */
	public const SITES_TTL = 600;

	/** The periods of the page, in days; the first one of them by default is 28. */
	public const PERIODS = array( 7, 28, 90 );

	public const DEFAULT_DAYS = 28;

	/** Top queries and pages of the site shown. */
	public const ROWS = 25;

	/** Top queries of a post shown. */
	public const POST_ROWS = 10;

	/** Positions close to the top, the first and the last: the end of the first page of results and the second one. */
	public const NEAR = array( 8, 20 );

	/** Rows asked for to pick a list from: the pages of a period, the queries of a post. */
	public const POOL = 1000;

	/** Pairs of a query and a page asked for to pick those close to the top from. */
	public const PAIRS = 5000;

	/** Search Console counts days in Pacific time. */
	private const TIMEZONE = 'America/Los_Angeles';

	private static string $hook = '';

	public static function init(): void {
		Simple_SEO_Settings::register(
			self::OPTION,
			array(
				'key'      => array(),
				'property' => '',
			),
			array( self::class, 'sanitize' ),
			false
		);

		add_action( 'rest_api_init', array( self::class, 'register_route' ) );

		if ( is_admin() ) {
			add_action( 'init', array( self::class, 'add_admin_tab' ), 6 );
			// After the bulk editing (20): the menu lists the pages in the order they are added.
			add_action( 'admin_menu', array( self::class, 'add_menu' ), 21 );
		}
	}

	public static function add_admin_tab(): void {
		Simple_SEO_Admin::add_tab(
			'search-console',
			__( 'Search Console', 'simple-seo' ),
			array( self::OPTION ),
			array( self::class, 'render_tab' ),
			20,
			'services',
			static fn(): array => array(
				'connection' => __( 'Connection', 'simple-seo' ),
				'how'        => __( 'How to connect', 'simple-seo' ),
			)
		);
	}

	public static function add_menu(): void {
		$hook = add_submenu_page(
			Simple_SEO_Admin::PAGE,
			__( 'Search Console', 'simple-seo' ),
			__( 'Search Console', 'simple-seo' ),
			Simple_SEO_Access::CAP_REPORTS,
			self::PAGE,
			array( self::class, 'render_page' )
		);
		if ( is_string( $hook ) ) {
			self::$hook = $hook;
		}
	}

	/** The admin page's hook suffix; '' before the menu is built. */
	public static function hook(): string {
		return self::$hook;
	}

	/*
	 * The key.
	 */

	/**
	 * The settings as the form sends them: a new key (the JSON file of the service account) or
	 * none, the box that removes the saved key, and the property. A key that cannot be used is
	 * refused with a message and the saved one stays.
	 *
	 * @param array<string, mixed> $input
	 * @return array{key: array<string, string>, property: string}
	 */
	public static function sanitize( array $input ): array {
		$old   = Simple_SEO_Settings::get( self::OPTION );
		$clean = array(
			'key'      => self::stored_key( $old['key'] ?? array() ),
			'property' => self::clean_property( $input['property'] ?? ( $old['property'] ?? '' ) ),
		);

		// The row as it is stored: add_option() sanitizes it once more after update_option() did.
		if ( isset( $input['key'] ) && is_array( $input['key'] ) ) {
			$clean['key'] = self::stored_key( $input['key'] );

			return $clean;
		}

		if ( ! empty( $input['forget'] ) ) {
			$clean['key'] = array();
		}

		$json = isset( $input['json'] ) && is_string( $input['json'] ) ? trim( $input['json'] ) : '';
		if ( '' !== $json ) {
			$key = self::read_key( $json );
			if ( is_wp_error( $key ) ) {
				add_settings_error( self::OPTION, $key->get_error_code(), $key->get_error_message() );
			} else {
				$clean['key'] = $key;
			}
		}

		return $clean;
	}

	/**
	 * The key as it is kept: the email and project of the account, the ID of the key and the
	 * private key encrypted; [] for anything else.
	 *
	 * @param mixed $key
	 * @return array<string, string>
	 */
	private static function stored_key( $key ): array {
		if ( ! is_array( $key ) || ! is_string( $key['email'] ?? null ) || ! is_string( $key['secret'] ?? null ) || '' === $key['secret'] || ! is_email( $key['email'] ) ) {
			return array();
		}

		return array(
			'email'   => $key['email'],
			'project' => is_string( $key['project'] ?? null ) ? sanitize_text_field( $key['project'] ) : '',
			'id'      => is_string( $key['id'] ?? null ) ? sanitize_text_field( $key['id'] ) : '',
			'secret'  => $key['secret'],
		);
	}

	/**
	 * Read the JSON key of a service account: the email of the account and its private key, which
	 * must be readable, encrypted for keeping.
	 *
	 * @return array<string, string>|WP_Error
	 */
	public static function read_key( string $json ) {
		if ( ! function_exists( 'openssl_sign' ) ) {
			return new WP_Error( 'simple_seo_gsc_openssl', __( 'The PHP of this server has no openssl extension: Simple SEO cannot sign in to Google without it.', 'simple-seo' ) );
		}

		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'simple_seo_gsc_json', __( 'The key is not JSON: paste the whole content of the file Google gave.', 'simple-seo' ) );
		}
		if ( 'service_account' !== ( $data['type'] ?? '' ) ) {
			return new WP_Error( 'simple_seo_gsc_type', __( 'This is not the key of a service account: create a key of the service account as a JSON file.', 'simple-seo' ) );
		}

		$email   = is_string( $data['client_email'] ?? null ) ? trim( $data['client_email'] ) : '';
		$private = is_string( $data['private_key'] ?? null ) ? $data['private_key'] : '';
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'simple_seo_gsc_email', __( 'The key has no email of the service account (client_email).', 'simple-seo' ) );
		}
		if ( '' === $private || false === openssl_pkey_get_private( $private ) ) {
			self::clear_openssl_errors();
			return new WP_Error( 'simple_seo_gsc_private', __( 'The private key in the file cannot be read (private_key): create a new key and paste the file as it is.', 'simple-seo' ) );
		}

		$secret = self::encrypt( $private );
		if ( '' === $secret ) {
			return new WP_Error( 'simple_seo_gsc_encrypt', __( 'The key cannot be kept encrypted on this server.', 'simple-seo' ) );
		}

		return array(
			'email'   => $email,
			'project' => is_string( $data['project_id'] ?? null ) ? sanitize_text_field( $data['project_id'] ) : '',
			'id'      => is_string( $data['private_key_id'] ?? null ) ? sanitize_text_field( $data['private_key_id'] ) : '',
			'secret'  => $secret,
		);
	}

	/**
	 * A property of Search Console: a domain (sc-domain:example.com) or an address prefix ending
	 * with a slash; '' for anything else.
	 *
	 * @param mixed $value
	 */
	public static function clean_property( $value ): string {
		$value = is_string( $value ) ? trim( $value ) : '';

		if ( preg_match( '/^sc-domain:([a-z0-9][a-z0-9.\-]*\.[a-z0-9\-]+)$/i', $value, $match ) ) {
			return 'sc-domain:' . strtolower( $match[1] );
		}
		if ( preg_match( '#^https?://[a-z0-9.\-]+(?::\d+)?/[^\s"\'<>]*$#i', $value ) && str_ends_with( $value, '/' ) ) {
			return $value;
		}

		return '';
	}

	/** Whether a key is saved. */
	public static function connected(): bool {
		return array() !== self::stored_key( Simple_SEO_Settings::value( self::OPTION, 'key' ) );
	}

	/** The email of the service account; '' without a key. */
	public static function account(): string {
		return self::stored_key( Simple_SEO_Settings::value( self::OPTION, 'key' ) )['email'] ?? '';
	}

	/** What changes with the key: a new key gets a new token and new answers. */
	private static function fingerprint(): string {
		$key = self::stored_key( Simple_SEO_Settings::value( self::OPTION, 'key' ) );

		return md5( implode( '|', $key ) );
	}

	/*
	 * Encryption of what is kept: AES-256-GCM with a key made from the salts of the site.
	 */

	private static function cipher_key(): string {
		return hash_hmac( 'sha256', 'simple-seo-search-console', wp_salt( 'secure_auth' ), true );
	}

	public static function encrypt( string $text ): string {
		$iv   = random_bytes( 12 );
		$tag  = '';
		$data = openssl_encrypt( $text, 'aes-256-gcm', self::cipher_key(), OPENSSL_RAW_DATA, $iv, $tag );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary kept as text.
		return false === $data ? '' : base64_encode( $iv . $tag . $data );
	}

	/** The text, or '' when it cannot be decrypted (other salts, a changed value). */
	public static function decrypt( string $secret ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary kept as text.
		$raw = base64_decode( $secret, true );
		if ( false === $raw || strlen( $raw ) <= 28 ) {
			return '';
		}

		$text = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::cipher_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );

		return false === $text ? '' : $text;
	}

	private static function clear_openssl_errors(): void {
		while ( false !== openssl_error_string() ) {
			// Read out, so the next openssl call does not report them.
		}
	}

	/*
	 * Google.
	 */

	/**
	 * A JWT signed with RS256.
	 *
	 * @param array<string, mixed> $claims
	 * @return string|WP_Error
	 */
	public static function jwt( array $claims, string $private_key, string $key_id = '' ) {
		$header = array(
			'alg' => 'RS256',
			'typ' => 'JWT',
		);
		if ( '' !== $key_id ) {
			$header['kid'] = $key_id;
		}

		$input     = self::base64url( (string) wp_json_encode( $header, JSON_UNESCAPED_SLASHES ) ) . '.' . self::base64url( (string) wp_json_encode( $claims, JSON_UNESCAPED_SLASHES ) );
		$signature = '';
		$pkey      = openssl_pkey_get_private( $private_key );
		if ( false === $pkey || ! openssl_sign( $input, $signature, $pkey, OPENSSL_ALGO_SHA256 ) ) {
			self::clear_openssl_errors();
			return new WP_Error( 'simple_seo_gsc_sign', __( 'The private key cannot sign the request to Google: paste the key again.', 'simple-seo' ) );
		}

		return $input . '.' . self::base64url( $signature );
	}

	private static function base64url( string $data ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the encoding of a JWT.
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/**
	 * An access token of the service account: kept (encrypted) until shortly before it ends.
	 *
	 * @return string|WP_Error
	 */
	public static function token() {
		$key = self::stored_key( Simple_SEO_Settings::value( self::OPTION, 'key' ) );
		if ( ! $key ) {
			return new WP_Error( 'simple_seo_gsc_no_key', __( 'Search Console is not connected.', 'simple-seo' ) );
		}

		$cache = self::CACHE . 'token';
		$saved = get_transient( $cache );
		if ( is_array( $saved ) && self::fingerprint() === ( $saved['for'] ?? '' ) ) {
			$token = self::decrypt( (string) ( $saved['token'] ?? '' ) );
			if ( '' !== $token ) {
				return $token;
			}
		}

		$private = self::decrypt( $key['secret'] );
		if ( '' === $private ) {
			return new WP_Error( 'simple_seo_gsc_secret', __( 'The saved key cannot be read: the keys and salts of the site in wp-config.php have changed since. Paste the key again.', 'simple-seo' ) );
		}

		$now = time();
		$jwt = self::jwt(
			array(
				'iss'   => $key['email'],
				'scope' => self::SCOPE,
				'aud'   => self::TOKEN_URL,
				'iat'   => $now,
				'exp'   => $now + HOUR_IN_SECONDS,
			),
			$private,
			$key['id']
		);
		if ( is_wp_error( $jwt ) ) {
			return $jwt;
		}

		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 15,
				'body'    => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::network_error( $response );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) || ! is_string( $data['access_token'] ?? null ) || '' === $data['access_token'] ) {
			$why = is_array( $data ) ? (string) ( $data['error_description'] ?? ( $data['error'] ?? '' ) ) : '';

			return new WP_Error(
				'simple_seo_gsc_token',
				/* translators: %s: what Google answered. */
				sprintf( __( 'Google did not let the service account in (%s): check that its key is not deleted in Google Cloud, or paste a new one.', 'simple-seo' ), '' !== $why ? $why : (string) $code )
			);
		}

		set_transient(
			$cache,
			array(
				'for'   => self::fingerprint(),
				'token' => self::encrypt( $data['access_token'] ),
			),
			max( 60, (int) ( $data['expires_in'] ?? HOUR_IN_SECONDS ) - 120 )
		);

		return $data['access_token'];
	}

	/**
	 * A request to the API of Search Console: a path under API, or an address of its own.
	 *
	 * @param array<string, mixed>|null $body
	 * @return array<string, mixed>|WP_Error
	 */
	public static function api( string $method, string $path, ?array $body = null ) {
		$token = self::token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = (string) wp_json_encode( $body, JSON_UNESCAPED_SLASHES );
		}

		$response = wp_remote_request( str_starts_with( $path, 'https://' ) ? $path : self::API . $path, $args );
		if ( is_wp_error( $response ) ) {
			return self::network_error( $response );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 === $code && is_array( $data ) ) {
			return $data;
		}

		if ( 401 === $code ) {
			// The token was taken back: the next request asks for a new one.
			delete_transient( self::CACHE . 'token' );
		}
		$message = is_array( $data ) && is_array( $data['error'] ?? null ) ? (string) ( $data['error']['message'] ?? '' ) : '';

		return new WP_Error( 'simple_seo_gsc_' . $code, self::explain( $code, $message ), array( 'status' => $code ) );
	}

	/** What an answer of Search Console that is no data means, and what to do. */
	private static function explain( int $code, string $message ): string {
		if ( 403 === $code && preg_match( '/has not been used|is disabled|SERVICE_DISABLED/i', $message ) ) {
			return __( 'The Google Search Console API is off in the project of the service account: turn it on in Google Cloud (APIs and services, Library), wait a few minutes and open this page again.', 'simple-seo' );
		}
		if ( 403 === $code ) {
			/* translators: %s: email of the service account. */
			return sprintf( __( 'The service account has no access to the property: in Search Console, add %s as a user of the property (Settings, Users and permissions; Restricted is enough).', 'simple-seo' ), self::account() );
		}
		if ( 404 === $code ) {
			return __( 'Search Console has no such property: choose another one on the Search Console tab of the settings.', 'simple-seo' );
		}
		if ( 429 === $code ) {
			return __( 'Google asks to wait: too many requests. Open this page again in a few minutes.', 'simple-seo' );
		}

		/* translators: 1: HTTP status, 2: what Google said. */
		return sprintf( __( 'Search Console answered %1$s: %2$s', 'simple-seo' ), (string) $code, '' !== $message ? $message : '—' );
	}

	private static function network_error( WP_Error $error ): WP_Error {
		/* translators: %s: the error. */
		return new WP_Error( 'simple_seo_gsc_network', sprintf( __( 'Google cannot be reached from this server: %s', 'simple-seo' ), $error->get_error_message() ) );
	}

	/**
	 * The properties the service account sees, with its permission in each.
	 *
	 * @return array<string, string>|WP_Error property => permission level
	 */
	public static function sites() {
		$cache = self::CACHE . 'sites_' . self::fingerprint();
		$saved = get_transient( $cache );
		if ( is_array( $saved ) ) {
			return $saved;
		}

		$data = self::api( 'GET', 'sites' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$sites = array();
		foreach ( (array) ( $data['siteEntry'] ?? array() ) as $entry ) {
			$property   = self::clean_property( is_array( $entry ) ? ( $entry['siteUrl'] ?? '' ) : '' );
			$permission = is_array( $entry ) && is_string( $entry['permissionLevel'] ?? null ) ? $entry['permissionLevel'] : '';
			if ( '' !== $property && 'siteUnverifiedUser' !== $permission ) {
				$sites[ $property ] = $permission;
			}
		}
		ksort( $sites );
		// No list kept while it is empty: the account is about to be added somewhere.
		if ( $sites ) {
			set_transient( $cache, $sites, self::SITES_TTL );
		}

		return $sites;
	}

	/**
	 * The property of this site among some: its domain, else the address prefix of its home (with
	 * or without www, http or https), else the longest prefix the home is under; '' when none.
	 *
	 * @param string[] $properties
	 */
	public static function match( array $properties ): string {
		$home = (string) get_option( 'home' );
		$host = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return '';
		}
		$bare = preg_replace( '/^www\./', '', $host );

		foreach ( array( $bare, 'www.' . $bare ) as $domain ) {
			if ( in_array( 'sc-domain:' . $domain, $properties, true ) ) {
				return 'sc-domain:' . $domain;
			}
		}

		$found = '';
		$home  = trailingslashit( strtolower( preg_replace( '#^https?://(www\.)?#i', '', $home ) ) );
		foreach ( $properties as $property ) {
			if ( str_starts_with( $property, 'sc-domain:' ) ) {
				continue;
			}
			$prefix = strtolower( (string) preg_replace( '#^https?://(www\.)?#i', '', $property ) );
			if ( str_starts_with( $home, $prefix ) && strlen( $property ) > strlen( $found ) ) {
				$found = $property;
			}
		}

		return $found;
	}

	/**
	 * The property the data comes from: the one chosen on the tab, else the one of this site
	 * among those the account sees.
	 *
	 * @return string|WP_Error
	 */
	public static function property() {
		$saved = (string) Simple_SEO_Settings::value( self::OPTION, 'property' );
		if ( '' !== $saved ) {
			return $saved;
		}

		$sites = self::sites();
		if ( is_wp_error( $sites ) ) {
			return $sites;
		}

		$property = self::match( array_keys( $sites ) );
		if ( '' === $property ) {
			return new WP_Error(
				'simple_seo_gsc_no_property',
				/* translators: %s: email of the service account. */
				sprintf( __( 'The service account sees no property of this site: in Search Console, add %s as a user of the property of this site, or choose a property on the Search Console tab of the settings.', 'simple-seo' ), self::account() )
			);
		}

		return $property;
	}

	/**
	 * Rows of the search analytics of a property: the values of the dimensions asked for, the
	 * clicks, the impressions and the average position; kept for some hours.
	 *
	 * @param array<string, mixed> $request The body of searchAnalytics.query.
	 * @return array<int, array{keys: string[], clicks: int, impressions: int, position: float}>|WP_Error
	 */
	public static function query( string $property, array $request ) {
		return self::remember( $property . '|' . wp_json_encode( $request ), static fn() => self::fetch( $property, $request ) );
	}

	/**
	 * A value kept for some hours under a name (with the key, so a new key gets new answers),
	 * made when there is none; an error is not kept.
	 *
	 * @param callable(): (array<int|string, mixed>|WP_Error) $make
	 * @return array<int|string, mixed>|WP_Error
	 */
	private static function remember( string $name, callable $make ) {
		$cache = self::CACHE . md5( self::fingerprint() . '|' . $name );
		$saved = get_transient( $cache );
		if ( is_array( $saved ) ) {
			return $saved;
		}

		$value = $make();
		if ( is_array( $value ) ) {
			set_transient( $cache, $value, self::TTL );
		}

		return $value;
	}

	/**
	 * Rows of the search analytics of a property, asked for now.
	 *
	 * @param array<string, mixed> $request
	 * @return array<int, array{keys: string[], clicks: int, impressions: int, position: float}>|WP_Error
	 */
	private static function fetch( string $property, array $request ) {
		$data = self::api( 'POST', 'sites/' . rawurlencode( $property ) . '/searchAnalytics/query', $request );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$rows = array();
		foreach ( (array) ( $data['rows'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$rows[] = array(
				'keys'        => array_map( 'strval', array_filter( (array) ( $row['keys'] ?? array() ), 'is_scalar' ) ),
				'clicks'      => (int) ( $row['clicks'] ?? 0 ),
				'impressions' => (int) ( $row['impressions'] ?? 0 ),
				'position'    => (float) ( $row['position'] ?? 0 ),
			);
		}

		return $rows;
	}

	/*
	 * Reports.
	 */

	/** A period of the page: one of PERIODS. */
	public static function period( $days ): int {
		$days = is_numeric( $days ) ? (int) $days : 0;

		return in_array( $days, self::PERIODS, true ) ? $days : self::DEFAULT_DAYS;
	}

	/**
	 * The days of a property with data, enough for two periods: the last day Search Console has
	 * data of is the end of the period.
	 *
	 * @return array<string, array{keys: string[], clicks: int, impressions: int, position: float}>|WP_Error date => row
	 */
	private static function days( string $property, int $days ) {
		$today = new DateTimeImmutable( 'now', new DateTimeZone( self::TIMEZONE ) );
		$rows  = self::query(
			$property,
			array(
				'startDate'  => $today->modify( '-' . ( 2 * $days + 7 ) . ' days' )->format( 'Y-m-d' ),
				'endDate'    => $today->format( 'Y-m-d' ),
				'dimensions' => array( 'date' ),
				'rowLimit'   => 1000,
			)
		);
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$by_date = array();
		foreach ( $rows as $row ) {
			$date = (string) ( $row['keys'][0] ?? '' );
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				$by_date[ $date ] = $row;
			}
		}
		ksort( $by_date );

		return $by_date;
	}

	/**
	 * A period of some days ending on a day, and the one before it.
	 *
	 * @return array{start: string, end: string, previous_start: string, previous_end: string}
	 */
	public static function window( string $end, int $days ): array {
		$last = new DateTimeImmutable( $end, new DateTimeZone( 'UTC' ) );

		return array(
			'start'          => $last->modify( '-' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' ),
			'end'            => $last->format( 'Y-m-d' ),
			'previous_start' => $last->modify( '-' . ( 2 * $days - 1 ) . ' days' )->format( 'Y-m-d' ),
			'previous_end'   => $last->modify( '-' . $days . ' days' )->format( 'Y-m-d' ),
		);
	}

	/**
	 * Clicks, impressions, CTR and average position of rows: the position weighted by the
	 * impressions, as Search Console averages it.
	 *
	 * @param array<int|string, array{clicks: int, impressions: int, position: float}> $rows
	 * @return array{clicks: int, impressions: int, ctr: float, position: float}
	 */
	public static function totals( array $rows ): array {
		$clicks      = 0;
		$impressions = 0;
		$weighted    = 0.0;
		foreach ( $rows as $row ) {
			$clicks      += (int) $row['clicks'];
			$impressions += (int) $row['impressions'];
			$weighted    += (float) $row['position'] * (int) $row['impressions'];
		}

		return array(
			'clicks'      => $clicks,
			'impressions' => $impressions,
			'ctr'         => $impressions > 0 ? $clicks / $impressions : 0.0,
			'position'    => $impressions > 0 ? $weighted / $impressions : 0.0,
		);
	}

	/**
	 * The data of the site for a period: the totals of the period and of the one before it, the
	 * top queries and the top pages, the queries close to the top and the pages that lost clicks;
	 * with no rows when Search Console has no data yet.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function site_report( int $days ) {
		$days     = self::period( $days );
		$property = self::property();
		if ( is_wp_error( $property ) ) {
			return $property;
		}

		$by_date = self::days( $property, $days );
		if ( is_wp_error( $by_date ) ) {
			return $by_date;
		}
		$report = array(
			'property' => $property,
			'days'     => $days,
			'window'   => array(),
			'current'  => self::totals( array() ),
			'previous' => self::totals( array() ),
			'queries'  => array(),
			'pages'    => array(),
			'near'     => array(),
			'losing'   => array(),
		);
		if ( ! $by_date ) {
			return $report;
		}

		$window             = self::window( (string) array_key_last( $by_date ), $days );
		$report['window']   = $window;
		$report['current']  = self::totals( array_filter( $by_date, static fn( string $date ): bool => $date >= $window['start'] && $date <= $window['end'], ARRAY_FILTER_USE_KEY ) );
		$report['previous'] = self::totals( array_filter( $by_date, static fn( string $date ): bool => $date >= $window['previous_start'] && $date <= $window['previous_end'], ARRAY_FILTER_USE_KEY ) );

		$queries = self::query(
			$property,
			array(
				'startDate'  => $window['start'],
				'endDate'    => $window['end'],
				'dimensions' => array( 'query' ),
				'rowLimit'   => self::ROWS,
			)
		);
		if ( is_wp_error( $queries ) ) {
			return $queries;
		}
		// The pages of both periods, many of each: the top ones and those that lost clicks come of them.
		$pages = array();
		foreach ( array( 'now' => array( $window['start'], $window['end'] ), 'before' => array( $window['previous_start'], $window['previous_end'] ) ) as $when => $days_of ) {
			$pages[ $when ] = self::query(
				$property,
				array(
					'startDate'  => $days_of[0],
					'endDate'    => $days_of[1],
					'dimensions' => array( 'page' ),
					'rowLimit'   => self::POOL,
				)
			);
			if ( is_wp_error( $pages[ $when ] ) ) {
				return $pages[ $when ];
			}
		}
		$near = self::near( $property, $window );
		if ( is_wp_error( $near ) ) {
			return $near;
		}

		$report['queries'] = $queries;
		$report['pages']   = array_slice( $pages['now'], 0, self::ROWS );
		$report['near']    = $near;
		$report['losing']  = self::losing( $pages['now'], $pages['before'], count( $pages['now'] ) < self::POOL );

		return $report;
	}

	/**
	 * The pairs of a query and a page of the site close to the top in a period, as close_to_top()
	 * picks them; kept as picked, not as Google gives them (thousands of rows).
	 *
	 * @param array{start: string, end: string} $window
	 * @return array<int, array{keys: string[], clicks: int, impressions: int, position: float}>|WP_Error
	 */
	private static function near( string $property, array $window ) {
		$request = array(
			'startDate'  => $window['start'],
			'endDate'    => $window['end'],
			'dimensions' => array( 'query', 'page' ),
			'rowLimit'   => self::PAIRS,
		);

		return self::remember(
			'near|' . $property . '|' . wp_json_encode( $request ),
			static function () use ( $property, $request ) {
				$rows = self::fetch( $property, $request );

				return is_wp_error( $rows ) ? $rows : self::close_to_top( $rows, self::ROWS );
			}
		);
	}

	/**
	 * The rows at positions close to the top (NEAR, the position rounded as shown), the most shown
	 * first, then the most clicked: those the easiest to bring to the first page; at most some.
	 *
	 * @param array<int, array{keys: string[], clicks: int, impressions: int, position: float}> $rows
	 * @return array<int, array{keys: string[], clicks: int, impressions: int, position: float}>
	 */
	public static function close_to_top( array $rows, int $limit ): array {
		$rows = array_values(
			array_filter(
				$rows,
				static function ( array $row ): bool {
					$position = round( (float) $row['position'], 1 );

					return $position >= self::NEAR[0] && $position <= self::NEAR[1];
				}
			)
		);
		usort( $rows, static fn( array $a, array $b ): int => array( $b['impressions'], $b['clicks'] ) <=> array( $a['impressions'], $a['clicks'] ) );

		return array_slice( $rows, 0, $limit );
	}

	/**
	 * The pages that had clicks in the period before and fewer in this one, the most lost first,
	 * each with its clicks and position then and now. A page missing now had no impressions, unless
	 * the rows of now are cut short (not complete): then it may be just below them, and is left out.
	 *
	 * @param array<int, array{keys: string[], clicks: int, impressions: int, position: float}> $now
	 * @param array<int, array{keys: string[], clicks: int, impressions: int, position: float}> $before
	 * @return array<int, array{url: string, clicks: int, previous_clicks: int, impressions: int, position: float, previous_position: float}>
	 */
	public static function losing( array $now, array $before, bool $complete ): array {
		$current = array();
		foreach ( $now as $row ) {
			$current[ (string) ( $row['keys'][0] ?? '' ) ] = $row;
		}

		$lost = array();
		foreach ( $before as $row ) {
			$url  = (string) ( $row['keys'][0] ?? '' );
			$then = $current[ $url ] ?? null;
			if ( '' === $url || ( null === $then && ! $complete ) ) {
				continue;
			}
			$clicks = null !== $then ? (int) $then['clicks'] : 0;
			if ( $clicks >= $row['clicks'] ) {
				continue;
			}
			$lost[] = array(
				'url'               => $url,
				'clicks'            => $clicks,
				'previous_clicks'   => (int) $row['clicks'],
				'impressions'       => null !== $then ? (int) $then['impressions'] : 0,
				'position'          => null !== $then ? (float) $then['position'] : 0.0,
				'previous_position' => (float) $row['position'],
			);
		}
		usort( $lost, static fn( array $a, array $b ): int => array( $b['previous_clicks'] - $b['clicks'], $b['previous_clicks'] ) <=> array( $a['previous_clicks'] - $a['clicks'], $a['previous_clicks'] ) );

		return array_slice( $lost, 0, self::ROWS );
	}

	/**
	 * The address Search Console counts a post under: its own (wp-loc gives each post the address
	 * of its language, whatever language is on); '' while it is not published.
	 */
	public static function post_url( WP_Post $post ): string {
		return 'publish' === $post->post_status ? (string) get_permalink( $post ) : '';
	}

	/**
	 * The data of a post for the default period: its totals, its top queries and those close to
	 * the top.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function post_report( WP_Post $post ) {
		$url = self::post_url( $post );
		if ( '' === $url ) {
			return new WP_Error( 'simple_seo_gsc_unpublished', __( 'Search Console has data of published pages only.', 'simple-seo' ) );
		}

		$property = self::property();
		if ( is_wp_error( $property ) ) {
			return $property;
		}
		$by_date = self::days( $property, self::DEFAULT_DAYS );
		if ( is_wp_error( $by_date ) ) {
			return $by_date;
		}

		$report = array(
			'url'     => $url,
			'window'  => array(),
			'totals'  => self::totals( array() ),
			'queries' => array(),
			'near'    => array(),
		);
		if ( ! $by_date ) {
			return $report;
		}

		$window = self::window( (string) array_key_last( $by_date ), self::DEFAULT_DAYS );
		$filter = array(
			array(
				'filters' => array(
					array(
						'dimension'  => 'page',
						'operator'   => 'equals',
						'expression' => $url,
					),
				),
			),
		);
		$base   = array(
			'startDate'             => $window['start'],
			'endDate'               => $window['end'],
			'dimensionFilterGroups' => $filter,
		);

		$page = self::query( $property, $base + array( 'dimensions' => array( 'page' ), 'rowLimit' => 1 ) );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		// Many queries of the page: Google gives the most clicked first, those close to the top come of them too.
		$queries = self::query( $property, $base + array( 'dimensions' => array( 'query' ), 'rowLimit' => self::POOL ) );
		if ( is_wp_error( $queries ) ) {
			return $queries;
		}

		$report['window']  = $window;
		$report['totals']  = self::totals( $page );
		$report['queries'] = array_slice( $queries, 0, self::POST_ROWS );
		$report['near']    = self::close_to_top( $queries, self::POST_ROWS );

		return $report;
	}

	/*
	 * URL Inspection: how Google indexes a page.
	 */

	/**
	 * How Google indexes an address of the property, as inspection() reads it; Google's own texts
	 * come in the language of the user. Kept for some hours, like the rest.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function inspect( string $url ) {
		$property = self::property();
		if ( is_wp_error( $property ) ) {
			return $property;
		}

		$request = array(
			'inspectionUrl' => $url,
			'siteUrl'       => $property,
		);
		// BCP 47 of the locale of the user: its language and region, no variant (de_DE_formal is de-DE).
		if ( preg_match( '/^([a-z]{2,3})(?:_([A-Z]{2}))?/', get_user_locale(), $locale ) ) {
			$request['languageCode'] = $locale[1] . ( isset( $locale[2] ) ? '-' . $locale[2] : '' );
		}

		return self::remember(
			'inspect|' . wp_json_encode( $request ),
			static function () use ( $request ) {
				$data = self::api( 'POST', self::INSPECT, $request );

				return is_wp_error( $data ) ? $data : self::inspection( $data );
			}
		);
	}

	/**
	 * How Google indexes a published post.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function inspect_post( WP_Post $post ) {
		$url = self::post_url( $post );

		return '' === $url
			? new WP_Error( 'simple_seo_gsc_unpublished', __( 'Search Console has data of published pages only.', 'simple-seo' ) )
			: self::inspect( $url );
	}

	/**
	 * What an answer of URL Inspection says, in short: the verdict and Google's words for it, whether
	 * the page lets itself be indexed and fetched, the last crawl, the canonicals, the sitemaps and
	 * pages that lead to it, the rich results found with their problems, the link to the inspection.
	 *
	 * @param array<string, mixed> $data
	 * @return array{verdict: string, coverage: string, indexing: string, robots: string, fetch: string, crawled: string, crawled_as: string, google_canonical: string, user_canonical: string, sitemaps: string[], referring: string[], rich: array<int, array{type: string, items: int, errors: string[], warnings: string[]}>, link: string}
	 */
	public static function inspection( array $data ): array {
		$part   = static fn( $value ): array => is_array( $value ) ? $value : array();
		$text   = static fn( $value ): string => is_string( $value ) ? $value : '';
		$texts  = static fn( $value ): array => is_array( $value ) ? array_values( array_unique( array_filter( $value, static fn( $item ): bool => is_string( $item ) && '' !== $item ) ) ) : array();
		$result = $part( $data['inspectionResult'] ?? null );
		$index  = $part( $result['indexStatusResult'] ?? null );

		$rich = array();
		foreach ( $part( $part( $result['richResultsResult'] ?? null )['detectedItems'] ?? null ) as $group ) {
			$group = $part( $group );
			$type  = $text( $group['richResultType'] ?? null );
			if ( '' === $type ) {
				continue;
			}
			$items  = $part( $group['items'] ?? null );
			$issues = array(
				'ERROR'   => array(),
				'WARNING' => array(),
			);
			foreach ( $items as $item ) {
				foreach ( $part( $part( $item )['issues'] ?? null ) as $issue ) {
					$issue    = $part( $issue );
					$severity = $text( $issue['severity'] ?? null );
					$message  = $text( $issue['issueMessage'] ?? null );
					if ( isset( $issues[ $severity ] ) && '' !== $message ) {
						$issues[ $severity ][] = $message;
					}
				}
			}
			$rich[] = array(
				'type'     => $type,
				'items'    => count( $items ),
				'errors'   => array_values( array_unique( $issues['ERROR'] ) ),
				'warnings' => array_values( array_unique( $issues['WARNING'] ) ),
			);
		}

		return array(
			'verdict'          => $text( $index['verdict'] ?? null ),
			'coverage'         => $text( $index['coverageState'] ?? null ),
			'indexing'         => $text( $index['indexingState'] ?? null ),
			'robots'           => $text( $index['robotsTxtState'] ?? null ),
			'fetch'            => $text( $index['pageFetchState'] ?? null ),
			'crawled'          => $text( $index['lastCrawlTime'] ?? null ),
			'crawled_as'       => $text( $index['crawledAs'] ?? null ),
			'google_canonical' => $text( $index['googleCanonical'] ?? null ),
			'user_canonical'   => $text( $index['userCanonical'] ?? null ),
			'sitemaps'         => $texts( $index['sitemap'] ?? null ),
			'referring'        => $texts( $index['referringUrls'] ?? null ),
			'rich'             => $rich,
			'link'             => $text( $result['inspectionResultLink'] ?? null ),
		);
	}

	/*
	 * The SEO box of a post.
	 */

	public static function register_route(): void {
		register_rest_route(
			Simple_SEO_Analysis::REST_NAMESPACE,
			'/search-console/post/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'rest_post' ),
				'permission_callback' => static fn( WP_REST_Request $request ): bool => self::can_see_post( (int) $request['id'] ),
			)
		);
	}

	/** Whoever sees the data of Search Console and edits the post sees the post's. */
	public static function can_see_post( int $post_id ): bool {
		$post = get_post( $post_id );

		return $post instanceof WP_Post
			&& in_array( $post->post_type, Simple_SEO_Fields::post_types(), true )
			&& current_user_can( 'edit_post', $post_id )
			&& current_user_can( Simple_SEO_Access::CAP_REPORTS );
	}

	/** @return array{html: string} */
	public static function rest_post( WP_REST_Request $request ): array {
		return array( 'html' => self::render_post_report( get_post( (int) $request['id'] ) ) );
	}

	/**
	 * The part of the SEO box: a place the editor fills from the REST route, so Google's answer
	 * never holds up the editor; nothing when Search Console is not connected, the post is not
	 * published or the user does not see the data.
	 */
	public static function meta_box_part( WP_Post $post ): string {
		if ( ! self::connected() || '' === self::post_url( $post ) || ! self::can_see_post( (int) $post->ID ) ) {
			return '';
		}

		$data = array(
			'url'    => rest_url( Simple_SEO_Analysis::REST_NAMESPACE . '/search-console/post/' . (int) $post->ID ),
			'nonce'  => wp_create_nonce( 'wp_rest' ),
			'failed' => __( 'The data of Search Console cannot be loaded now.', 'simple-seo' ),
		);

		return sprintf(
			'<div class="simple-seo-gsc" data-simple-seo-gsc="%1$s"><div class="simple-seo-gsc-body"><p class="description">%2$s</p></div></div>',
			esc_attr( (string) wp_json_encode( $data ) ),
			esc_html__( 'Loading the data of Search Console…', 'simple-seo' )
		);
	}

	/**
	 * The data of a post as the SEO box shows it, escaped: how Google indexes it, then its clicks
	 * and queries. One error that stops both is said once.
	 */
	public static function render_post_report( WP_Post $post ): string {
		$inspection = self::inspect_post( $post );
		$report     = self::post_report( $post );
		$error      = static fn( WP_Error $error ): string => sprintf( '<p class="simple-seo-gsc-error">%s</p>', esc_html( $error->get_error_message() ) );
		if ( is_wp_error( $inspection ) && is_wp_error( $report ) && $inspection->get_error_message() === $report->get_error_message() ) {
			return $error( $report );
		}

		$html = sprintf( '<h4>%s</h4>', esc_html__( 'Indexing', 'simple-seo' ) ) . self::render_inspection( $inspection );
		if ( is_wp_error( $report ) ) {
			return $html . $error( $report );
		}
		if ( ! $report['window'] ) {
			return $html . sprintf( '<p class="description">%s</p>', esc_html__( 'Search Console has no data of the site yet.', 'simple-seo' ) );
		}

		$html .= sprintf(
			'<p class="description">%s</p>',
			/* translators: 1: first day, 2: last day. */
			esc_html( sprintf( __( 'Google search, %1$s – %2$s:', 'simple-seo' ), self::date( $report['window']['start'] ), self::date( $report['window']['end'] ) ) )
		);
		$html .= self::render_totals( $report['totals'] );

		if ( ! $report['queries'] ) {
			return $html . sprintf( '<p class="description">%s</p>', esc_html__( 'No queries of this page in these days: Google shows it to no one yet, or leaves out its rare queries.', 'simple-seo' ) );
		}
		$html .= self::render_table( $report['queries'], __( 'Query', 'simple-seo' ) );

		if ( $report['near'] ) {
			$html .= sprintf(
				'<h4>%1$s</h4><p class="description">%2$s</p>',
				esc_html__( 'Close to the top', 'simple-seo' ),
				/* translators: 1: first position, 2: last position. */
				esc_html( sprintf( __( 'Queries of this page at positions %1$s–%2$s, the most shown first: the easiest to bring to the first page of Google.', 'simple-seo' ), number_format_i18n( self::NEAR[0] ), number_format_i18n( self::NEAR[1] ) ) )
			);
			$html .= self::render_table( $report['near'], __( 'Query', 'simple-seo' ) );
		}

		return $html;
	}

	/**
	 * How Google indexes a page, escaped: the verdict in a word with Google's own words, then what
	 * is worth knowing — the last crawl, a page Google could not fetch or a rule that keeps it out,
	 * the canonical Google took, the sitemaps and pages that lead to it, the rich results found —
	 * and the way to the inspection in Search Console, where Google can be asked to crawl it again.
	 *
	 * @param array<string, mixed>|WP_Error $inspection inspection() or an error.
	 */
	public static function render_inspection( $inspection ): string {
		if ( is_wp_error( $inspection ) ) {
			return sprintf( '<p class="simple-seo-gsc-error">%s</p>', esc_html( $inspection->get_error_message() ) );
		}

		$verdicts = array(
			'PASS'    => array( 'good', __( 'In the index of Google', 'simple-seo' ) ),
			'PARTIAL' => array( 'warn', __( 'In the index of Google, with warnings', 'simple-seo' ) ),
			'FAIL'    => array( 'bad', __( 'Not in the index of Google: an error keeps it out', 'simple-seo' ) ),
			'NEUTRAL' => array( 'neutral', __( 'Not in the index of Google', 'simple-seo' ) ),
		);
		$verdict  = $verdicts[ $inspection['verdict'] ] ?? array( 'neutral', __( 'Google gave no verdict', 'simple-seo' ) );
		$link     = static fn( string $url ): string => sprintf( '<a href="%1$s" target="_blank" rel="noopener">%2$s</a>', esc_url( $url ), esc_html( self::path( $url ) ) );
		$facts    = array();

		$time = '' !== $inspection['crawled'] ? strtotime( $inspection['crawled'] ) : false;
		if ( false !== $time ) {
			$when    = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
			$crawled = array(
				/* translators: %s: date and time. */
				'MOBILE'  => __( 'Last crawled %s, as a smartphone.', 'simple-seo' ),
				/* translators: %s: date and time. */
				'DESKTOP' => __( 'Last crawled %s, as a computer.', 'simple-seo' ),
			);
			/* translators: %s: date and time. */
			$facts['crawled'] = array( '', esc_html( sprintf( $crawled[ $inspection['crawled_as'] ] ?? __( 'Last crawled %s.', 'simple-seo' ), $when ) ) );
		} else {
			$facts['crawled'] = array( '', esc_html__( 'Google has not crawled it yet.', 'simple-seo' ) );
		}

		$fetch = array(
			'SOFT_404'             => __( 'Google takes the page for one that is not there (soft 404): it has little or nothing of its own.', 'simple-seo' ),
			'BLOCKED_ROBOTS_TXT'   => __( 'Google could not fetch the page: robots.txt keeps it out.', 'simple-seo' ),
			'NOT_FOUND'            => __( 'Google could not fetch the page: it answered 404, not found.', 'simple-seo' ),
			'ACCESS_DENIED'        => __( 'Google could not fetch the page: it asks to log in (401).', 'simple-seo' ),
			'ACCESS_FORBIDDEN'     => __( 'Google could not fetch the page: access is forbidden (403).', 'simple-seo' ),
			'BLOCKED_4XX'          => __( 'Google could not fetch the page: it answered with an error 4xx.', 'simple-seo' ),
			'SERVER_ERROR'         => __( 'Google could not fetch the page: the server answered with an error 5xx.', 'simple-seo' ),
			'REDIRECT_ERROR'       => __( 'Google could not fetch the page: its redirect leads nowhere or round in a loop.', 'simple-seo' ),
			'INTERNAL_CRAWL_ERROR' => __( 'Google could not fetch the page: an error on the side of Google.', 'simple-seo' ),
			'INVALID_URL'          => __( 'Google could not fetch the page: the address is not valid.', 'simple-seo' ),
		);
		if ( isset( $fetch[ $inspection['fetch'] ] ) ) {
			$facts['fetch'] = array( 'bad', esc_html( $fetch[ $inspection['fetch'] ] ) );
		}
		if ( 'DISALLOWED' === $inspection['robots'] && 'BLOCKED_ROBOTS_TXT' !== $inspection['fetch'] ) {
			$facts['robots'] = array( 'warn', esc_html__( 'robots.txt does not let Google crawl the page.', 'simple-seo' ) );
		}
		$blocked = array(
			'BLOCKED_BY_META_TAG'    => __( 'The page asks not to be indexed: noindex in its robots meta tag.', 'simple-seo' ),
			'BLOCKED_BY_HTTP_HEADER' => __( 'The page asks not to be indexed: noindex in its X-Robots-Tag header.', 'simple-seo' ),
		);
		if ( isset( $blocked[ $inspection['indexing'] ] ) ) {
			$facts['indexing'] = array( 'warn', esc_html( $blocked[ $inspection['indexing'] ] ) );
		}

		$google = $inspection['google_canonical'];
		$user   = $inspection['user_canonical'];
		if ( '' !== $google && '' !== $user && $google !== $user ) {
			/* translators: 1: the address Google chose, 2: the address the page gives. */
			$facts['canonical'] = array( 'warn', sprintf( esc_html__( 'Google chose another canonical address, %1$s; the page gives %2$s.', 'simple-seo' ), $link( $google ), $link( $user ) ) );
		} elseif ( '' !== $google && '' === $user ) {
			/* translators: %s: the address Google chose. */
			$facts['canonical'] = array( '', sprintf( esc_html__( 'The page gives no canonical address; Google chose %s.', 'simple-seo' ), $link( $google ) ) );
		} elseif ( '' !== $google ) {
			$facts['canonical'] = array( '', esc_html__( 'Google takes the canonical address the page gives.', 'simple-seo' ) );
		}

		if ( $inspection['sitemaps'] ) {
			/* translators: %s: list of sitemaps. */
			$facts['sitemaps'] = array( '', sprintf( esc_html__( 'Sitemaps that list it: %s.', 'simple-seo' ), implode( ', ', array_map( $link, $inspection['sitemaps'] ) ) ) );
		}
		if ( $inspection['referring'] ) {
			$more  = count( $inspection['referring'] ) - 3;
			$pages = implode( ', ', array_map( $link, array_slice( $inspection['referring'], 0, 3 ) ) );
			/* translators: %s: number of pages. */
			$pages .= $more > 0 ? ' ' . esc_html( sprintf( __( 'and %s more', 'simple-seo' ), number_format_i18n( $more ) ) ) : '';
			/* translators: %s: list of pages. */
			$facts['referring'] = array( '', sprintf( esc_html__( 'Pages Google found that lead to it: %s.', 'simple-seo' ), $pages ) );
		}

		foreach ( $inspection['rich'] as $index => $rich ) {
			/* translators: 1: type of rich result, 2: number of items. */
			$text = sprintf( __( 'Rich result %1$s, items: %2$s.', 'simple-seo' ), $rich['type'], number_format_i18n( $rich['items'] ) );
			/* translators: %s: problems found. */
			$text .= $rich['errors'] ? ' ' . sprintf( __( 'Errors: %s.', 'simple-seo' ), implode( '; ', $rich['errors'] ) ) : '';
			/* translators: %s: problems found. */
			$text .= $rich['warnings'] ? ' ' . sprintf( __( 'Warnings: %s.', 'simple-seo' ), implode( '; ', $rich['warnings'] ) ) : '';

			$facts[ 'rich' . $index ] = array( $rich['errors'] ? 'bad' : ( $rich['warnings'] ? 'warn' : '' ), esc_html( $text ) );
		}

		$html = sprintf(
			'<div class="simple-seo-gsc-index is-%1$s"><p class="simple-seo-gsc-verdict"><strong>%2$s</strong>%3$s</p><ul class="simple-seo-gsc-facts">',
			esc_attr( $verdict[0] ),
			esc_html( $verdict[1] ),
			'' !== $inspection['coverage'] ? ' — ' . esc_html( $inspection['coverage'] ) : ''
		);
		foreach ( $facts as $fact ) {
			$html .= sprintf( '<li%1$s>%2$s</li>', '' !== $fact[0] ? ' class="is-' . esc_attr( $fact[0] ) . '"' : '', $fact[1] );
		}
		$html .= '</ul>';
		if ( '' !== $inspection['link'] ) {
			$html .= sprintf(
				'<p><a href="%1$s" target="_blank" rel="noopener">%2$s</a> <span class="description">%3$s</span></p>',
				esc_url( $inspection['link'] ),
				esc_html__( 'Open the inspection in Search Console', 'simple-seo' ),
				esc_html__( 'There Google can be asked to crawl the page again.', 'simple-seo' )
			);
		}

		return $html . '</div>';
	}

	/**
	 * Clicks, impressions, CTR and position; each with how it changed since the period before,
	 * when there is one.
	 *
	 * @param array{clicks: int, impressions: int, ctr: float, position: float}      $totals
	 * @param array{clicks: int, impressions: int, ctr: float, position: float}|null $previous
	 */
	public static function render_totals( array $totals, ?array $previous = null ): string {
		$items = array(
			'clicks'      => array( __( 'Clicks', 'simple-seo' ), number_format_i18n( $totals['clicks'] ) ),
			'impressions' => array( __( 'Impressions', 'simple-seo' ), number_format_i18n( $totals['impressions'] ) ),
			'ctr'         => array( __( 'CTR', 'simple-seo' ), self::percent( $totals['ctr'] ) ),
			'position'    => array( __( 'Average position', 'simple-seo' ), $totals['impressions'] > 0 ? number_format_i18n( $totals['position'], 1 ) : '—' ),
		);

		$html = '<dl class="simple-seo-gsc-totals">';
		foreach ( $items as $key => $item ) {
			$change = null !== $previous ? self::change( $key, $totals, $previous ) : null;
			$html  .= sprintf(
				'<div><dt>%1$s</dt><dd><strong>%2$s</strong>%3$s</dd></div>',
				esc_html( $item[0] ),
				esc_html( $item[1] ),
				$change ? sprintf( ' <span class="simple-seo-gsc-change is-%1$s">%2$s</span>', esc_attr( $change['rating'] ), esc_html( $change['text'] ) ) : ''
			);
		}

		return $html . '</dl>';
	}

	/**
	 * How a value changed since the period before: a share for clicks, impressions and CTR, a
	 * difference for the position, where less is better; null when there is nothing to compare.
	 *
	 * @param array{clicks: int, impressions: int, ctr: float, position: float} $now
	 * @param array{clicks: int, impressions: int, ctr: float, position: float} $before
	 * @return array{text: string, rating: string}|null
	 */
	public static function change( string $key, array $now, array $before ): ?array {
		if ( 'position' === $key ) {
			if ( $now['impressions'] <= 0 || $before['impressions'] <= 0 ) {
				return null;
			}
			$difference = round( $now['position'] - $before['position'], 1 );

			return array(
				'text'   => ( $difference > 0 ? '+' : ( $difference < 0 ? '−' : '' ) ) . number_format_i18n( abs( $difference ), 1 ),
				'rating' => $difference < 0 ? 'good' : ( $difference > 0 ? 'bad' : 'same' ),
			);
		}

		$was = (float) $before[ $key ];
		if ( $was <= 0 ) {
			return null;
		}
		$share = (int) round( ( (float) $now[ $key ] - $was ) / $was * 100 );

		return array(
			'text'   => ( $share > 0 ? '+' : ( $share < 0 ? '−' : '' ) ) . number_format_i18n( abs( $share ) ) . '%',
			'rating' => $share > 0 ? 'good' : ( $share < 0 ? 'bad' : 'same' ),
		);
	}

	/**
	 * A table of rows: what the first column holds (a query, or a page linked), with a second
	 * column of the page linked for rows of a query and a page, then clicks, impressions, CTR and
	 * position; the language of each page with wp-loc.
	 *
	 * @param array<int, array{keys: string[], clicks: int, impressions: int, position: float}> $rows
	 * @param string $second The heading of the column of pages for rows of a query and a page.
	 */
	public static function render_table( array $rows, string $heading, bool $pages = false, string $second = '' ): string {
		$languages = $pages || '' !== $second ? Simple_SEO_WP_Loc::languages() : array();
		$link      = static fn( string $url ): string => sprintf( '<a href="%1$s" target="_blank" rel="noopener">%2$s</a>', esc_url( $url ), esc_html( self::path( $url ) ) );

		$columns = array( __( 'Clicks', 'simple-seo' ), __( 'Impressions', 'simple-seo' ), __( 'CTR', 'simple-seo' ), __( 'Position', 'simple-seo' ) );

		$html  = '<table class="widefat striped simple-seo-gsc-table"><thead><tr>';
		$html .= sprintf( '<th scope="col">%s</th>', esc_html( $heading ) );
		if ( '' !== $second ) {
			$html .= sprintf( '<th scope="col">%s</th>', esc_html( $second ) );
		}
		if ( $languages ) {
			$html .= sprintf( '<th scope="col" class="simple-seo-gsc-language">%s</th>', esc_html__( 'Language', 'simple-seo' ) );
		}
		foreach ( $columns as $column ) {
			$html .= sprintf( '<th scope="col" class="num">%s</th>', esc_html( $column ) );
		}
		$html .= '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$key  = (string) ( $row['keys'][0] ?? '' );
			$page = $pages ? $key : (string) ( $row['keys'][1] ?? '' );
			$ctr  = $row['impressions'] > 0 ? $row['clicks'] / $row['impressions'] : 0.0;

			$html .= '<tr><td>' . ( $pages ? $link( $key ) : esc_html( $key ) ) . '</td>';
			if ( '' !== $second ) {
				$html .= '<td class="simple-seo-gsc-key">' . $link( $page ) . '</td>';
			}
			if ( $languages ) {
				$html .= '<td class="simple-seo-gsc-language">' . esc_html( self::language_of( $page ) ) . '</td>';
			}
			// On a phone a row is a block: the query or page, then the numbers, each named.
			foreach ( array( number_format_i18n( $row['clicks'] ), number_format_i18n( $row['impressions'] ), self::percent( $ctr ), number_format_i18n( $row['position'], 1 ) ) as $index => $value ) {
				$html .= sprintf( '<td class="num" data-label="%1$s">%2$s</td>', esc_attr( $columns[ $index ] ), esc_html( $value ) );
			}
			$html .= '</tr>';
		}

		return $html . '</tbody></table>';
	}

	/**
	 * The pages that lost clicks: each linked, with its clicks now and before, how many it lost,
	 * and its position now with how it moved; a page Google shows no more says so.
	 *
	 * @param array<int, array{url: string, clicks: int, previous_clicks: int, impressions: int, position: float, previous_position: float}> $rows
	 */
	public static function render_losing( array $rows ): string {
		$languages = Simple_SEO_WP_Loc::languages();
		$columns   = array( __( 'Clicks', 'simple-seo' ), __( 'Before', 'simple-seo' ), __( 'Lost', 'simple-seo' ), __( 'Position', 'simple-seo' ) );

		$html = sprintf( '<table class="widefat striped simple-seo-gsc-table simple-seo-gsc-losing"><thead><tr><th scope="col">%s</th>', esc_html__( 'Page', 'simple-seo' ) );
		if ( $languages ) {
			$html .= sprintf( '<th scope="col" class="simple-seo-gsc-language">%s</th>', esc_html__( 'Language', 'simple-seo' ) );
		}
		foreach ( $columns as $column ) {
			$html .= sprintf( '<th scope="col" class="num">%s</th>', esc_html( $column ) );
		}
		$html .= '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$lost  = $row['previous_clicks'] - $row['clicks'];
			$share = (int) round( $lost / $row['previous_clicks'] * 100 );
			$moved = $row['impressions'] > 0
				? self::change( 'position', $row, array( 'impressions' => 1, 'position' => $row['previous_position'] ) )
				: null;

			$html .= sprintf(
				'<tr><td><a href="%1$s" target="_blank" rel="noopener">%2$s</a>%3$s</td>',
				esc_url( $row['url'] ),
				esc_html( self::path( $row['url'] ) ),
				$row['impressions'] > 0 ? '' : sprintf( ' <span class="simple-seo-gsc-gone">%s</span>', esc_html__( 'Google shows it no more', 'simple-seo' ) )
			);
			if ( $languages ) {
				$html .= '<td class="simple-seo-gsc-language">' . esc_html( self::language_of( $row['url'] ) ) . '</td>';
			}
			$cells = array(
				esc_html( number_format_i18n( $row['clicks'] ) ),
				esc_html( number_format_i18n( $row['previous_clicks'] ) ),
				sprintf( '<span class="simple-seo-gsc-change is-bad">%s</span>', esc_html( '−' . number_format_i18n( $lost ) . ' (−' . number_format_i18n( $share ) . '%)' ) ),
				$row['impressions'] > 0
					? esc_html( number_format_i18n( $row['position'], 1 ) ) . ( $moved ? sprintf( ' <span class="simple-seo-gsc-change is-%1$s">%2$s</span>', esc_attr( $moved['rating'] ), esc_html( $moved['text'] ) ) : '' )
					: '—',
			);
			foreach ( $cells as $index => $cell ) {
				$html .= sprintf( '<td class="num" data-label="%1$s">%2$s</td>', esc_attr( $columns[ $index ] ), $cell );
			}
			$html .= '</tr>';
		}

		return $html . '</tbody></table>';
	}

	/** A share as a percent with one decimal. */
	private static function percent( float $share ): string {
		return number_format_i18n( $share * 100, 1 ) . '%';
	}

	/** A day of Search Console (Y-m-d) in the date format of the site. */
	public static function date( string $day ): string {
		$time = strtotime( $day . ' 12:00:00 UTC' );

		return false === $time ? $day : (string) wp_date( (string) get_option( 'date_format' ), $time, new DateTimeZone( 'UTC' ) );
	}

	/** An address of this site as its path, readable; other addresses whole. */
	public static function path( string $url ): string {
		$home = strtolower( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST ) );
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host || $host !== $home ) {
			return rawurldecode( $url );
		}

		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		return rawurldecode( ( '' !== $path ? $path : '/' ) . ( '' !== $query ? '?' . $query : '' ) );
	}

	/**
	 * The language of an address of this site with wp-loc: the one whose home it is under, the
	 * longest home first (the default language may have none of its own); '' without wp-loc.
	 */
	public static function language_of( string $url ): string {
		$found  = '';
		$length = 0;
		foreach ( array_keys( Simple_SEO_WP_Loc::languages() ) as $code ) {
			$home = trailingslashit( (string) apply_filters( 'wpml_home_url', '', $code ) );
			if ( '/' !== $home && str_starts_with( trailingslashit( $url ), $home ) && strlen( $home ) > $length ) {
				$found  = (string) $code;
				$length = strlen( $home );
			}
		}

		return $found;
	}

	/*
	 * The page and the tab.
	 */

	public static function render_page(): void {
		if ( ! current_user_can( Simple_SEO_Access::CAP_REPORTS ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'simple-seo' ), 403 );
		}

		$days      = self::period( isset( $_GET['days'] ) ? sanitize_text_field( wp_unslash( $_GET['days'] ) ) : self::DEFAULT_DAYS ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		$connected = self::connected();
		$report    = $connected ? self::site_report( $days ) : null;

		require SIMPLE_SEO_DIR . 'includes/views/search-console.php';
	}

	/** The address of the page for a period. */
	public static function page_url( int $days = self::DEFAULT_DAYS ): string {
		$args = array( 'page' => self::PAGE );
		if ( self::DEFAULT_DAYS !== $days ) {
			$args['days'] = $days;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	public static function render_tab(): void {
		$settings  = Simple_SEO_Settings::get( self::OPTION );
		$key       = self::stored_key( $settings['key'] ?? array() );
		$sites     = $key ? self::sites() : array();
		$automatic = is_array( $sites ) ? self::match( array_keys( $sites ) ) : '';

		require SIMPLE_SEO_DIR . 'includes/views/tab-search-console.php';
	}
}
