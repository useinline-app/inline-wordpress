<?php
/**
 * The waiting rooms that are connected, and what each of them protects.
 */

namespace Inline\WaitingRoom;

defined( 'ABSPATH' ) || exit;

/**
 * A room is an array: room, secret, shield, covers (page, products, categories or site), path, post, ids and once.
 */
final class Rooms {

	const OPTION = 'inline_waiting_rooms';

	/** Orders that have used a pass: this, and then a hash of the visitor's place. */
	const USED = 'inline_wr_used_';

	/** Every connected room, by its ID. */
	public static function all(): array {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	public static function save( array $rooms ): void {
		update_option( self::OPTION, $rooms, true );
		self::empty_caches();
	}

	/** Reads the code that the owner copies from Inline. Null when it isn't one, or not all of it. */
	public static function from_code( string $code ): ?array {
		if ( ! preg_match( '/^inline-wp-([A-Za-z0-9_-]+)$/', trim( $code ), $found ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The code is JSON in base64, so it stays in one piece when it is copied.
		$said = json_decode( (string) base64_decode( strtr( $found[1], '-_', '+/' ), true ), true );
		$room = $said['room'] ?? null;
		$key  = $said['secret'] ?? null;
		$url  = $said['url'] ?? null;
		if ( ! is_string( $room ) || ! preg_match( '/^[a-z0-9]{12}$/D', $room ) || ! is_string( $key ) || ! preg_match( '/^[a-z0-9]{20,100}$/D', $key ) || ! is_string( $url ) || ! wp_parse_url( $url, PHP_URL_HOST ) ) {
			return null;
		}
		return array(
			'room'   => $room,
			'secret' => $key,
			'url'    => $url,
			'shield' => ! empty( $said['shield'] ),
		);
	}

	/** What a room protects when it is connected: the page it was made for. A product is guarded in the cart too. */
	public static function for_address( string $url ): array {
		$path   = self::path_of( $url );
		$covers = array(
			'covers' => 'page',
			'path'   => $path,
			'post'   => 0,
			'ids'    => array(),
			'once'   => false,
		);
		if ( self::path_of( home_url( '/' ) ) === $path ) {
			return array( 'covers' => 'site' ) + $covers;
		}
		$covers['post'] = url_to_postid( home_url( substr( $path, strlen( untrailingslashit( self::path_of( home_url( '/' ) ) ) ) ) ) );
		if ( ! Shop::is_here() ) {
			return $covers;
		}
		if ( 'product' === get_post_type( $covers['post'] ) ) {
			return array(
				'covers' => 'products',
				'ids'    => array( $covers['post'] ),
			) + $covers;
		}
		$category = get_term_by( 'slug', basename( $path ), 'product_cat' );
		if ( $category && self::path_of( (string) get_term_link( $category ) ) === $path ) {
			return array(
				'covers' => 'categories',
				'ids'    => array( $category->term_id ),
			) + $covers;
		}
		return $covers;
	}

	/** The path of an address, without a slash at the end. */
	public static function path_of( string $url ): string {
		$path = '/' . ltrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		return '/' === $path ? $path : untrailingslashit( $path );
	}

	/** What our guard needs to know. Which pages it is for is decided before it is asked, so here it covers all. */
	public static function options( array $room ): array {
		$home = wp_parse_url( home_url() );
		return array(
			'room'   => $room['room'],
			'secret' => $room['secret'],
			'shield' => $room['shield'],
			'origin' => $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ),
			'queue'  => self::queue(),
			'match'  => array( '/*' ),
		);
	}

	public static function queue(): string {
		return defined( 'INLINE_WAITING_ROOM_QUEUE' ) ? INLINE_WAITING_ROOM_QUEUE : 'https://queue.useinline.app';
	}

	/** This request, without the slashes that WordPress adds. */
	public static function request(): array {
		return wp_unslash( $_SERVER );
	}

	/**
	 * Where someone without a pass has to wait before they can do something with the page at $url. Null when they can go on:
	 * they have a pass, or nobody has to wait now.
	 */
	public static function line( array $room, string $url ): ?string {
		$request = self::request();
		$address = wp_parse_url( $url );
		$answer  = Guard::check(
			self::options( $room ),
			array(
				'REQUEST_METHOD'      => 'GET',
				'REQUEST_URI'         => ( $address['path'] ?? '/' ) . ( isset( $address['query'] ) ? '?' . $address['query'] : '' ),
				'HTTP_ACCEPT'         => 'text/html',
				'HTTP_SEC_FETCH_MODE' => 'navigate',
				'HTTP_COOKIE'         => $request['HTTP_COOKIE'] ?? '',
			)
		);
		foreach ( $answer[1] ?? array() as $header ) {
			if ( 0 === strpos( $header, 'Location: ' ) ) {
				return substr( $header, 10 );
			}
		}
		return null;
	}

	/** The place in line that this visitor's pass is for, and when the pass ends. Null without a genuine one. */
	public static function place( array $room ): ?array {
		$cookie = $_COOKIE[ 'inl_' . $room['room'] ] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only used once its signature is right.
		$parts  = is_string( $cookie ) ? explode( '.', $cookie ) : array();
		if ( 2 !== count( $parts ) ) {
			return null;
		}
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions -- Passes are signed JSON in base64.
		$right = rtrim( strtr( base64_encode( hash_hmac( 'sha256', $parts[0], $room['secret'], true ) ), '+/', '-_' ), '=' );
		$pass  = hash_equals( $right, $parts[1] ) ? json_decode( (string) base64_decode( strtr( $parts[0], '-_', '+/' ), true ), true ) : null;
		// phpcs:enable
		return isset( $pass['v'], $pass['exp'] ) && 'admitted' === ( $pass['s'] ?? '' ) && $room['room'] === ( $pass['i'] ?? '' ) ? $pass : null;
	}

	/** Our guard's calls to Inline, made by WordPress, so they also work where PHP itself can't open addresses. */
	public static function call( string $url, float $seconds, ?string $body = null ): string {
		$with = array(
			'timeout'     => $seconds,
			'redirection' => 0,
			'user-agent'  => 'inline-wordpress/' . VERSION,
		);
		$answer = null === $body ? wp_remote_get( $url, $with ) : wp_remote_post(
			$url,
			$with + array(
				'body'    => $body,
				'headers' => array( 'Content-Type' => 'text/plain' ),
			)
		);
		return 200 === wp_remote_retrieve_response_code( $answer ) ? wp_remote_retrieve_body( $answer ) : '';
	}

	/** Keeps a page out of every cache, because who gets it from there never meets the check. */
	public static function keep_out_of_caches(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- What cache plugins look for.
		}
		do_action( 'litespeed_control_set_nocache', 'Inline waiting room' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed's own.
		nocache_headers();
	}

	/** Pages that were kept before they were protected would still be shown. */
	private static function empty_caches(): void {
		foreach ( array( 'wp_cache_clear_cache', 'w3tc_flush_all', 'rocket_clean_domain', 'sg_cachepress_purge_cache', 'wpfc_clear_all_cache' ) as $empty ) {
			if ( function_exists( $empty ) ) {
				$empty();
			}
		}
		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed's own.
	}
}
