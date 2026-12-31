<?php
/**
 * Plugin Name:       Inline Waiting Room
 * Plugin URI:        https://useinline.app/docs/wordpress
 * Description:       Put a waiting room in front of a product drop, a ticket sale or your whole site. In WooCommerce it also guards the cart and the checkout.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Inline
 * Author URI:        https://useinline.app
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       inline-waiting-room
 */

namespace Inline\WaitingRoom;

defined( 'ABSPATH' ) || exit;

const VERSION = '0.1.0';
const FILE    = __FILE__;

// The same check as our PHP guard. It is copied from there, so change it there.
require __DIR__ . '/includes/class-guard.php';
require __DIR__ . '/includes/class-rooms.php';
require __DIR__ . '/includes/class-pages.php';
require __DIR__ . '/includes/class-shop.php';

Guard::$call = array( Rooms::class, 'call' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Not a global.
Pages::start();
Shop::start();

if ( is_admin() ) {
	require __DIR__ . '/includes/class-settings.php';
	Settings::start();
}
