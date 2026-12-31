<?php
/**
 * WooCommerce: a protected product can't get into a cart or through the checkout without a pass, whichever way someone tries.
 */

namespace Inline\WaitingRoom;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

final class Shop {

	public static function start(): void {
		add_action( 'before_woocommerce_init', array( self::class, 'say_compatible' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( self::class, 'add' ), 5, 2 );
		add_filter( 'woocommerce_cart_redirect_after_error', array( self::class, 'after_refusal' ), 10, 2 );
		add_action( 'woocommerce_store_api_validate_add_to_cart', array( self::class, 'add_from_block' ) );
		// The cart and the checkout, both the classic ones and the blocks.
		add_action( 'woocommerce_check_cart_items', array( self::class, 'check_cart' ) );
		// Just before the payment.
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'classic_order' ), 5, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'block_order' ), 5 );
	}

	public static function is_here(): bool {
		return class_exists( 'WooCommerce' );
	}

	public static function say_compatible(): void {
		if ( class_exists( FeaturesUtil::class ) ) {
			FeaturesUtil::declare_compatibility( 'custom_order_tables', FILE, true );
			FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', FILE, true );
		}
	}

	/** Whether the page that is being opened is a product or a category of this room. */
	public static function is_page_of( array $room ): bool {
		if ( ! self::is_here() ) {
			return false;
		}
		if ( is_product() ) {
			return self::has( $room, get_queried_object_id() );
		}
		return 'categories' === $room['covers'] && is_product_category() && self::is_in( $room, array( get_queried_object_id() ) );
	}

	/* ---------- the cart ---------- */

	/** The classic ways to add something: a form, a link such as ?add-to-cart=12, and the button in a list of products. */
	public static function add( $passed, $product_id ) {
		// The blocks can say why, so they are answered below.
		if ( ! $passed || self::is_store_api() ) {
			return $passed;
		}
		$line = self::line_for( (int) $product_id );
		if ( null === $line ) {
			return $passed;
		}
		// phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce's own form, which anyone may send.
		if ( isset( $_REQUEST['add-to-cart'] ) && ! wp_doing_ajax() ) {
			nocache_headers();
			wp_redirect( $line, 303 ); // phpcs:ignore WordPress.Security.SafeRedirect -- To the waiting room at Inline.
			exit;
		}
		// After a refusal WooCommerce's own button goes where we say in after_refusal.
		if ( ! doing_action( 'wc_ajax_add_to_cart' ) ) {
			wc_add_notice( self::refusal( (int) $product_id, $line ), 'error' );
		}
		return false;
	}

	public static function after_refusal( $url, $product_id ) {
		return self::line_for( (int) $product_id ) ?? $url;
	}

	/** The blocks, and everything else that talks to the shop's public API. */
	public static function add_from_block( $product ): void {
		$line = self::line_for( $product->get_id() );
		if ( null !== $line ) {
			throw new RouteException( 'inline_waiting_room', wp_kses_post( self::refusal( $product->get_id(), $line ) ), 403, array( 'url' => esc_url_raw( $line ) ) );
		}
	}

	/** Something can be in a cart from before the sale, or from a pass that has ended since. */
	public static function check_cart(): void {
		if ( ! WC()->cart ) {
			return;
		}
		$seen = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$id = (int) $item['product_id'];
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$line        = self::line_for( $id );
			if ( null !== $line ) {
				wc_add_notice( self::refusal( $id, $line ), 'error' );
			}
		}
	}

	/* ---------- the order ---------- */

	public static function classic_order( $order_id, $data, $order ): void {
		$problem = self::problem_with( $order );
		if ( $problem ) {
			// WooCommerce shows this at the checkout, and doesn't take the payment.
			throw new \Exception( wp_kses_post( $problem ) );
		}
	}

	public static function block_order( $order ): void {
		$problem = self::problem_with( $order );
		if ( $problem ) {
			throw new RouteException( 'inline_waiting_room', wp_kses_post( $problem ), 403 );
		}
	}

	/** Why this order can't be paid, or null when it can. */
	private static function problem_with( \WC_Order $order ): ?string {
		$ids = array();
		foreach ( $order->get_items() as $item ) {
			$ids[] = (int) $item->get_product_id();
		}
		foreach ( Rooms::all() as $room ) {
			$mine = array_filter(
				$ids,
				static function ( $id ) use ( $room ) {
					return self::guards( $room, $id );
				}
			);
			// A room in front of the checkout itself is for every order.
			if ( $room['shield'] || self::is_staff() || ( ! $mine && ! self::is_before_checkout( $room ) ) ) {
				continue;
			}
			$line = Rooms::line( $room, $mine ? get_permalink( reset( $mine ) ) : wc_get_checkout_url() );
			if ( null !== $line ) {
				return $mine ? self::refusal( reset( $mine ), $line ) : self::refusal_of_checkout( $line );
			}
			if ( $room['once'] && ! self::use_place( $room, $order ) ) {
				return __( 'You have already placed an order with your place in line. Each place is good for one order.', 'inline-waiting-room' );
			}
		}
		return null;
	}

	/**
	 * Takes the visitor's place for this order. False when another order has it already, unless that one came to nothing.
	 * The database decides who is first, so two orders at the same moment can't both get it.
	 */
	private static function use_place( array $room, \WC_Order $order ): bool {
		global $wpdb;
		$pass = Rooms::place( $room );
		if ( ! $pass ) {
			// Nobody has to wait now, so there is no place to use.
			return true;
		}
		$name = Rooms::USED . substr( hash( 'sha256', $room['room'] . ' ' . $pass['v'] ), 0, 40 );
		$mine = (int) $pass['exp'] . ':' . $order->get_id();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- WordPress has no way to add an option only when it isn't there yet.
		$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->options WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d", $wpdb->esc_like( Rooms::USED ) . '%', time() ) );
		$added = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $name, $mine ) );
		if ( $added ) {
			return true;
		}
		$taken = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", $name ) );
		$first = (int) substr( (string) strrchr( $taken, ':' ), 1 );
		if ( $first === $order->get_id() ) {
			return true;
		}
		$other = wc_get_order( $first );
		if ( $other && ! $other->has_status( array( 'failed', 'cancelled' ) ) ) {
			return false;
		}
		return (bool) $wpdb->query( $wpdb->prepare( "UPDATE $wpdb->options SET option_value = %s WHERE option_name = %s AND option_value = %s", $mine, $name, $taken ) );
		// phpcs:enable
	}

	/* ---------- what a room covers ---------- */

	/** Where to wait for this product, or null when it can be bought now. */
	private static function line_for( int $product_id ): ?string {
		if ( self::is_staff() ) {
			return null;
		}
		// A size or colour is behind the same room as its product.
		$product_id = 'product_variation' === get_post_type( $product_id ) ? wp_get_post_parent_id( $product_id ) : $product_id;
		foreach ( Rooms::all() as $room ) {
			// Everyone gets a pass at a Shield, so there it would say nothing.
			$line = ! $room['shield'] && self::guards( $room, $product_id ) ? Rooms::line( $room, (string) get_permalink( $product_id ) ) : null;
			if ( null !== $line ) {
				return $line;
			}
		}
		return null;
	}

	private static function is_staff(): bool {
		return current_user_can( 'edit_posts' );
	}

	private static function guards( array $room, int $product_id ): bool {
		return 'site' === $room['covers'] || self::has( $room, $product_id );
	}

	private static function has( array $room, int $product_id ): bool {
		if ( 'products' === $room['covers'] ) {
			return in_array( $product_id, $room['ids'], true );
		}
		return 'categories' === $room['covers'] && self::is_in( $room, wc_get_product_term_ids( $product_id, 'product_cat' ) );
	}

	/** Whether one of these categories, or one above them, is in the room. */
	private static function is_in( array $room, array $categories ): bool {
		foreach ( $categories as $id ) {
			if ( array_intersect( array_merge( array( $id ), get_ancestors( $id, 'product_cat', 'taxonomy' ) ), $room['ids'] ) ) {
				return true;
			}
		}
		return false;
	}

	private static function is_before_checkout( array $room ): bool {
		return 'site' === $room['covers'] || ( 'page' === $room['covers'] && Guard::protects( Rooms::path_of( wc_get_checkout_url() ), array( rtrim( $room['path'], '/' ) . '/*' ), array() ) );
	}

	private static function is_store_api(): bool {
		return WC()->is_store_api_request();
	}

	/** The blocks leave the link out of a message, so the words have to do without it. */
	private static function refusal( int $product_id, string $line ): string {
		/* translators: 1: the name of a product 2: the address of the waiting room */
		return sprintf( __( 'There is a line for %1$s now. Open <a href="%2$s">its page</a> to join.', 'inline-waiting-room' ), esc_html( get_the_title( $product_id ) ), esc_url( $line ) );
	}

	private static function refusal_of_checkout( string $line ): string {
		/* translators: %s: the address of the waiting room */
		return sprintf( __( 'There is a line for the checkout now. <a href="%s">Load this page again</a> to join.', 'inline-waiting-room' ), esc_url( $line ) );
	}
}
