<?php
/**
 * The Redirects tab: the switch of the redirects of Simple SEO and of those left by pages that
 * move. While the theme has redirects of its own, both are greyed out and say why.
 *
 * @var array{enabled: bool, moved: bool} $settings
 * @var bool                              $theme  Whether the theme has redirects of its own.
 * @var bool                              $active Whether the redirects answer.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$simple_seo_name = static fn( string $key ): string => Simple_SEO_Redirects::OPTION . '[' . $key . ']';
?>
<table class="form-table" role="presentation">
	<tbody>
		<tr>
			<th scope="row"><?php esc_html_e( 'Redirects', 'simple-seo' ); ?></th>
			<td>
				<?php if ( ! $theme ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $simple_seo_name( 'enabled' ) ); ?>" value="0">
				<?php endif; ?>
				<label><input type="checkbox" name="<?php echo esc_attr( $simple_seo_name( 'enabled' ) ); ?>" value="1"<?php checked( ! $theme && ! empty( $settings['enabled'] ) ); ?><?php disabled( $theme ); ?>> <?php esc_html_e( 'Send addresses of this site that lead nowhere where they moved', 'simple-seo' ); ?></label>
				<?php if ( $theme ) : ?>
					<p class="description simple-seo-redirects-theme"><strong><?php esc_html_e( 'Your theme already has its own redirects, so those of Simple SEO cannot be switched on.', 'simple-seo' ); ?></strong></p>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'A redirect answers only an address that opens nothing on the site (404): from one address to another, or everything under a path to the same place under another one. It can also tell search engines that a page is gone for good (410). The list of redirects is a page of the SEO menu, and the list of pages not found makes one in a click.', 'simple-seo' ); ?></p>
				<?php if ( $active && current_user_can( Simple_SEO_Access::CAP_SETTINGS ) ) : ?>
					<p><a href="<?php echo esc_url( Simple_SEO_Redirects::page_url() ); ?>"><?php esc_html_e( 'Open the list of redirects', 'simple-seo' ); ?></a></p>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Moved pages', 'simple-seo' ); ?></th>
			<td>
				<?php if ( ! $theme ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $simple_seo_name( 'moved' ) ); ?>" value="0">
				<?php endif; ?>
				<label><input type="checkbox" name="<?php echo esc_attr( $simple_seo_name( 'moved' ) ); ?>" value="1"<?php checked( ! empty( $settings['moved'] ) ); ?><?php disabled( $theme ); ?>> <?php esc_html_e( 'When the address of a published post, page or term changes, send the old address to the new one', 'simple-seo' ); ?></label>
				<p class="description"><?php esc_html_e( 'A new slug or a new parent leaves a permanent redirect (301); the pages or terms under it move with it. Only while the redirects are on.', 'simple-seo' ); ?></p>
			</td>
		</tr>
	</tbody>
</table>
