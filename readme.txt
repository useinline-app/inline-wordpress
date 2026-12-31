=== Inline Waiting Room ===
Contributors: useinline
Tags: waiting room, queue, woocommerce, product drop, ticket sale
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A fair line for product drops, ticket sales and busy days. In WooCommerce it also guards the cart and the checkout.

== Description ==

When more people come than your site can take, Inline lets them wait in a fair line and lets them in at a pace you choose. This plugin puts your Inline waiting room in front of a page, of products, or of your whole site.

* **Connect with one code.** No changes to your theme or your server.
* **Products are guarded all the way.** Without a pass, WooCommerce refuses them in the cart and at the checkout, also when someone skips the product page.
* **One order for each place in line,** if you want.
* **People who work on your site don't wait.**

It works with the classic cart and checkout, and with the blocks.

You need an account at [Inline](https://useinline.app). Waiting rooms are free, for any number of visitors.

== External services ==

This plugin connects your site to Inline (queue.useinline.app), which runs the waiting room.

* Your site asks Inline whether the waiting room is on, at most every few seconds. It sends the ID of the waiting room.
* Your site tells Inline every few seconds how fast the protected pages are, and how many failed. It sends no information about your visitors.
* If you use a Shield, your site asks Inline whether the IP address of a visitor who says to be a known bot belongs to that bot.
* Visitors who have to wait are sent to the waiting room at Inline, with the address of the page they were opening. They come back with a pass, which is kept in a cookie on your site.

[Terms](https://useinline.app/terms) and [privacy policy](https://useinline.app/privacy).

== Installation ==

1. Install and activate the plugin.
2. In Inline, open your waiting room and then Connect your site. Choose WordPress and copy the code.
3. In WordPress, open Settings, Waiting rooms. Paste the code and press Connect.
4. Open the waiting room in Inline, and visit your page in a private window.

== Frequently Asked Questions ==

= Do I need WooCommerce? =

No. Without it, the plugin protects a page or your whole site.

= Does it work with a page cache? =

Yes. The plugin keeps protected pages out of the cache. If your host or CDN keeps pages in a cache of its own, leave out the pages you protect there. Products are guarded in the cart and at the checkout either way.

= What happens when Inline can't be reached? =

Visitors who were let in continue, and new visitors are let through.

== Changelog ==

= 0.1.0 =
* The first version.
