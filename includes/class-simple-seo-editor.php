<?php
/**
 * SEO fields in the post editor (a meta box that works in the classic editor and in the block
 * editor, with a short panel in the block editor's sidebar and before publishing) and on the term
 * edit screen. Admin only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Simple_SEO_Editor {
	private const NONCE_ACTION = 'simple_seo_save_fields';
	private const NONCE_FIELD  = 'simple_seo_fields_nonce';
	private const INPUT        = 'simple_seo';

	/** The script of the panel in the block editor's sidebar and before publishing. */
	public const PANEL = 'simple-seo-editor-panel';

	/** @var array<string, string> The attribute of the variables of each object, for one render. */
	private static array $variables = array();

	public static function init(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add_meta_box' ), 10, 2 );
		add_action( 'save_post', array( self::class, 'save_post' ), 10, 2 );
		add_action( 'admin_init', array( self::class, 'hook_taxonomies' ) );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue_panel' ) );
	}

	/** @param mixed $post */
	public static function add_meta_box( string $post_type, $post = null ): void {
		if ( ! self::has_box( $post_type ) ) {
			return;
		}

		add_meta_box( 'simple-seo', __( 'SEO', 'simple-seo' ), array( self::class, 'render_meta_box' ), $post_type, 'normal', 'default' );
	}

	/** Whether the editor of this type of post shows the SEO block to the current user. */
	private static function has_box( string $post_type ): bool {
		return in_array( $post_type, Simple_SEO_Fields::post_types(), true ) && current_user_can( Simple_SEO_Access::CAP_FIELDS );
	}

	/**
	 * The panel of the block editor, wherever the SEO block is: in the sidebar of the post, the
	 * scores and what to fix first; before publishing, all that is bad. It shows the analysis of
	 * the SEO block (assets/js/admin.js shares it), so it sends no request of its own.
	 */
	public static function enqueue_panel(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post();
		if ( ! $screen || 'post' !== $screen->base || ! $post instanceof WP_Post || ! self::has_box( $post->post_type ) ) {
			return;
		}

		wp_enqueue_script( self::PANEL, SIMPLE_SEO_URL . 'assets/js/editor-panel.js', array( 'wp-plugins', 'wp-editor', 'wp-element', 'wp-components', 'wp-data' ), SIMPLE_SEO_VERSION, true );
		wp_add_inline_script( self::PANEL, 'var simpleSeoPanel = ' . wp_json_encode( self::panel_data( $post ) ) . ';', 'before' );
	}

	/**
	 * What the panel needs: its words, and whether the page is hidden from search engines — as
	 * saved, and the parts the panel weighs again when the choice in the SEO block changes.
	 *
	 * @return array<string, mixed>
	 */
	public static function panel_data( WP_Post $post ): array {
		$context = Simple_SEO_Context::for_post( $post );

		return array(
			'title'       => __( 'SEO', 'simple-seo' ),
			/* translators: %s: score out of 100. */
			'score'       => __( 'SEO score: %s of 100', 'simple-seo' ),
			/* translators: %s: score out of 100. */
			'readability' => __( 'Readability: %s of 100', 'simple-seo' ),
			'unscored'    => __( 'Readability: no text to check yet', 'simple-seo' ),
			'first'       => __( 'Fix first', 'simple-seo' ),
			'keyphrase'   => __( 'Set a focus keyphrase in the SEO block: the analysis then looks for it on the page.', 'simple-seo' ),
			'calm'        => __( 'Nothing to fix first. The SEO block has every check.', 'simple-seo' ),
			'ready'       => __( 'Nothing to fix before publishing.', 'simple-seo' ),
			'open'        => __( 'Open the SEO block', 'simple-seo' ),
			'index'       => array(
				'own'  => Simple_SEO_Fields::post_value( (int) $post->ID, 'index' ),
				'type' => Simple_SEO_Indexing::slot_is_noindex( Simple_SEO_Titles::slot_for( $context ) ),
				'site' => ! get_option( 'blog_public' ),
				'now'  => Simple_SEO_Indexing::is_noindex( $context ),
			),
			'hidden'      => array(
				'site'  => __( 'The whole site is hidden from search engines: Settings → Reading.', 'simple-seo' ),
				'own'   => __( 'This page is hidden from search results: noindex in its SEO block.', 'simple-seo' ),
				'type'  => __( 'Pages of this type are hidden from search results: SEO → Settings → Indexing.', 'simple-seo' ),
				'other' => __( 'This page is hidden from search results.', 'simple-seo' ),
			),
		);
	}

	/** The user setting of the sections of the SEO block this user keeps open. */
	public const OPEN = 'simple_seo_box';

	/**
	 * The section of the SEO block this user keeps open, as saved (the first that is shown opens):
	 * the one of the search at first, none for 'none'.
	 *
	 * @return string[]
	 */
	public static function open_sections(): array {
		$saved = get_user_setting( self::OPEN, false );

		return false === $saved ? array( 'search' ) : explode( '_', (string) $saved );
	}

	/**
	 * The SEO block of a post: an accordion of sections, each a group of fields, one open at a
	 * time — how the page looks in search first, its keyphrases with the analysis second, then the
	 * other groups in the order of their fields, and Search Console last.
	 */
	public static function render_meta_box( WP_Post $post ): void {
		$fields          = self::editable_fields( 'post', (int) $post->ID );
		self::$variables = array();

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		// A new post has no title yet: what it would show now says nothing.
		$preview = 'auto-draft' !== $post->post_status;

		$groups = array(
			''         => array(),
			'analysis' => array(),
		);
		foreach ( $fields as $key => $field ) {
			$groups[ (string) $field['group'] ][ $key ] = $field;
		}

		$sections = array();
		foreach ( $groups as $group => $group_fields ) {
			$html   = '';
			$filled = 0;
			foreach ( $group_fields as $key => $field ) {
				$value   = Simple_SEO_Fields::post_value( (int) $post->ID, (string) $key );
				$filled += '' !== $value ? 1 : 0;
				$html   .= self::post_field( $field, $value, $post, $preview );
			}
			if ( '' === $group ) {
				$html = Simple_SEO_Snippet::render( 'post', $post ) . $html;
			} elseif ( 'analysis' === $group ) {
				// The checks of the content, under the keyphrases they look for.
				$html .= Simple_SEO_Analysis::render( $post );
			} elseif ( 'social' === $group ) {
				// How a shared link looks, above the fields that make it.
				$html = Simple_SEO_Share::render( 'post', $post ) . $html;
			}
			$heading = '' === $group ? __( 'Search appearance', 'simple-seo' ) : Simple_SEO_Fields::group_heading( (string) $group );
			$id      = self::section_id( (string) $group );

			$sections[ $id ] = array( '' !== $heading ? $heading : __( 'Other', 'simple-seo' ), $html, $filled );
		}
		// How the page does in Google search, loaded after the editor.
		$sections['gsc'] = array( __( 'Search Console', 'simple-seo' ), Simple_SEO_Search_Console::meta_box_part( $post ), 0 );

		$open = '';
		foreach ( self::open_sections() as $one ) {
			if ( '' !== ( $sections[ $one ][1] ?? '' ) ) {
				$open = $one;
				break;
			}
		}

		echo '<div class="simple-seo-fields simple-seo-box">';
		foreach ( $sections as $id => [ $heading, $html, $filled ] ) {
			if ( '' === $html ) {
				continue;
			}
			printf(
				'<details class="simple-seo-section" name="simple-seo-box" data-simple-seo-section="%1$s"%2$s><summary><span class="simple-seo-section-title">%3$s</span>%4$s</summary><div class="simple-seo-section-body">%5$s</div></details>',
				esc_attr( $id ),
				$id === $open ? ' open' : '',
				esc_html( $heading ),
				$filled ? sprintf( '<span class="simple-seo-section-count" title="%1$s">%2$s</span>', esc_attr__( 'Fields filled in', 'simple-seo' ), esc_html( number_format_i18n( $filled ) ) ) : '',
				$html // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
			);
		}
		echo '</div>';
	}

	/** The id of a section of the SEO block: a group of fields in letters and digits ('search' for the first). */
	private static function section_id( string $group ): string {
		$id = (string) preg_replace( '/[^a-z0-9]/', '', strtolower( $group ) );

		return '' !== $id ? $id : 'search';
	}

	/**
	 * A field of the SEO block of a post: its label, the control with its buttons, the description
	 * and what the page has now, in one block the styles give one width and one spacing.
	 *
	 * @param array<string, mixed> $field
	 */
	private static function post_field( array $field, string $value, WP_Post $post, bool $preview ): string {
		$key = (string) $field['key'];
		if ( 'checkbox' === $field['type'] ) {
			$html = sprintf( '<div class="simple-seo-check">%1$s<label for="%2$s">%3$s</label></div>', self::input( $field, $value ), esc_attr( self::input_id( $key ) ), esc_html( (string) $field['label'] ) );
		} else {
			$html = sprintf( '<label class="simple-seo-label" for="%1$s">%2$s</label>', esc_attr( self::input_id( $key ) ), esc_html( (string) $field['label'] ) ) . self::input_with_mask( $field, $value, 'post', $post );
		}
		if ( '' !== (string) $field['description'] ) {
			$html .= sprintf( '<p class="description">%s</p>', esc_html( (string) $field['description'] ) );
		}
		if ( $preview ) {
			$html .= self::preview( $field, 'post', $post );
		}

		return sprintf( '<div class="simple-seo-field simple-seo-field-%1$s">%2$s</div>', esc_attr( (string) $field['type'] ), $html );
	}

	/**
	 * Save the meta box. In the block editor the meta boxes are posted separately to post.php,
	 * which runs save_post as well.
	 */
	public static function save_post( int $post_id, WP_Post $post ): void {
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		// Saving one post can save others in the same request (wp-loc syncs status and the featured
		// image across a translation group): the submitted fields belong to the edited post only.
		if ( ! isset( $_POST['post_ID'] ) || (int) $_POST['post_ID'] !== $post_id ) {
			return;
		}
		if ( ! in_array( $post->post_type, Simple_SEO_Fields::post_types(), true ) ) {
			return;
		}

		Simple_SEO_Fields::save( 'post', $post_id, self::submitted() );
	}

	/** Term screens: taxonomies exist by admin_init. */
	public static function hook_taxonomies(): void {
		foreach ( Simple_SEO_Fields::taxonomies() as $taxonomy ) {
			add_action( "{$taxonomy}_edit_form_fields", array( self::class, 'render_term_fields' ), 10, 1 );
			add_action( "edited_{$taxonomy}", array( self::class, 'save_term' ), 10, 1 );
		}
	}

	public static function render_term_fields( WP_Term $term ): void {
		$fields          = self::editable_fields( 'term', (int) $term->term_id );
		self::$variables = array();
		if ( ! $fields ) {
			return;
		}

		echo '<tr class="form-field simple-seo-heading"><th scope="row" colspan="2"><h2 style="margin:1em 0 0">' . esc_html__( 'SEO', 'simple-seo' ) . '</h2>';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '</th></tr>';
		echo '<tr class="form-field simple-seo-snippet-row"><td colspan="2" style="padding-left:0">' . Simple_SEO_Snippet::render( 'term', $term ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.

		$group = '';
		foreach ( $fields as $key => $field ) {
			$value = Simple_SEO_Fields::term_value( (int) $term->term_id, $key );
			if ( $group !== $field['group'] ) {
				$group   = (string) $field['group'];
				$heading = Simple_SEO_Fields::group_heading( $group );
				if ( '' !== $heading ) {
					printf( '<tr class="form-field"><th scope="row" colspan="2"><h3 style="margin:.5em 0 0">%s</h3></th></tr>', esc_html( $heading ) );
				}
				if ( 'social' === $group ) {
					echo '<tr class="form-field simple-seo-share-row"><td colspan="2" style="padding-left:0">' . Simple_SEO_Share::render( 'term', $term ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
				}
			}
			printf( '<tr class="form-field"><th scope="row"><label for="%s">%s</label></th><td>', esc_attr( self::input_id( $key ) ), esc_html( (string) $field['label'] ) );
			echo self::input_with_mask( $field, $value, 'term', $term ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
			if ( '' !== (string) $field['description'] ) {
				printf( '<p class="description">%s</p>', esc_html( (string) $field['description'] ) );
			}
			echo self::preview( $field, 'term', $term ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
			echo '</td></tr>';
		}
	}

	/** Quick edit and other term updates carry no nonce of ours and change nothing. */
	public static function save_term( int $term_id ): void {
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		// As with posts: only the term whose form was submitted.
		if ( ! isset( $_POST['tag_ID'] ) || (int) $_POST['tag_ID'] !== $term_id ) {
			return;
		}

		Simple_SEO_Fields::save( 'term', $term_id, self::submitted() );
	}

	/** @return array<string, array<string, mixed>> */
	private static function editable_fields( string $object_type, int $object_id ): array {
		$user_id = get_current_user_id();

		return array_filter(
			Simple_SEO_Fields::all( $object_type ),
			static fn( array $field ): bool => Simple_SEO_Fields::user_can_edit( $user_id, $object_type, $object_id, (string) $field['key'] )
		);
	}

	/** @return array<string, mixed> */
	private static function submitted(): array {
		// Each value is sanitized by its field in Simple_SEO_Fields::save().
		$input = isset( $_POST[ self::INPUT ] ) && is_array( $_POST[ self::INPUT ] ) ? wp_unslash( $_POST[ self::INPUT ] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		return is_array( $input ) ? $input : array();
	}

	/** Not "simple-seo-{key}": WordPress gives the meta box heading the id "simple-seo-title". */
	private static function input_id( string $key ): string {
		return 'simple-seo-field-' . $key;
	}

	/**
	 * A field with a template: the template as the placeholder and the "Insert structure" button.
	 * The fields the AI writes get its button (Simple_SEO_AI) as well, and the focus keyphrase the
	 * one of the keyword research (Simple_SEO_Keywords).
	 *
	 * @param array<string, mixed> $field
	 * @param WP_Post|WP_Term      $object
	 */
	private static function input_with_mask( array $field, string $value, string $object_type, $object ): string {
		$mask    = is_callable( $field['mask'] ?? null ) ? (string) call_user_func( $field['mask'], $object_type, $object ) : '';
		$html    = self::input( $field, $value, $mask, $object );
		$buttons = array_filter(
			array(
				'' !== $mask ? Simple_SEO_Admin::mask_button( self::input_id( (string) $field['key'] ), $mask ) : '',
				Simple_SEO_AI::button( (string) $field['key'], $object_type, $object ),
				Simple_SEO_Keywords::button( (string) $field['key'], $object_type, $object ),
			)
		);

		if ( $buttons ) {
			$html .= '<span class="simple-seo-field-buttons">' . implode( ' ', $buttons ) . '</span>';
		}

		return $html;
	}

	/**
	 * What the page shows now with the saved values, under the field.
	 *
	 * @param array<string, mixed> $field
	 * @param WP_Post|WP_Term      $object
	 */
	private static function preview( array $field, string $object_type, $object ): string {
		if ( ! is_callable( $field['preview'] ?? null ) ) {
			return '';
		}

		$text = (string) call_user_func( $field['preview'], $object_type, $object );

		return sprintf(
			'<p class="description simple-seo-preview">%s</p>',
			esc_html(
				'' !== $text
					/* translators: %s: the title or description the page has with the saved values. */
					? sprintf( __( 'Now: %s', 'simple-seo' ), $text )
					: __( 'Now: none from Simple SEO.', 'simple-seo' )
			)
		);
	}

	/**
	 * The attribute of the values of the variables on the page of a post or term, worked out once a
	 * render.
	 *
	 * @param WP_Post|WP_Term|null $object
	 */
	private static function variables_of( $object ): string {
		if ( $object instanceof WP_Post ) {
			$key = 'post:' . $object->ID;
		} elseif ( $object instanceof WP_Term ) {
			$key = 'term:' . $object->term_id;
		} else {
			return '';
		}
		if ( ! isset( self::$variables[ $key ] ) ) {
			$context                 = $object instanceof WP_Term ? Simple_SEO_Context::for_term( $object ) : Simple_SEO_Context::for_post( $object );
			self::$variables[ $key ] = Simple_SEO_Variables::attribute( Simple_SEO_Variables::values( $context ) );
		}

		return self::$variables[ $key ];
	}

	/**
	 * @param array<string, mixed> $field
	 * @param WP_Post|WP_Term|null $object For options that depend on the object.
	 */
	private static function input( array $field, string $value, string $placeholder = '', $object = null ): string {
		$key         = (string) $field['key'];
		$id          = esc_attr( self::input_id( $key ) );
		$name        = esc_attr( self::INPUT . '[' . $key . ']' );
		$placeholder = '' !== $placeholder ? sprintf( ' placeholder="%s"', esc_attr( $placeholder ) ) : '';
		// What the variables become on this page: the script shows them as chips with these values.
		$placeholder .= ! empty( $field['variables'] ) ? self::variables_of( $object ) : '';

		switch ( $field['type'] ) {
			case 'textarea':
				return sprintf( '<textarea id="%s" name="%s" rows="3" class="large-text"%s>%s</textarea>', $id, $name, $placeholder, esc_textarea( $value ) );
			case 'code':
				return sprintf( '<textarea id="%s" name="%s" rows="8" class="large-text code" spellcheck="false"%s>%s</textarea>', $id, $name, $placeholder, esc_textarea( $value ) );
			case 'checkbox':
				// The hidden empty value is what arrives when the box is unchecked.
				return sprintf( '<input type="hidden" name="%2$s" value=""><input type="checkbox" id="%1$s" name="%2$s" value="1"%3$s>', $id, $name, checked( '' !== $value && '0' !== $value, true, false ) );
			case 'select':
				$options = '';
				$choices = is_callable( $field['options'] ) ? (array) call_user_func( $field['options'], $object instanceof WP_Term ? 'term' : 'post', $object ) : (array) $field['options'];
				foreach ( $choices as $option_value => $option_label ) {
					$options .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( (string) $option_value ), selected( $value, (string) $option_value, false ), esc_html( (string) $option_label ) );
				}
				return sprintf( '<select id="%s" name="%s">%s</select>', $id, $name, $options );
			case 'url':
				return sprintf( '<input type="url" id="%s" name="%s" value="%s" class="large-text"%s>', $id, $name, esc_attr( $value ), $placeholder );
			case 'image':
				return Simple_SEO_Admin::image_picker( self::INPUT . '[' . $key . ']', self::input_id( $key ), (int) $value );
			default:
				return sprintf( '<input type="text" id="%s" name="%s" value="%s" class="large-text"%s>', $id, $name, esc_attr( $value ), $placeholder );
		}
	}
}
