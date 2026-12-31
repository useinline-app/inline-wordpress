# Inline Waiting Room for WordPress and WooCommerce

Puts an [Inline](https://useinline.app) waiting room in front of a page, a product or a whole WordPress site. In WooCommerce, only people who had their turn can put a protected product in the cart and pay for it. There is no code to add, and it is free.

## Install it

1. [Download the plugin](https://cdn.useinline.app/v1/wordpress/inline-waiting-room.zip).
2. In WordPress, open **Plugins**, then **Add Plugin**, then **Upload Plugin**. Choose the file, install it and activate it.
3. In Inline, open your waiting room, then **Connect your site**. Choose WordPress and copy the code.
4. In WordPress, open **Settings**, then **Waiting rooms**. Paste the code and choose **Connect**.

With WP-CLI:

```sh
wp plugin install https://cdn.useinline.app/v1/wordpress/inline-waiting-room.zip --activate
```

Needs WordPress 6.5 and PHP 7.4, or newer. Products and categories need WooCommerce. The [full guide](https://useinline.app/docs/wordpress) says what each choice protects.

## What is in it

| File | What it does |
| --- | --- |
| `includes/class-rooms.php` | The waiting rooms that are connected, and what they protect |
| `includes/class-pages.php` | Sends visitors without a pass to the line, and keeps protected pages out of caches |
| `includes/class-shop.php` | Checks the cart and the checkout in WooCommerce |
| `includes/class-settings.php` | The page under Settings |
| `includes/class-guard.php` | Reads passes and asks Inline whether a room is on. A copy of Inline's PHP guard |

## Help

The tests that run it in a real shop are in our own repository. Tell us about problems at support@useinline.app.

## License

GPL-2.0-or-later
