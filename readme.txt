=== AI With Me ===
Requires at least: 6.9
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect an AI app to your site and let it write drafts for you to review.

== Description ==

AI With Me lets an AI app you choose sign in to your site with your normal WordPress login and write drafts, add images and set tags. Nothing it writes goes live until you publish it.

== Behind a proxy or CDN ==

Sign-in limits count requests per visitor address. Behind a reverse proxy or CDN, WordPress sees the proxy's address for everyone, so one caller can use up a limit for all visitors. Add a small filter that returns the real visitor address from the header your proxy sets, and only trust that header from your own proxy:

`add_filter( 'aiwm_client_ip', function ( $ip ) { return $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $ip; } );`

Tools > Site Health > Info > AI With Me shows which address is in use.
