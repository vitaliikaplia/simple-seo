<?php
/**
 * WP-CLI: wp simple-seo settings — the settings file, as the tab Settings file gives and takes it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Carry the settings of Simple SEO in a JSON file: to another site, or as a copy to go back to.
 *
 * The connections of Search Console, DataForSEO and Google Ads and the IndexNow key stay with their
 * site: they are neither written to the file nor taken from one.
 *
 * ## EXAMPLES
 *
 *     $ wp simple-seo settings export settings.json
 *     $ wp simple-seo settings import settings.json --yes
 */
final class Simple_SEO_CLI_Settings {
	/**
	 * Write the settings file.
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : Where to write it. Without one, the file goes to the output.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp simple-seo settings export settings.json
	 *     $ wp simple-seo settings export > settings.json
	 *
	 * @param string[] $args
	 */
	public function export( array $args ): void {
		$file = (string) ( $args[0] ?? '' );
		if ( '' === $file ) {
			WP_CLI::line( Simple_SEO_Transfer::json() );
			return;
		}

		if ( ! wp_is_writable( dirname( $file ) ) || false === file_put_contents( $file, Simple_SEO_Transfer::json() . "\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a file named in the command.
			/* translators: %s: path of a file. */
			WP_CLI::error( sprintf( __( 'Cannot write %s.', 'simple-seo' ), $file ) );
		}
		/* translators: %s: path of a file. */
		WP_CLI::success( sprintf( __( 'The settings are in %s.', 'simple-seo' ), $file ) );
	}

	/**
	 * Replace the settings with those of a settings file.
	 *
	 * Each part of the settings the file has takes the place of this site's; a part it does not have
	 * stays as it is. Images are found in the Media Library by their files, the person of Schema by
	 * the login.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : The settings file.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp simple-seo settings import settings.json --yes
	 *
	 * @param string[]             $args
	 * @param array<string, mixed> $assoc_args
	 */
	public function import( array $args, array $assoc_args ): void {
		WP_CLI::confirm( __( 'Replace the settings of Simple SEO with those of the file?', 'simple-seo' ), $assoc_args );

		$report = Simple_SEO_Transfer::import_file( (string) ( $args[0] ?? '' ) );
		if ( is_wp_error( $report ) ) {
			WP_CLI::error( $report->get_error_message() );
		}

		$lines = Simple_SEO_Transfer::report_lines( $report );
		WP_CLI::success( (string) array_shift( $lines ) );
		foreach ( $lines as $line ) {
			WP_CLI::log( $line );
		}
	}
}
