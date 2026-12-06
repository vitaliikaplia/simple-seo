<?php
/**
 * The settings file: all the settings of Simple SEO in one JSON file, to carry them to another site
 * or keep a copy, and back — the tab Settings file in the group Plugin, and wp simple-seo settings.
 *
 * The file holds every registered row as it is stored, with wp-loc each language's copy of the rows
 * kept per language, and what the IDs in them stand for: an image by its file in the uploads, a user
 * by the login. The accounts of services stay with their site: the row of Search Console, the logins
 * of DataForSEO and Google Ads and the IndexNow key are neither written to the file nor taken from
 * one.
 *
 * An import replaces each row the file has, as a save of its tab would: over the defaults, through
 * its sanitizer. Languages go by their codes: the site's default language takes the file's row of
 * that language, or else the file's default one; another language takes the file's own row of it,
 * or none (it shows the default language's then) where the file's language had none; a language the
 * file does not have stays as it is.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Simple_SEO_Transfer {
	/** What the file says it is. */
	public const FORMAT = 'simple-seo-settings';

	/** Bigger than this, a file is not one of the settings. */
	public const MAX_SIZE = 2097152;

	/** The report of the last import, per user, until the tab shows it. */
	public const REPORT = 'simple_seo_transfer_';

	private const NONCE = 'simple_seo_transfer';

	public static function init(): void {
		add_action( 'init', array( self::class, 'add_admin_tab' ), 6 );
		add_action( 'load-toplevel_page_' . Simple_SEO_Admin::PAGE, array( self::class, 'handle' ) );
	}

	public static function add_admin_tab(): void {
		Simple_SEO_Admin::add_tab( 'transfer', __( 'Settings file', 'simple-seo' ), array(), array( self::class, 'render_tab' ), 30, 'plugin' );
	}

	/**
	 * Keys of a row that stay with the site, by row: the accounts of services, and what their forms
	 * send to change them. null: the whole row.
	 *
	 * @return array<string, string[]|null>
	 */
	public static function own(): array {
		return array(
			Simple_SEO_Search_Console::OPTION => null,
			Simple_SEO_Keywords::OPTION       => array( 'dfs_login', 'dfs_secret', 'dfs_password', 'dfs_forget', 'gads_customer', 'gads_login', 'gads_key', 'gads_json', 'gads_forget' ),
			Simple_SEO_IndexNow::OPTION       => array( 'key', 'new_key' ),
		);
	}

	/**
	 * The rows the file carries, each with whether it is kept per language.
	 *
	 * @return array<string, bool>
	 */
	public static function rows(): array {
		$own  = self::own();
		$rows = array();
		foreach ( Simple_SEO_Settings::registered() as $name => $option ) {
			if ( ! array_key_exists( $name, $own ) || null !== $own[ $name ] ) {
				$rows[ $name ] = $option['localized'];
			}
		}

		return $rows;
	}

	/**
	 * All the settings as the file holds them.
	 *
	 * @return array<string, mixed>
	 */
	public static function export(): array {
		$codes        = array_values( array_filter( Simple_SEO_WP_Loc::codes() ) );
		$settings     = array();
		$translations = array();
		$media        = array();
		$users        = array();

		// What the IDs stand for: the file of an image in the uploads, the login of a user.
		$image = static function ( $id ) use ( &$media ) {
			$file = (string) get_post_meta( absint( $id ), '_wp_attached_file', true );
			if ( '' !== $file ) {
				$media[ absint( $id ) ] = $file;
			}

			return $id;
		};
		$user  = static function ( $id ) use ( &$users ) {
			$found = get_userdata( absint( $id ) );
			if ( $found ) {
				$users[ $found->ID ] = $found->user_login;
			}

			return $id;
		};

		foreach ( self::rows() as $name => $localized ) {
			$settings[ $name ] = self::stored( $name, $name ) ?? array();
			self::references( $name, $settings[ $name ], $image, $user );

			// A language without a row of its own shows the default language's.
			foreach ( $localized ? array_slice( $codes, 1 ) : array() as $code ) {
				$row = self::stored( $name, Simple_SEO_Import_Source::language_row_name( $name, $code ) );
				if ( null !== $row ) {
					$translations[ $code ][ $name ] = $row;
					self::references( $name, $row, $image, $user );
				}
			}
		}

		return array(
			'format'       => self::FORMAT,
			'version'      => SIMPLE_SEO_VERSION,
			'site'         => home_url( '/' ),
			'exported'     => gmdate( 'c' ),
			'languages'    => $codes,
			'settings'     => $settings,
			'translations' => $translations,
			'media'        => $media,
			'users'        => $users,
		);
	}

	/** The file as text. */
	public static function json(): string {
		return (string) wp_json_encode( self::export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/** The name the file is downloaded under: the site and the day. */
	public static function file_name(): string {
		return sanitize_file_name( 'simple-seo-' . wp_parse_url( home_url( '/' ), PHP_URL_HOST ) . '-' . wp_date( 'Y-m-d' ) . '.json' );
	}

	/**
	 * Replace the settings with those of a file.
	 *
	 * @param mixed $data The file, decoded.
	 * @return array{site: string, version: string, rows: int, languages: string[], missing: string[], images: string[], users: string[]}|WP_Error
	 */
	public static function import( $data ) {
		if ( ! is_array( $data ) || self::FORMAT !== ( $data['format'] ?? null ) || ! is_array( $data['settings'] ?? null ) ) {
			return new WP_Error( 'simple_seo_format', self::refusals()['simple_seo_format'] );
		}

		$from         = array_values( array_filter( (array) ( $data['languages'] ?? array() ), static fn( $code ): bool => is_string( $code ) && '' !== $code ) );
		$translations = is_array( $data['translations'] ?? null ) ? $data['translations'] : array();
		$codes        = Simple_SEO_WP_Loc::codes();
		$report       = array(
			'site'      => is_string( $data['site'] ?? null ) ? $data['site'] : '',
			'version'   => is_string( $data['version'] ?? null ) ? $data['version'] : '',
			'rows'      => 0,
			'languages' => array(),
			// The file's default language is the site's default one, whatever its code.
			'missing'   => array_values( array_diff( array_slice( $from, 1 ), $codes ) ),
			'images'    => array(),
			'users'     => array(),
		);

		$media = is_array( $data['media'] ?? null ) ? $data['media'] : array();
		$users = is_array( $data['users'] ?? null ) ? $data['users'] : array();
		$image = static function ( $id ) use ( $media, &$report ): int {
			$file = $media[ absint( $id ) ] ?? null;
			if ( ! absint( $id ) || ! is_string( $file ) || '' === $file ) {
				return 0;
			}
			$found = self::attachment( $file, absint( $id ) );
			if ( ! $found ) {
				$report['images'][] = $file;
			}

			return $found;
		};
		$user  = static function ( $id ) use ( $users, &$report ): int {
			$login = $users[ absint( $id ) ] ?? null;
			if ( ! absint( $id ) || ! is_string( $login ) || '' === $login ) {
				return 0;
			}
			$found = get_user_by( 'login', $login );
			if ( ! $found ) {
				$report['users'][] = $login;
			}

			return $found ? (int) $found->ID : 0;
		};

		foreach ( self::rows() as $name => $localized ) {
			if ( ! array_key_exists( $name, $data['settings'] ) ) {
				continue;
			}

			$base = $data['settings'][ $name ];
			if ( $localized && '' !== $codes[0] && $codes[0] !== ( $from[0] ?? '' ) && isset( $translations[ $codes[0] ][ $name ] ) ) {
				$base = $translations[ $codes[0] ][ $name ];
			}
			self::write( $name, $name, $base, $image, $user );
			++$report['rows'];

			foreach ( $localized ? array_slice( $codes, 1 ) : array() as $code ) {
				if ( ! in_array( $code, $from, true ) ) {
					continue;
				}
				$row_name = Simple_SEO_Import_Source::language_row_name( $name, $code );
				$row      = $code === $from[0] ? $data['settings'][ $name ] : ( $translations[ $code ][ $name ] ?? null );
				if ( null === $row ) {
					delete_option( $row_name );
				} else {
					self::write( $name, $row_name, $row, $image, $user );
				}
				$report['languages'][] = $code;
			}
		}
		Simple_SEO_Settings::flush();

		$report['languages'] = array_values( array_unique( $report['languages'] ) );
		$report['images']    = array_values( array_unique( $report['images'] ) );

		return $report;
	}

	/**
	 * Import a file from the disk.
	 *
	 * @return array<string, mixed>|WP_Error The report, as import() gives it.
	 */
	public static function import_file( string $path ) {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return new WP_Error( 'simple_seo_file', self::refusals()['simple_seo_file'] );
		}
		if ( filesize( $path ) > self::MAX_SIZE ) {
			return new WP_Error( 'simple_seo_format', self::refusals()['simple_seo_format'] );
		}

		return self::import( json_decode( (string) file_get_contents( $path ), true ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
	}

	/**
	 * Import the file of the form.
	 *
	 * @param mixed $upload Its entry in $_FILES.
	 * @return array<string, mixed>|WP_Error The report, as import() gives it.
	 */
	public static function import_upload( $upload ) {
		// PHP gives a failed upload no file.
		$path = is_array( $upload ) && is_string( $upload['tmp_name'] ?? null ) ? $upload['tmp_name'] : '';
		if ( ! is_uploaded_file( $path ) ) {
			return new WP_Error( 'simple_seo_file', self::refusals()['simple_seo_file'] );
		}

		return self::import_file( $path );
	}

	/**
	 * Why a file was not taken, by the code of the error.
	 *
	 * @return array<string, string>
	 */
	public static function refusals(): array {
		return array(
			'simple_seo_file'   => __( 'Choose a settings file to import.', 'simple-seo' ),
			'simple_seo_format' => __( 'This is not a settings file of Simple SEO: nothing was changed.', 'simple-seo' ),
		);
	}

	/**
	 * The report of an import as lines, for the tab and WP-CLI.
	 *
	 * @param array<string, mixed> $report
	 * @return string[]
	 */
	public static function report_lines( array $report ): array {
		$lines = array(
			sprintf(
				/* translators: 1: address of the site the file comes from, 2: version of Simple SEO there, 3: number of parts of the settings. */
				__( 'The settings of %1$s (Simple SEO %2$s) are imported: %3$s parts.', 'simple-seo' ),
				(string) ( $report['site'] ?? '' ),
				(string) ( $report['version'] ?? '' ),
				number_format_i18n( (int) ( $report['rows'] ?? 0 ) )
			),
		);
		if ( ! empty( $report['languages'] ) ) {
			/* translators: %s: language codes. */
			$lines[] = sprintf( __( 'Also the texts of the languages: %s.', 'simple-seo' ), implode( ', ', (array) $report['languages'] ) );
		}
		if ( ! empty( $report['missing'] ) ) {
			/* translators: %s: language codes. */
			$lines[] = sprintf( __( 'Left out, as the site has no such languages: %s.', 'simple-seo' ), implode( ', ', (array) $report['missing'] ) );
		}
		if ( ! empty( $report['images'] ) ) {
			/* translators: %s: files of images. */
			$lines[] = sprintf( __( 'Images not found in the Media Library, so left empty: %s. Upload them and choose them again.', 'simple-seo' ), implode( ', ', (array) $report['images'] ) );
		}
		if ( ! empty( $report['users'] ) ) {
			/* translators: %s: user logins. */
			$lines[] = sprintf( __( 'No user with the login %s here, so the person of Schema is not chosen.', 'simple-seo' ), implode( ', ', (array) $report['users'] ) );
		}
		$lines[] = __( 'The connections of Search Console, DataForSEO and Google Ads and the IndexNow key stay as this site had them.', 'simple-seo' );

		return $lines;
	}

	/** A form of the tab: the file downloaded, or a file imported and back to the tab with the report. */
	public static function handle(): void {
		$do = isset( $_POST['simple_seo_transfer'] ) ? sanitize_key( wp_unslash( $_POST['simple_seo_transfer'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.
		if ( '' === $do || ! current_user_can( Simple_SEO_Access::CAP_SETTINGS ) ) {
			return;
		}
		check_admin_referer( self::NONCE );

		if ( 'export' === $do ) {
			self::download();
		}

		$report = self::import_upload( $_FILES['simple_seo_file'] ?? null ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- an upload, read as a settings file.
		if ( is_wp_error( $report ) ) {
			$url = add_query_arg( 'simple-seo-refused', $report->get_error_code(), Simple_SEO_Admin::url( 'transfer' ) );
		} else {
			set_transient( self::REPORT . get_current_user_id(), $report, HOUR_IN_SECONDS );
			$url = add_query_arg( 'simple-seo-imported', '1', Simple_SEO_Admin::url( 'transfer' ) );
		}
		wp_safe_redirect( $url );
		exit;
	}

	public static function render_tab(): void {
		$nonce   = self::NONCE;
		$refused = isset( $_GET['simple-seo-refused'] ) ? sanitize_key( wp_unslash( $_GET['simple-seo-refused'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a message only.
		$message = self::refusals()[ $refused ] ?? '';
		$lines   = array();
		if ( isset( $_GET['simple-seo-imported'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a message only.
			$report = get_transient( self::REPORT . get_current_user_id() );
			delete_transient( self::REPORT . get_current_user_id() );
			$lines = is_array( $report ) ? self::report_lines( $report ) : array();
		}

		require SIMPLE_SEO_DIR . 'includes/views/tab-transfer.php';
	}

	/** Send the file and end the request. */
	private static function download(): void {
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::file_name() . '"' );
		echo self::json(); // phpcs:ignore WordPress.Security.EscapeOutput -- a JSON file.
		exit;
	}

	/**
	 * A row as the file holds it: as stored, without the keys that stay with the site; null when
	 * there is none.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function stored( string $name, string $row_name ): ?array {
		$row = Simple_SEO_Import_Source::option( $row_name );

		return is_array( $row ) ? array_diff_key( $row, array_flip( self::own()[ $name ] ?? array() ) ) : null;
	}

	/**
	 * Save a row of the file as a save of its tab would: the IDs in it put right for this site, the
	 * keys that stay with the site as they are, over the defaults, through the sanitizer.
	 *
	 * @param mixed $row
	 */
	private static function write( string $name, string $row_name, $row, callable $image, callable $user ): void {
		$own  = array_flip( self::own()[ $name ] ?? array() );
		$row  = self::references( $name, array_diff_key( is_array( $row ) ? $row : array(), $own ), $image, $user );
		$kept  = array_intersect_key( Simple_SEO_Settings::get( $name ), $own );
		$clean = Simple_SEO_Settings::sanitize( $name, array_replace( Simple_SEO_Settings::defaults( $name ), $row, $kept ) );

		// On the settings page wp-loc gives get_option() the admin language's copy of a row kept per
		// language: update_option() would skip the row itself where the copy has its new value.
		$option = Simple_SEO_Settings::registered()[ $name ];
		if ( $row_name === $name && $option['localized'] ) {
			delete_option( $name );
			add_option( $name, $clean, '', $option['autoload'] );
			return;
		}
		Simple_SEO_Import_Source::save( $row_name, $clean );
	}

	/**
	 * A row with the IDs in it passed through callbacks: its images and its user.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function references( string $name, array $row, callable $image, callable $user ): array {
		if ( Simple_SEO_Social::OPTION === $name && isset( $row['default_image'] ) ) {
			$row['default_image'] = $image( $row['default_image'] );
		}
		if ( Simple_SEO_Schema::OPTION === $name && isset( $row['logo'] ) ) {
			$row['logo'] = $image( $row['logo'] );
		}
		if ( Simple_SEO_Schema::OPTION === $name && isset( $row['person'] ) ) {
			$row['person'] = $user( $row['person'] );
		}
		if ( Simple_SEO_Special::OPTION === $name ) {
			foreach ( $row as $slot => $values ) {
				if ( is_array( $values ) && isset( $values['image'] ) ) {
					$row[ $slot ]['image'] = $image( $values['image'] );
				}
			}
		}

		return $row;
	}

	/** The image of this site with a file of the uploads: the one with the same ID first. */
	private static function attachment( string $file, int $id ): int {
		global $wpdb;

		if ( 'attachment' === get_post_type( $id ) && get_post_meta( $id, '_wp_attached_file', true ) === $file ) {
			return $id;
		}

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_wp_attached_file' AND m.meta_value = %s AND p.post_type = 'attachment' ORDER BY m.post_id LIMIT 1", $file ) );
	}
}
