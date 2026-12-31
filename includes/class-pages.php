<?php
/**
 * Sends people who open a protected page to the waiting room, and lets the ones who have waited through.
 */

namespace Inline\WaitingRoom;

defined( 'ABSPATH' ) || exit;

final class Pages {

	public static function start(): void {
		// WordPress knows which page this is, and hasn't made it yet. WooCommerce answers its own calls just before.
		add_action( 'template_redirect', array( self::class, 'guard' ), 1 );
	}

	public static function guard(): void {
		// The admin pages, signing in and calls from other services never come here. These do, and aren't for visitors.
		if ( is_robots() || is_favicon() || is_feed() || get_query_var( 'sitemap' ) ) {
			return;
		}
		foreach ( Rooms::all() as $room ) {
			if ( ! self::covers( $room ) ) {
				continue;
			}
			Rooms::keep_out_of_caches();
			// Who works on the site doesn't wait.
			if ( ! current_user_can( 'edit_posts' ) ) {
				Guard::protect( Rooms::options( $room ), Rooms::request() );
			}
		}
	}

	/** Whether the page that is being opened is behind this room. */
	private static function covers( array $room ): bool {
		switch ( $room['covers'] ) {
			case 'site':
				return true;
			case 'products':
			case 'categories':
				return Shop::is_page_of( $room );
			default:
				// Also by its number, because /?page_id=12 opens the same page.
				return self::is_below( $room['path'] ) || ( $room['post'] && is_singular() && get_queried_object_id() === $room['post'] );
		}
	}

	private static function is_below( string $path ): bool {
		$request = Rooms::request();
		return Guard::protects( explode( '?', $request['REQUEST_URI'] ?? '/', 2 )[0], array( rtrim( $path, '/' ) . '/*' ), array() );
	}
}
