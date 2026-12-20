=== Siteinel ===
Contributors: excellentingenuity
Tags: security, ai, bots, crawler, captcha
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Block and challenge AI bots before they read your site.

== Description ==

Siteinel checks every visitor before WordPress and your page cache answer.

* **By name.** AI bots that say who they are (GPTBot, ClaudeBot, PerplexityBot and others) get 403 Forbidden on the URLs you close to them. The default is the whole site, and you can open any part of it.
* **By address.** Visitors from the published addresses of AI companies get a captcha, or 403 if you choose, even behind the name of a normal browser.
* **By behavior.** Agents that hide both are caught by how they act, and get a captcha that a person can pass.

A box in wp-admin shows how many visits were suspected, challenged and blocked over 24 hours, 7 days and 30 days. Search engines such as Google and Bing are let through, unless you choose to block them.

Siteinel works without an account, with the list in this release. A free account at [siteinel.app](https://siteinel.app) updates that list once a year. Paid plans update it more often and add the AI crawlers of big platforms, pushed updates and stronger challenges.

== External services ==

Siteinel is also a service, run by Excellent InGenuity LLC. **Without an account the plugin contacts no server.** Entering a setup code connects your site to `api.siteinel.app`, and from then on the plugin sends:

* When you connect: the setup code, your hostname, the address for pushed updates and the plugin version.
* On your plan's schedule: requests for your plan and the newest list, signed with your site's key.
* About suspicious visits, refused AI bots and refused addresses from the list: IP address, user agent, page path without the query string, time and a few numbers (such as requests per second). Never cookies, form data, names or page content.
* On paid plans, when a suspicious visitor needs a challenge or (Guardian and Sentinel) a check: the visitor's IP address, the signals, and the answer to the challenge.

Behavior reports improve the shared lists and are deleted after 90 days. Mention them in your privacy policy; WordPress shows a suggested text under Settings → Privacy → Policy Guide. See our [privacy policy](https://siteinel.app/policies/privacy), [service agreement](https://siteinel.app/policies/service) and [payment policy](https://siteinel.app/policies/payment).

== Installation ==

1. Upload the plugin under Plugins → Add New → Upload Plugin, or copy its folder to `/wp-content/plugins/`.
2. Activate Siteinel. Protection starts at once.
3. Open Settings → Siteinel to see visits, choose which URLs are open to AI, and try a challenge.
4. Optional: create an account, add your site there, and enter the setup code.

== Frequently Asked Questions ==

= Does Siteinel work with page caching plugins? =

Yes. Siteinel runs its IP check before WordPress and before full-page cache plugins serve a cached copy. On activation it installs a small must-use plugin. If a cache plugin (WP Rocket, W3 Total Cache, WP Super Cache, LiteSpeed Cache) uses `wp-content/advanced-cache.php`, Siteinel also adds one marked line at the top of that file, and puts it back the next time you open wp-admin if the cache plugin regenerates it. It does not matter which plugin you install first. You do not need to turn caching off. If the file is not writable, Siteinel shows a notice in wp-admin.

Challenge and block responses are sent with `Cache-Control: no-store, private` so they are never cached or shown to other visitors.

= I use Cloudflare or another CDN. What should I configure? =

A CDN can answer from its edge cache without ever reaching your server, so no plugin can check those requests. Recommended setup:

* Bypass the edge cache for visitors that carry the `siteinel_allow` cookie, and for responses with the `X-Siteinel` header.
* Do not cache HTML for longer than you are comfortable serving to an unchecked visitor, or use the CDN's own bot rules alongside Siteinel.
* Respect origin `Cache-Control` headers (Cloudflare: "Origin Cache Control" on).
* For push updates on paid plans, allow Siteinel's egress IPs to `/wp-json/siteinel/v1/push` (see the push allowlisting guide).

= Every visitor shows my CDN's or proxy's IP address =

If your site is behind Cloudflare, a load balancer or a reverse proxy, choose the matching option under Settings → Siteinel → Protection → Visitor IP source (CF-Connecting-IP, X-Forwarded-For or X-Real-IP). Only do this when the proxy is really in front of your site; otherwise a visitor could send a fake header.

= LiteSpeed server cache =

LiteSpeed's server-level cache can serve pages before PHP runs. Exclude requests with the `siteinel_allow` cookie from the cache (LiteSpeed Cache → Excludes → Do Not Cache Cookies) and keep "Cache Logged-in Users" off for challenged visitors.

= My host disables WP-Cron. Does Siteinel still sync? =

Siteinel pulls list updates, refreshes your account and sends behavior reports from WP-Cron. If `DISABLE_WP_CRON` is set, add a real cron job that requests `wp-cron.php` every minute, for example `* * * * * curl -s https://example.com/wp-cron.php?doing_wp_cron > /dev/null`. Until it runs, protection keeps working on the last list and behavior events wait in a bounded local buffer (at most 500).

= Which AI bots are blocked by name? =

Siteinel checks the user agent first. A bot that identifies itself as AI (GPTBot, ChatGPT-User, ClaudeBot, PerplexityBot, CCBot and others) gets a 403 on every URL you closed to AI bots under Settings → Siteinel → Protection. The default is the whole site. Add exceptions under "URLs open to AI bots"; when a URL matches both lists, the longer rule wins. `/robots.txt` stays readable. Every site starts with the crawlers of AI companies; paid plans add those of big platforms such as Meta, Google and Amazon. New bot names arrive with your list updates, on your plan's schedule, and with plugin releases. Googlebot, Bingbot and other search crawlers are not on this list. Bots that hide their identity are handled by the IP and behavior checks that follow.

= Can I block Google and other search engines? =

Yes, on every plan and without an account: tick "Block web search engines" under Settings → Siteinel → Protection. It is off by default, so search engines are let through. When on, search engines get a 403 on every URL except `/robots.txt`, recognized by their published addresses (Google, Bing and Amazon) and by their user agent. Amazon's search crawlers, Amzn-SearchBot and Amzn-User, follow this setting; Amazonbot, its AI crawler, is blocked with the other AI bots. Your pages will drop out of search results.

= How are agents caught that pretend to be a normal browser? =

With the behavior check, on by default on every plan. It looks for very fast reading, a visitor that claims to be a browser but lacks that browser's headers, pages read without ever running their script, opened decoys, and a browser driven by software. One weak sign does nothing; a strong one, or several together within an hour, gets the visitor a captcha. A person can pass it, and nobody is blocked by behavior alone.

The check adds a small script to your public pages. It sends four numbers (is the browser automated, traces of automation tools, traces of a browser without a screen, and how often the mouse jumped without moving) and the page path to your own site. It sets no cookie and never reads text, keystrokes or form data. With a Siteinel account, suspicious visits (IP address, user agent, path, time and these numbers) are reported to Siteinel to improve the shared lists. Mention this in your privacy policy. You can turn the check off under Settings → Siteinel → Protection.

= What does the AI honeypot do? =

It is off by default. When on, your site answers at `/llms.txt`, `/openapi.json` and `/mcp` with decoys that only AI agents look for. They contain nothing real. With a Siteinel account, an agent that opens one is reported as suspicious, and while the behavior check is on it gets a captcha on its next request.

* A page, file or other plugin already using one of these addresses keeps it. No decoy is served there.
* robots.txt asks crawlers to stay away from the decoys, and verified search engines are never flagged. If you have a physical robots.txt file, Siteinel leaves it alone and its settings page shows the lines to add.
* URLs you opened to AI bots get no decoy.
* Decoys are only served over https.
* Responses are sent with `no-store`. If your CDN ignores that, bypass its cache for these three addresses.
* Developers can change the addresses with the `siteinel_honeypot_decoys` filter.

= Does my site need https? =

Yes. Siteinel sends visitors who come over http to the same address on https. It starts doing so after an administrator has opened wp-admin over https, so a site without a working certificate is never redirected. Login, wp-admin and certificate checks (`/.well-known/acme-challenge/`) are left alone. Without https, bots are still blocked, but no decoys are served, and wp-admin shows a notice.

If your site is behind a proxy or CDN, it must send the `X-Forwarded-Proto` header. Pages that your web server or CDN answers from its own cache never reach Siteinel: turn on the redirect to https there too.

= Which languages does Siteinel speak? =

The settings screens come in English, Spanish, French, German, Brazilian Portuguese, Italian and Japanese, following your WordPress language. A regional variant without its own file, such as Mexican Spanish, gets its language's file.

The quick check and the "Access denied" page that visitors see follow the language of the visitor's browser, in the same languages. The question in the picture stays in English, so that it can be drawn.

= Where does Siteinel keep its data? =

In `wp-content/siteinel`, not in the WordPress database, because it checks visitors before WordPress connects to its database. The IP list, AI agent names and recent visit data are in a small SQLite database there. Its file name is random, so it cannot be downloaded by guessing. Settings the early check needs are in `config.php` in the same folder.

If your server has no SQLite support, Siteinel uses files in that folder instead. If `wp-content` is on a network drive shared by several servers, add `define( 'SITEINEL_STORAGE', 'files' );` to `wp-config.php`: SQLite needs a local disk. Deleting the plugin deletes the folder's Siteinel files.

= Can I lock myself out? =

No. `wp-admin`, `wp-login.php` and `wp-cron.php` are never gated (`admin-ajax.php` and `admin-post.php` are checked for visitors who are not logged in), and any error inside the check lets the request through (fail open).

== Screenshots ==

1. Overview: whether your site is guarded, and what Siteinel did. Example numbers.
2. Protection: choose what AI bots may read, and what happens to bots that hide.
3. The quick check a suspected visitor gets. A person can pass it.

== Changelog ==

= 1.1.0 =
* New settings screen with three tabs. Overview: whether your site is guarded, what needs attention, and AI visits. Protection: every setting, grouped by what it does. Connection: account, updates and page cache.
* The AI visits box shows the numbers of the period you choose, together with the graph.
* Says when protection settings are not saved yet, and warns before you block web search engines.

= 1.0.2 =
* The AI visits box also shows how many requests were checked and how many passed. On the dashboard it is at the top, unless you have arranged your boxes.

= 1.0.1 =
* With an account, visits refused because their address is on the list are reported too, once an hour per address, so your dashboard counts them.

= 1.0.0 =
* First release on WordPress.org.
