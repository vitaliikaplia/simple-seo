<?php
/**
 * The page "Redirects" under the SEO menu: a form that adds a rule or changes one, and the rules,
 * the newest first, with how many times each answered.
 *
 * @var array{s: string, paged: int}                               $view
 * @var array{rows: array<int, array<string, mixed>>, total: int}  $found
 * @var array{id: int, source: string, target: string, code: int}  $form  The form: a rule changed, or a new one.
 * @var string                                                     $done  What the last form did.
 * @var string                                                     $error What went wrong with the last form.
 * @var string                                                     $nonce Nonce action of the forms.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$simple_seo_codes  = array(
	301 => __( 'Moved for good (301)', 'simple-seo' ),
	302 => __( 'Moved for now (302)', 'simple-seo' ),
	307 => __( 'Moved for now, the same request (307)', 'simple-seo' ),
	308 => __( 'Moved for good, the same request (308)', 'simple-seo' ),
	410 => __( 'Gone for good (410)', 'simple-seo' ),
	451 => __( 'Unavailable for legal reasons (451)', 'simple-seo' ),
);
$simple_seo_when   = static fn( string $gmt ): string => '' === $gmt ? '—' : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $gmt . ' UTC' ) );
$simple_seo_view   = static function () use ( $view ): string {
	$fields = '';
	foreach ( array_filter( array( 's' => $view['s'], 'paged' => $view['paged'] > 1 ? (string) $view['paged'] : '' ) ) as $name => $value ) {
		$fields .= sprintf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( $name ), esc_attr( (string) $value ) );
	}

	return $fields;
};
$simple_seo_notes  = array(
	'added'   => __( 'The redirect is added.', 'simple-seo' ),
	'changed' => __( 'The redirect is saved.', 'simple-seo' ),
	'deleted' => __( 'The redirect is deleted.', 'simple-seo' ),
);
$simple_seo_pages  = (int) ceil( $found['total'] / Simple_SEO_Redirects::PER_PAGE );
$simple_seo_return = Simple_SEO_Redirects::page_url( $view );
?>
<div class="wrap simple-seo-redirects-page">
	<h1><?php esc_html_e( 'Redirects', 'simple-seo' ); ?></h1>
	<p><?php esc_html_e( 'A redirect answers an address of this site that opens nothing (404): it sends the visitor and search engines where the page moved, or tells them it is gone. An address that opens a page is not redirected while the page is there.', 'simple-seo' ); ?></p>

	<?php if ( isset( $simple_seo_notes[ $done ] ) ) : ?>
		<div class="notice notice-success inline"><p><?php echo esc_html( $simple_seo_notes[ $done ] ); ?></p></div>
	<?php endif; ?>
	<?php if ( '' !== $error ) : ?>
		<div class="notice notice-error inline"><p><?php echo esc_html( Simple_SEO_Redirects::message( $error ) ); ?></p></div>
	<?php endif; ?>

	<h2><?php echo esc_html( $form['id'] ? __( 'Change the redirect', 'simple-seo' ) : __( 'Add a redirect', 'simple-seo' ) ); ?></h2>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="simple-seo-redirects-form">
		<?php wp_nonce_field( $nonce ); ?>
		<input type="hidden" name="action" value="<?php echo esc_attr( $nonce ); ?>">
		<input type="hidden" name="do" value="save">
		<input type="hidden" name="id" value="<?php echo esc_attr( (string) $form['id'] ); ?>">
		<?php echo $simple_seo_view(); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts. ?>
		<table class="form-table" role="presentation">
			<tbody>
				<tr>
					<th scope="row"><label for="simple-seo-redirect-source"><?php esc_html_e( 'From', 'simple-seo' ); ?></label></th>
					<td>
						<input type="text" id="simple-seo-redirect-source" name="source" class="large-text code" value="<?php echo esc_attr( $form['source'] ); ?>" placeholder="/old-page/" required<?php echo '' !== $form['source'] && '' === $form['target'] && ! $form['id'] ? '' : ' autofocus'; ?>>
						<p class="description"><?php esc_html_e( 'An address of this site, from the slash after its domain. End it with /* for everything under the path: /old-blog/* answers /old-blog/ and every address under it.', 'simple-seo' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="simple-seo-redirect-target"><?php esc_html_e( 'To', 'simple-seo' ); ?></label></th>
					<td>
						<input type="text" id="simple-seo-redirect-target" name="target" class="large-text code" value="<?php echo esc_attr( $form['target'] ); ?>" placeholder="/new-page/"<?php echo '' !== $form['source'] && '' === $form['target'] && ! $form['id'] ? ' autofocus' : ''; ?>>
						<p class="description"><?php esc_html_e( 'An address of this site, such as /new-page/, or a whole address elsewhere. After a From that ends in /*, a To that ends in * gets the rest of the address: /old-blog/* to /blog/* sends /old-blog/news/ to /blog/news/. Not needed for a page gone.', 'simple-seo' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="simple-seo-redirect-code"><?php esc_html_e( 'Answer', 'simple-seo' ); ?></label></th>
					<td>
						<select id="simple-seo-redirect-code" name="code">
							<?php foreach ( $simple_seo_codes as $simple_seo_code => $simple_seo_label ) : ?>
								<option value="<?php echo esc_attr( (string) $simple_seo_code ); ?>"<?php selected( $form['code'], $simple_seo_code ); ?>><?php echo esc_html( $simple_seo_label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'For a page that moved for good, 301: search engines put the new address in place of the old one.', 'simple-seo' ); ?></p>
					</td>
				</tr>
			</tbody>
		</table>
		<p class="submit">
			<button type="submit" class="button button-primary"><?php echo esc_html( $form['id'] ? __( 'Save the redirect', 'simple-seo' ) : __( 'Add the redirect', 'simple-seo' ) ); ?></button>
			<?php if ( $form['id'] ) : ?>
				<a class="button" href="<?php echo esc_url( $simple_seo_return ); ?>"><?php esc_html_e( 'Cancel', 'simple-seo' ); ?></a>
			<?php endif; ?>
		</p>
	</form>

	<h2><?php esc_html_e( 'The redirects', 'simple-seo' ); ?></h2>
	<form method="get" class="search-form simple-seo-404-search">
		<input type="hidden" name="page" value="<?php echo esc_attr( Simple_SEO_Redirects::PAGE ); ?>">
		<p class="search-box">
			<label class="screen-reader-text" for="simple-seo-redirects-s"><?php esc_html_e( 'Search the redirects', 'simple-seo' ); ?></label>
			<input type="search" id="simple-seo-redirects-s" name="s" value="<?php echo esc_attr( $view['s'] ); ?>">
			<button type="submit" class="button"><?php esc_html_e( 'Search the redirects', 'simple-seo' ); ?></button>
		</p>
	</form>

	<?php if ( ! $found['rows'] ) : ?>
		<p class="simple-seo-404-order"><?php echo esc_html( '' !== $view['s'] ? __( 'No redirect has these words.', 'simple-seo' ) : __( 'There are no redirects yet.', 'simple-seo' ) ); ?></p>
	<?php else : ?>
		<table class="widefat striped simple-seo-404-table simple-seo-redirects-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'From', 'simple-seo' ); ?></th>
					<th scope="col"><?php esc_html_e( 'To', 'simple-seo' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Answer', 'simple-seo' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Times', 'simple-seo' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last', 'simple-seo' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'simple-seo' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $found['rows'] as $simple_seo_row ) : ?>
					<tr>
						<td>
							<code><?php echo esc_html( $simple_seo_row['source'] ); ?></code>
							<?php if ( 'moved' === $simple_seo_row['origin'] ) : ?>
								<br><span class="description"><?php esc_html_e( 'Left by a page that moved', 'simple-seo' ); ?></span>
							<?php endif; ?>
						</td>
						<td data-label="<?php esc_attr_e( 'To', 'simple-seo' ); ?>">
							<?php if ( '' === $simple_seo_row['target'] ) : ?>
								—
							<?php else : ?>
								<code><?php echo esc_html( rawurldecode( $simple_seo_row['target'] ) ); ?></code>
							<?php endif; ?>
						</td>
						<td data-label="<?php esc_attr_e( 'Answer', 'simple-seo' ); ?>"><?php echo esc_html( (string) $simple_seo_row['code'] ); ?></td>
						<td class="num" data-label="<?php esc_attr_e( 'Times', 'simple-seo' ); ?>"><?php echo esc_html( number_format_i18n( $simple_seo_row['hits'] ) ); ?></td>
						<td data-label="<?php esc_attr_e( 'Last', 'simple-seo' ); ?>"><?php echo esc_html( $simple_seo_when( $simple_seo_row['last_hit'] ) ); ?></td>
						<td class="simple-seo-404-actions">
							<a class="simple-seo-404-action" href="<?php echo esc_url( Simple_SEO_Redirects::page_url( $view + array( 'edit' => $simple_seo_row['id'] ) ) ); ?>"><?php esc_html_e( 'Change', 'simple-seo' ); ?></a>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="simple-seo-404-action">
								<?php wp_nonce_field( $nonce ); ?>
								<input type="hidden" name="action" value="<?php echo esc_attr( $nonce ); ?>">
								<input type="hidden" name="do" value="delete">
								<input type="hidden" name="id" value="<?php echo esc_attr( (string) $simple_seo_row['id'] ); ?>">
								<?php echo $simple_seo_view(); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts. ?>
								<button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Delete', 'simple-seo' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( $simple_seo_pages > 1 ) : ?>
			<div class="tablenav bottom">
				<div class="tablenav-pages">
					<?php
					echo wp_kses_post(
						(string) paginate_links(
							array(
								'base'    => str_replace( '999999999', '%#%', Simple_SEO_Redirects::page_url( array( 's' => $view['s'], 'paged' => 999999999 ) ) ),
								'format'  => '',
								'current' => $view['paged'],
								'total'   => $simple_seo_pages,
							)
						)
					);
					?>
				</div>
			</div>
		<?php endif; ?>
	<?php endif; ?>
</div>
