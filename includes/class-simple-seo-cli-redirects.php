<?php
/**
 * WP-CLI: wp simple-seo redirects — the redirects of Simple SEO, as their page in the SEO menu has
 * them, with the same checks.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * List, add, change, delete and try the redirects of Simple SEO.
 *
 * A redirect answers only an address that opens nothing on the site (404): from one address to
 * another, or everything under a path ("/old-blog/*") to the same place under another one; or it
 * tells search engines that a page is gone (410, 451). Rules may be written while the redirects
 * are switched off on the Redirects tab; they answer once the redirects are on.
 *
 * ## EXAMPLES
 *
 *     $ wp simple-seo redirects add /old-page/ /new-page/
 *     $ wp simple-seo redirects add /old-blog/* /blog/* --code=308
 *     $ wp simple-seo redirects check /old-blog/2020/post/
 */
final class Simple_SEO_CLI_Redirects {
	/**
	 * List the redirects, the newest first.
	 *
	 * Times are in UTC. The origin is manual, or moved for a redirect left by a published post, page
	 * or term whose address changed.
	 *
	 * ## OPTIONS
	 *
	 * [--search=<words>]
	 * : Only redirects with these words in From or To.
	 *
	 * [--fields=<fields>]
	 * : The fields to show, separated by commas: id, from, to, code, origin, hits, last_hit, created.
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp simple-seo redirects list --search=blog
	 *
	 * @subcommand list
	 *
	 * @param string[]             $args
	 * @param array<string, mixed> $assoc_args
	 */
	public function list_( array $args, array $assoc_args ): void {
		self::warn_if_idle();

		$found     = Simple_SEO_Redirects::rows( trim( (string) ( $assoc_args['search'] ?? '' ) ), 1, PHP_INT_MAX );
		$formatter = new WP_CLI\Formatter( $assoc_args, array( 'id', 'from', 'to', 'code', 'origin', 'hits', 'last_hit' ) );
		$formatter->display_items( array_map( array( Simple_SEO_Redirects::class, 'item' ), $found['rows'] ) );
	}

	/**
	 * Add a redirect.
	 *
	 * Rules that sent to From send where it sends afterwards (no chains), and one from To back to
	 * From is deleted (no loops).
	 *
	 * ## OPTIONS
	 *
	 * <from>
	 * : An address of this site other than its home page, such as /old-page/, or a path with
	 * everything under it, such as /old-blog/*.
	 *
	 * [<to>]
	 * : Where it sends: a path of this site, such as /new-page/, or an address that starts with
	 * https://. A * at its end, after a From that ends in /*, gets what follows that path. None for
	 * 410 and 451.
	 *
	 * [--code=<code>]
	 * : What the address answers: 301 (moved for good), 302, 307 or 308 send it to To; 410 and 451
	 * say the page is gone.
	 * ---
	 * default: 301
	 * options:
	 *   - 301
	 *   - 302
	 *   - 307
	 *   - 308
	 *   - 410
	 *   - 451
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp simple-seo redirects add /old-page/ /new-page/
	 *     $ wp simple-seo redirects add /removed/ --code=410
	 *
	 * @param string[]             $args
	 * @param array<string, mixed> $assoc_args
	 */
	public function add( array $args, array $assoc_args ): void {
		$id = self::saved(
			Simple_SEO_Redirects::put(
				array(
					'from' => (string) ( $args[0] ?? '' ),
					'to'   => (string) ( $args[1] ?? '' ),
					'code' => (int) ( $assoc_args['code'] ?? 301 ),
				)
			)
		);
		/* translators: 1: ID of a redirect, 2: the redirect, e.g. /old-page → /new-page/ (301). */
		WP_CLI::success( sprintf( __( 'Redirect %1$s added: %2$s.', 'simple-seo' ), $id, self::rule( $id ) ) );
	}

	/**
	 * Change a redirect: what is given takes the place of what it had.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The ID of the redirect.
	 *
	 * [--from=<from>]
	 * : A new From.
	 *
	 * [--to=<to>]
	 * : A new To.
	 *
	 * [--code=<code>]
	 * : A new answer.
	 * ---
	 * options:
	 *   - 301
	 *   - 302
	 *   - 307
	 *   - 308
	 *   - 410
	 *   - 451
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp simple-seo redirects update 12 --to=/newer-page/
	 *
	 * @param string[]             $args
	 * @param array<string, mixed> $assoc_args
	 */
	public function update( array $args, array $assoc_args ): void {
		$changes = array_intersect_key( $assoc_args, array_flip( array( 'from', 'to', 'code' ) ) );
		if ( ! $changes ) {
			WP_CLI::error( __( 'Nothing to change: give --from, --to or --code.', 'simple-seo' ) );
		}

		$id = self::saved( Simple_SEO_Redirects::put( $changes, absint( $args[0] ?? 0 ) ) );
		/* translators: 1: ID of a redirect, 2: the redirect, e.g. /old-page → /new-page/ (301). */
		WP_CLI::success( sprintf( __( 'Redirect %1$s changed: %2$s.', 'simple-seo' ), $id, self::rule( $id ) ) );
	}

	/**
	 * Delete redirects: their addresses open what the site has there again, or its page of a 404.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : IDs of redirects.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp simple-seo redirects delete 12 15
	 *
	 * @param string[] $args
	 */
	public function delete( array $args ): void {
		$deleted = 0;
		foreach ( $args as $id ) {
			if ( Simple_SEO_Redirects::delete( absint( $id ) ) ) {
				++$deleted;
			} else {
				/* translators: %s: ID of a redirect. */
				WP_CLI::warning( sprintf( __( 'There is no redirect %s.', 'simple-seo' ), $id ) );
			}
		}

		if ( count( $args ) !== $deleted ) {
			/* translators: 1: redirects deleted, 2: redirects named. */
			WP_CLI::error( sprintf( __( 'Redirects deleted: %1$s of %2$s.', 'simple-seo' ), number_format_i18n( $deleted ), number_format_i18n( count( $args ) ) ) );
		}
		/* translators: %s: number of redirects. */
		WP_CLI::success( sprintf( __( 'Redirects deleted: %s.', 'simple-seo' ), number_format_i18n( $deleted ) ) );
	}

	/**
	 * Say how the redirects answer an address of the site, were it not found.
	 *
	 * Exits with 1 when no redirect answers it.
	 *
	 * ## OPTIONS
	 *
	 * <address>
	 * : An address of this site, a path such as /old-blog/post/ or a whole address.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp simple-seo redirects check /old-blog/2020/post/
	 *
	 * @param string[] $args
	 */
	public function check( array $args ): void {
		self::warn_if_idle();

		$address = (string) ( $args[0] ?? '' );
		$answer  = Simple_SEO_Redirects::resolve( $address );
		if ( ! $answer ) {
			/* translators: %s: an address. */
			WP_CLI::log( sprintf( __( 'No redirect answers %s.', 'simple-seo' ), $address ) );
			WP_CLI::halt( 1 );
		}

		$from = (string) ( Simple_SEO_Redirects::row( $answer['id'] )['source'] ?? '' );
		WP_CLI::log(
			'' === $answer['location']
				/* translators: 1: an address, 2: a code such as 410, 3: ID of a redirect, 4: its From. */
				? sprintf( __( '%1$s: %2$s, by redirect %3$s from %4$s.', 'simple-seo' ), $address, $answer['code'], $answer['id'], $from )
				/* translators: 1: an address, 2: a code such as 301, 3: where it sends, 4: ID of a redirect, 5: its From. */
				: sprintf( __( '%1$s: %2$s to %3$s, by redirect %4$s from %5$s.', 'simple-seo' ), $address, $answer['code'], $answer['location'], $answer['id'], $from )
		);
	}

	/** While the rules answer nothing, a warning that says why. */
	private static function warn_if_idle(): void {
		$idle = Simple_SEO_Redirects::idle();
		if ( '' !== $idle ) {
			WP_CLI::warning( $idle );
		}
	}

	/**
	 * The ID of a rule saved; the reason as an error if it was not, a warning if it answers nothing yet.
	 *
	 * @param int|WP_Error $saved
	 */
	private static function saved( $saved ): int {
		if ( is_wp_error( $saved ) ) {
			WP_CLI::error( $saved->get_error_message() );
		}
		self::warn_if_idle();

		return (int) $saved;
	}

	/** A rule in a line: "/old-page → /new-page/ (301)", or "/gone (410)". */
	private static function rule( int $id ): string {
		$row = (array) Simple_SEO_Redirects::row( $id );

		return $row['source'] . ( '' !== $row['target'] ? ' → ' . $row['target'] : '' ) . ' (' . $row['code'] . ')';
	}
}
