<?php
/**
 * Settings file tab: the settings downloaded as a file, and a file imported.
 *
 * @var string   $nonce   Nonce action of the forms.
 * @var string   $message Why the file was not taken; '' when it was or none was sent.
 * @var string[] $lines   The report of the import just done.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<?php if ( '' !== $message ) : ?>
	<div class="notice notice-error inline"><p><?php echo esc_html( $message ); ?></p></div>
<?php endif; ?>
<?php if ( $lines ) : ?>
	<div class="notice notice-success inline">
		<?php foreach ( $lines as $simple_seo_line ) : ?>
			<p><?php echo esc_html( $simple_seo_line ); ?></p>
		<?php endforeach; ?>
	</div>
<?php endif; ?>

<h2><?php esc_html_e( 'Export', 'simple-seo' ); ?></h2>
<p><?php esc_html_e( 'All the settings of Simple SEO in one JSON file, to carry them to another site or to keep a copy; with wp-loc, the texts of every language too. The connections of Search Console, DataForSEO and Google Ads and the IndexNow key are not in it: they stay with this site. The SEO fields of posts and terms, the redirects and the reports are not settings and are not in it either.', 'simple-seo' ); ?></p>
<form method="post" action="<?php echo esc_url( Simple_SEO_Admin::url( 'transfer' ) ); ?>">
	<?php wp_nonce_field( $nonce ); ?>
	<p><button type="submit" class="button" name="simple_seo_transfer" value="export"><?php esc_html_e( 'Download the settings file', 'simple-seo' ); ?></button></p>
</form>

<h2><?php esc_html_e( 'Import', 'simple-seo' ); ?></h2>
<p><?php esc_html_e( 'The settings of the file take the place of those of this site, tab by tab; a tab the file does not have stays as it is. Images are found in the Media Library by their files, the person of Schema by the login. Download the settings of this site first, to have a way back.', 'simple-seo' ); ?></p>
<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( Simple_SEO_Admin::url( 'transfer' ) ); ?>">
	<?php wp_nonce_field( $nonce ); ?>
	<p>
		<label class="screen-reader-text" for="simple-seo-file"><?php esc_html_e( 'Settings file', 'simple-seo' ); ?></label>
		<input type="file" id="simple-seo-file" name="simple_seo_file" accept=".json,application/json" required>
	</p>
	<p><button type="submit" class="button button-primary" name="simple_seo_transfer" value="import"><?php esc_html_e( 'Import the settings', 'simple-seo' ); ?></button></p>
</form>
