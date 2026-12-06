<?php
/**
 * VideoObject for the YouTube videos embedded in a post, which Simple_SEO_Schema adds to the graph
 * of its page while the switch on the tab Schema is on (off by default).
 *
 * An embedded video is an embed block, the video block of the theme Builder, an address alone on
 * its line or in a paragraph of its own (WordPress embeds it), [embed]…[/embed], or an iframe of
 * youtube.com or youtube-nocookie.com. A link to a video in a sentence is not one.
 *
 * Google wants the name of a video: YouTube gives it through its oEmbed, without a key. The site asks
 * once for every new video, in the background (WP-Cron, right after the post is published or saved,
 * or at the first view of its page), and keeps the answer with the post; until then the video stays
 * out of the graph, and so does a video YouTube no longer shows (deleted, private, not to be
 * embedded). The thumbnail is YouTube's own. The upload date is the post's publication date, as Rank
 * Math gives it: YouTube says the real one only to its API, with a key.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Simple_SEO_Videos {
	/** What YouTube said of a post's videos: array{videos: array<string, string|false>, tried: int}. */
	public const META = '_simple_seo_youtube';

	/** The background job that asks YouTube, with the ID of the post. */
	public const EVENT = 'simple_seo_youtube_fetch';

	/** The most videos of one post the graph describes. */
	public const MAX = 10;

	/** A question YouTube left without an answer is asked again an hour later at the soonest. */
	private const RETRY = HOUR_IN_SECONDS;

	/** Eleven characters, not the names of a playlist or a live stream that have eleven too. */
	private const NOT_VIDEOS = array( 'videoseries', 'live_stream' );

	public static function init(): void {
		add_action( self::EVENT, array( self::class, 'fetch' ) );
		add_action( 'wp_after_insert_post', array( self::class, 'saved' ), 10, 2 );
	}

	public static function enabled(): bool {
		return (bool) Simple_SEO_Settings::value( Simple_SEO_Schema::OPTION, 'youtube' );
	}

	/**
	 * The YouTube videos embedded in a post's text, in their order, each once, ten at most.
	 *
	 * @return string[] Their IDs.
	 */
	public static function ids( WP_Post $post ): array {
		$content = (string) $post->post_content;
		$found   = array();

		if ( preg_match( '/youtu\.?be/i', $content ) ) {
			// Address => where it stands in the text.
			$urls = array();

			// Embed blocks and Builder's video block keep the address in their attributes.
			if ( preg_match_all( '/<!--\s+wp:(embed|core-embed\/youtube|builder\/video)\s+(\{.*?\})\s+\/?-->/s', $content, $blocks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				foreach ( $blocks as $block ) {
					$attributes = json_decode( $block[2][0], true );
					// Builder's block plays a file of the Media Library or Vimeo too; YouTube is its default.
					if ( is_array( $attributes ) && is_string( $attributes['url'] ?? null ) && ( 'builder/video' !== $block[1][0] || 'youtube' === ( $attributes['source'] ?? 'youtube' ) ) ) {
						$urls[ $block[0][1] ] = $attributes['url'];
					}
				}
			}

			foreach ( array(
				// The player in an iframe.
				'/<iframe\b[^>]*?\bsrc\s*=\s*(["\'])(.+?)\1/i'         => 2,
				// An address alone on its line or in a paragraph of its own, as WordPress embeds it.
				'/^\s*(https?:\/\/[^\s<>"]+)\s*$/im'                   => 1,
				'/<p(?:\s[^>]*)?>\s*(https?:\/\/[^\s<>"]+)\s*<\/p>/i'  => 1,
				'/\[embed[^\]]*\]\s*([^\s<>"\[]+)\s*\[\/embed\]/i'     => 1,
			) as $pattern => $group ) {
				if ( preg_match_all( $pattern, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
					foreach ( $matches as $match ) {
						$urls[ $match[ $group ][1] ] = $match[ $group ][0];
					}
				}
			}

			ksort( $urls );
			foreach ( $urls as $url ) {
				$id = self::id_of( (string) $url );
				if ( '' !== $id && ! in_array( $id, $found, true ) ) {
					$found[] = $id;
				}
			}
		}

		/**
		 * The YouTube videos of a post its graph describes, in their order.
		 *
		 * @param string[] $ids  IDs of the videos, eleven characters each.
		 * @param WP_Post  $post
		 */
		$ids = (array) apply_filters( 'simple_seo_youtube_videos', $found, $post );
		$ids = array_filter( $ids, static fn( $id ): bool => is_string( $id ) && $id === self::id_of( $id ) );

		return array_slice( array_values( array_unique( $ids ) ), 0, self::MAX );
	}

	/** The ID of a YouTube video in an address of it (watch, youtu.be, embed, shorts, live) or alone; '' for none. */
	public static function id_of( string $url ): string {
		$url = trim( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( ! preg_match( '#^(?:(?:(?:https?:)?//)?(?:(?:www|m|music)\.)?(?:youtube(?:-nocookie)?\.com/(?:watch/?\?(?:[^\#]*?&)?v=|embed/|shorts/|live/|v/)|youtu\.be/))?([A-Za-z0-9_-]{11})(?![A-Za-z0-9_-])#i', $url, $match ) ) {
			return '';
		}
		// Alone, the ID is all there is (Builder's block takes one).
		if ( $match[0] === $match[1] && $url !== $match[1] ) {
			return '';
		}

		return in_array( strtolower( $match[1] ), self::NOT_VIDEOS, true ) ? '' : $match[1];
	}

	/**
	 * VideoObject of the videos of a post that YouTube has named, for the graph of its page at an
	 * address; a video not asked about yet sends the question to the background.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function objects( WP_Post $post, string $url, string $description ): array {
		$ids    = self::ids( $post );
		$stored = self::stored( $post->ID );
		if ( array_diff( $ids, array_map( 'strval', array_keys( $stored['videos'] ) ) ) && time() - $stored['tried'] >= self::RETRY ) {
			self::schedule( $post->ID );
		}

		$objects = array();
		foreach ( $ids as $id ) {
			$name = $stored['videos'][ $id ] ?? false;
			if ( ! is_string( $name ) || '' === $name ) {
				continue;
			}
			$objects[] = array(
				'@type'        => 'VideoObject',
				'@id'          => $url . '#youtube-' . $id,
				'name'         => $name,
				'description'  => '' !== $description ? $description : $name,
				'thumbnailUrl' => 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg',
				'uploadDate'   => (string) get_post_time( 'c', true, $post ),
				'embedUrl'     => 'https://www.youtube.com/embed/' . $id,
				'isPartOf'     => array( '@id' => $url ),
			);
		}

		return $objects;
	}

	/**
	 * A published post with a video YouTube has not been asked about asks at once: its first view
	 * then has the name already.
	 *
	 * @param mixed $post_id
	 * @param mixed $post
	 */
	public static function saved( $post_id, $post ): void {
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || ! self::enabled() || ! in_array( $post->post_type, Simple_SEO_Fields::post_types(), true ) ) {
			return;
		}

		if ( array_diff( self::ids( $post ), array_map( 'strval', array_keys( self::stored( $post->ID )['videos'] ) ) ) ) {
			self::schedule( $post->ID );
		}
	}

	/**
	 * The background job: ask YouTube the names of a post's new videos, and forget those no longer
	 * in its text.
	 *
	 * @param mixed $post_id
	 */
	public static function fetch( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof WP_Post || ! self::enabled() ) {
			return;
		}

		$ids    = self::ids( $post );
		$videos = array_intersect_key( self::stored( $post->ID )['videos'], array_flip( $ids ) );
		foreach ( $ids as $id ) {
			if ( array_key_exists( $id, $videos ) ) {
				continue;
			}
			$name = self::lookup( $id );
			// YouTube gave no answer: the rest wait for the next try too, not a timeout each.
			if ( null === $name ) {
				break;
			}
			$videos[ $id ] = $name;
		}

		if ( $ids ) {
			update_post_meta(
				$post->ID,
				self::META,
				array(
					'videos' => $videos,
					'tried'  => time(),
				)
			);
		} else {
			delete_post_meta( $post->ID, self::META );
		}
	}

	/**
	 * The name of a video from YouTube's oEmbed: its title; false where YouTube shows no such video to
	 * embed (deleted, private, not to be embedded) or names none; null when it gave no answer.
	 *
	 * @return string|false|null
	 */
	public static function lookup( string $id ) {
		$response = wp_safe_remote_get(
			'https://www.youtube.com/oembed?format=json&url=' . rawurlencode( 'https://www.youtube.com/watch?v=' . $id ),
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 65536,
			)
		);
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $code, array( 400, 401, 403, 404 ), true ) ) {
			return false;
		}
		if ( 200 !== $code ) {
			return null;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		$name = is_string( $data['title'] ?? null ) ? mb_substr( Simple_SEO_Variables::plain( $data['title'] ), 0, 200 ) : '';

		return '' !== $name ? $name : false;
	}

	/** @return array{videos: array<string, string|false>, tried: int} */
	private static function stored( int $post_id ): array {
		$stored = get_post_meta( $post_id, self::META, true );

		return array(
			'videos' => is_array( $stored ) && is_array( $stored['videos'] ?? null ) ? $stored['videos'] : array(),
			'tried'  => is_array( $stored ) ? (int) ( $stored['tried'] ?? 0 ) : 0,
		);
	}

	/** WordPress itself refuses a second one while the first still waits, however late. */
	private static function schedule( int $post_id ): void {
		wp_schedule_single_event( time(), self::EVENT, array( $post_id ) );
	}
}
