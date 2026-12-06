<?php
/**
 * How a link to the page looks when it is shared on Facebook and on X, in the section Social
 * networks of the SEO block of the post editor and of the term form: the image, the title, the
 * description and the domain the page gives them (Simple_SEO_Social: its own fields, then the SEO
 * title and description; its own image, the featured image, the image of its kind of special page,
 * the default one). PHP prints it as the page is now and hands assets/js/admin.js what it needs to
 * redo it with the search result preview while the fields and the featured image change. Each
 * network decides the last details itself; the card is drawn as they show a link today. Admin only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Simple_SEO_Share {
	/** Smaller than this, the networks may show an image small. */
	public const SMALL = array( 600, 315 );

	/**
	 * The card with its switch and notes.
	 *
	 * @param WP_Post|WP_Term $object
	 */
	public static function render( string $object_type, $object ): string {
		$data         = self::data( $object_type, $object );
		$data['l10n'] = self::labels();

		$title = '' !== $data['title'] ? $data['title'] : $data['raw'];
		$image = is_array( $data['image'] ) ? $data['image']['url'] : '';
		$words = sprintf(
			'<div class="simple-seo-share-text"><div class="simple-seo-share-domain" data-simple-seo-part="domain">%1$s</div><div class="simple-seo-share-title" data-simple-seo-part="title">%2$s</div><div class="simple-seo-share-description" data-simple-seo-part="description">%3$s</div></div>',
			esc_html( $data['domain'] ),
			esc_html( $title ),
			esc_html( $data['description'] )
		);

		return sprintf(
			'<div class="simple-seo-share%1$s" data-simple-seo-share="%2$s">'
				. '<div class="simple-seo-snippet-bar"><strong>%3$s</strong>'
				. '<span class="simple-seo-snippet-views" role="group" aria-label="%3$s" hidden>'
				. '<button type="button" class="simple-seo-snippet-view simple-seo-share-network" data-simple-seo-network="facebook" aria-pressed="true">Facebook</button>'
				. '<button type="button" class="simple-seo-snippet-view simple-seo-share-network" data-simple-seo-network="x" aria-pressed="false">X</button>'
				. '</span></div>'
				. '<div class="simple-seo-share-facebook">%4$s%5$s</div>'
				. '<div class="simple-seo-share-x" hidden><div class="simple-seo-share-x-card">%6$s'
				. '<div class="simple-seo-share-summary"><span class="simple-seo-share-thumb"><span class="dashicons dashicons-media-text" aria-hidden="true"></span></span>%5$s</div>'
				. '</div><div class="simple-seo-share-from" data-simple-seo-part="from">%7$s</div></div>'
				. '<p class="simple-seo-share-notes description">%8$s</p>'
				. '</div>',
			is_array( $data['image'] ) ? ' has-image' : '',
			esc_attr( (string) wp_json_encode( $data ) ),
			esc_html( $data['l10n']['heading'] ),
			self::picture( $image, '' ),
			$words,
			self::picture( $image, sprintf( '<span class="simple-seo-share-overlay" data-simple-seo-part="title">%s</span>', esc_html( $title ) ) ),
			esc_html( sprintf( $data['l10n']['from'], $data['domain'] ) ),
			self::note( $data['from'], $data['image'], $data['l10n'] )
		);
	}

	/**
	 * What the card shows and what the browser needs to redo it, worked out in the language of the
	 * post or term, as the search result preview is.
	 *
	 * @param WP_Post|WP_Term $object
	 * @return array<string, mixed>
	 */
	public static function data( string $object_type, $object ): array {
		return (array) Simple_SEO_WP_Loc::in_object_language( $object, static fn(): array => self::build( $object_type, $object ) );
	}

	/**
	 * An image as the card draws it: the large size to show, the full size the networks get.
	 *
	 * @return array{url: string, width: int, height: int}|null
	 */
	public static function image( int $id ): ?array {
		if ( ! $id || ! wp_attachment_is_image( $id ) ) {
			return null;
		}
		$full  = wp_get_attachment_image_src( $id, 'full' );
		$shown = wp_get_attachment_image_src( $id, 'large' );
		if ( ! is_array( $full ) || empty( $full[0] ) ) {
			return null;
		}

		return array(
			'url'    => (string) ( is_array( $shown ) && ! empty( $shown[0] ) ? $shown[0] : $full[0] ),
			'width'  => (int) $full[1],
			'height' => (int) $full[2],
		);
	}

	/**
	 * The note under the card: where the image comes from and its size, or that there is none.
	 *
	 * @param array{url: string, width: int, height: int}|null $image
	 * @param array<string, string>                             $l10n
	 */
	public static function note( string $from, ?array $image, array $l10n ): string {
		if ( null === $image || '' === $from ) {
			return sprintf( '<span class="is-warning">%s</span>', esc_html( $l10n['none'] ) );
		}

		$text  = $l10n[ $from ] ?? '';
		$small = false;
		if ( $image['width'] && $image['height'] ) {
			$small = $image['width'] < self::SMALL[0] || $image['height'] < self::SMALL[1];
			$text .= ' ' . sprintf( $small ? $l10n['small'] : $l10n['size'], number_format_i18n( $image['width'] ), number_format_i18n( $image['height'] ) );
		}

		return sprintf( '<span%1$s>%2$s</span>', $small ? ' class="is-warning"' : '', esc_html( $text ) );
	}

	/** The image of a card, with what lies on it (X puts the title there). */
	private static function picture( string $url, string $overlay ): string {
		return sprintf( '<div class="simple-seo-share-image"><img src="%1$s" alt="" data-simple-seo-part="image">%2$s</div>', esc_url( $url ), $overlay );
	}

	/**
	 * @param WP_Post|WP_Term $object
	 * @return array<string, mixed>
	 */
	private static function build( string $object_type, $object ): array {
		$is_term = 'term' === $object_type && $object instanceof WP_Term;
		$context = $is_term ? Simple_SEO_Context::for_term( $object ) : Simple_SEO_Context::for_post( $object );

		// The chain of Simple_SEO_Social::image_id(), part by part: the script redoes it.
		$own      = (int) $context->field( 'og_image' );
		$featured = ! $is_term && ! $context->password_required ? (int) get_post_thumbnail_id( $object ) : 0;
		$special  = Simple_SEO_Special::image_id( Simple_SEO_Titles::template_slot( $context ) );
		$fallback = $special ? $special : (int) Simple_SEO_Settings::value( Simple_SEO_Social::OPTION, 'default_image' );

		$id = Simple_SEO_Social::image_id( $context );
		if ( ! $id ) {
			$from = '';
		} elseif ( $id === $own ) {
			$from = 'own';
		} elseif ( $id === $featured ) {
			$from = 'featured';
		} elseif ( $id === $fallback ) {
			$from = $special ? 'special' : 'default';
		} else {
			$from = 'filter';
		}

		return array(
			'title'         => Simple_SEO_Social::title( $context ),
			'description'   => Simple_SEO_Social::description( $context ),
			// Without a title of ours the networks take the page's own: close to the post's title.
			'raw'           => Simple_SEO_Variables::plain( $is_term ? (string) $object->name : (string) $object->post_title ),
			'image'         => self::image( $id ),
			'from'          => $from,
			// The saved fields, for a user the field itself is hidden from.
			'own'           => array(
				'title'       => $context->field( 'og_title' ),
				'description' => $context->field( 'og_description' ),
				'image'       => $own,
			),
			'ownImage'      => self::image( $own ),
			'featured'      => $featured,
			'featuredImage' => self::image( $featured ),
			'fallback'      => self::image( $fallback ),
			'fallbackFrom'  => $special ? 'special' : 'default',
			// A protected post shares no featured image, whatever is chosen.
			'protected'     => $context->password_required,
			'domain'        => (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ),
		);
	}

	/**
	 * Texts of the card, in the admin's language.
	 *
	 * @return array<string, string>
	 */
	private static function labels(): array {
		return array(
			'heading'  => __( 'Shared link preview', 'simple-seo' ),
			/* translators: %s: the domain of the site, as X shows it under a shared link. */
			'from'     => __( 'From %s', 'simple-seo' ),
			'own'      => __( 'Image: its own, chosen below.', 'simple-seo' ),
			'featured' => __( 'Image: the featured image.', 'simple-seo' ),
			'special'  => __( 'Image: the one of this kind of page in SEO → Settings → Special pages.', 'simple-seo' ),
			'default'  => __( 'Image: the default one from SEO → Settings → Social networks.', 'simple-seo' ),
			'filter'   => __( 'Image: chosen by the theme or a plugin.', 'simple-seo' ),
			'none'     => __( 'No image: the link is shared without a picture. Choose one below, set a featured image or a default image in SEO → Settings → Social networks.', 'simple-seo' ),
			/* translators: 1: width, 2: height, in pixels. */
			'size'     => __( '%1$s × %2$s pixels.', 'simple-seo' ),
			/* translators: 1: width, 2: height, in pixels. */
			'small'    => __( '%1$s × %2$s pixels: smaller than 600 × 315, so the networks may show it small.', 'simple-seo' ),
		);
	}
}
