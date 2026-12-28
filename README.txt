=== Siteinel ===
Contributors: excellentingenuity
Tags: security, ai, bots, crawler, captcha
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Block and challenge AI bots before they read your site.

== Description ==

Siteinel checks every request that reaches PHP on your server, before WordPress and page cache plugins answer it.

Pages that a CDN or the web server itself answers from its own cache never reach PHP, so no plugin can check those requests. If you use Cloudflare, another CDN or LiteSpeed's server cache, set it up as described in the FAQ.

* **By name.** AI bots that say who they are (GPTBot, ClaudeBot, PerplexityBot and others) get 403 Forbidden on the URLs you close to them. The default is the whole site, and you can open any part of it.
* **By address.** Visitors from the published addresses of AI companies get a captcha, or 403 if you choose, even behind the name of a normal browser.
* **By behavior.** Agents that hide both are caught by how they act, and get a captcha that a person can pass.

A box in wp-admin shows how many visits were suspected, challenged and blocked over 24 hours, 7 days and 30 days. Search engines such as Google and Bing are let through, unless you choose to block them.

You can close your site to countries when Cloudflare or another CDN sends the country of a visitor. On paid plans it works without a CDN, with a file from Siteinel. IP geolocation by [DB-IP](https://db-ip.com).

Siteinel works without an account, with the list in this release. A free account at [siteinel.app](https://siteinel.app) updates that list once a year. Paid plans update it more often and add the AI crawlers of big platforms, pushed updates and stronger challenges.

== External services ==

Siteinel is also a service, run by Excellent InGenuity LLC. **Without an account the plugin contacts no server.** Entering a setup code connects your site to `api.siteinel.app`, and from then on the plugin sends:

* When you connect: the setup code, your hostname, the address for pushed updates and the plugin version.
* On your plan's schedule: requests for your plan and the newest list, signed with your site's key.
* About suspicious visits, refused AI bots and refused addresses from the list: IP address, user agent, page path without the query string, time and a few numbers (such as requests per second). Never cookies, form data, names or page content.
* Once an hour (Free: once a day): how many requests passed, got a captcha or were blocked, and why. Numbers only.
* When you block countries on a paid plan: a request for the file that says which country an address is in. Looking an address up happens on your server.
* If you turn on the Siteinel page for blocked visitors (off by default, also available without an account): it names Siteinel and links to an appeal form. Only when a visitor opens that link, your domain, their IP address and the reason of the block go to `siteinel.app`.
* On paid plans, when a suspicious visitor needs a challenge or (Guardian and Sentinel) a check: the visitor's IP address, the signals, and the answer to the challenge.

**Where the lists come from**

The plugin brings a list in `data/baseline-list.json`, with its date. It holds IP addresses and names of AI bots, and the addresses of Google and Bing, which are let through. All its addresses come from files that the operators publish themselves:

* OpenAI: [GPTBot](https://openai.com/gptbot.json), [OAI-SearchBot](https://openai.com/searchbot.json), [ChatGPT-User](https://openai.com/chatgpt-user.json)
* Anthropic: [Claude's bots](https://claude.com/crawling/bots.json)
* Perplexity: [PerplexityBot](https://www.perplexity.ai/perplexitybot.json), [Perplexity-User](https://www.perplexity.ai/perplexity-user.json)
* Common Crawl: [CCBot](https://index.commoncrawl.org/ccbot.json)
* Search engines: [Googlebot](https://developers.google.com/static/search/apis/ipranges/googlebot.json), [Bingbot](https://www.bing.com/toolbox/bingbot.json)

Your site never contacts these addresses. Siteinel's server reads them, and with an account your site gets the newer list from `api.siteinel.app`. That list can also hold addresses that behaved like bots on connected sites, and names that the Siteinel team added. Paid plans add [Amazon's crawlers](https://developer.amazon.com/amazonbot) and, when you block countries, a file with the countries of IP addresses: [IP Geolocation by DB-IP](https://db-ip.com), under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).

The lists hold addresses, names and numbers, never code. Every address is compared on your own server.

**Is an address on the list by mistake?** Use the [appeal form](https://siteinel.app/appeal) or write to help@siteinel.app. A person looks at it.

**Your visitors' data**

Behavior reports improve the shared lists and are deleted after 90 days. Mention them in your privacy policy; WordPress shows a suggested text under Settings → Privacy → Policy Guide. See our [privacy policy](https://siteinel.app/policies/privacy), [service agreement](https://siteinel.app/policies/service) and [payment policy](https://siteinel.app/policies/payment).

== Installation ==

1. Upload the plugin under Plugins → Add New → Upload Plugin, or copy its folder to `/wp-content/plugins/`.
2. Activate Siteinel. Protection starts at once.
3. Open Settings → Siteinel to see visits, choose which URLs are open to AI, and try a challenge.
4. Optional: create an account, add your site there, and enter the setup code.

== Frequently Asked Questions ==

= Does Siteinel work with page caching plugins? =

Yes, with cache plugins that answer from PHP. Siteinel runs its check before WordPress and before they serve a cached copy. Caches in front of PHP are different: see the next questions about CDNs and LiteSpeed. Some cache plugins can also write rules into `.htaccess` that let the web server answer without PHP (WP Super Cache calls this "Expert", W3 Total Cache "Disk: Enhanced"): choose their PHP mode instead. On activation it installs a small must-use plugin. If a cache plugin (WP Rocket, W3 Total Cache, WP Super Cache, LiteSpeed Cache) uses `wp-content/advanced-cache.php`, Siteinel also adds one marked line at the top of that file, and puts it back the next time you open wp-admin if the cache plugin regenerates it. It does not matter which plugin you install first. You do not need to turn caching off. If the file is not writable, the overview under Settings → Siteinel says so.

Challenge and block responses are sent with `Cache-Control: no-store, private` so they are never cached or shown to other visitors.

= I use Cloudflare or another CDN. What should I configure? =

A CDN can answer from its edge cache without ever reaching your server, so no plugin can check those requests. Recommended setup:

* Bypass the edge cache for visitors that carry the `siteinel_allow` cookie, and for responses with the `X-Siteinel` header.
* Do not cache HTML for longer than you are comfortable serving to an unchecked visitor, or use the CDN's own bot rules alongside Siteinel.
* Respect origin `Cache-Control` headers (Cloudflare: "Origin Cache Control" on).
* For push updates on paid plans, allow Siteinel's egress IPs to `/wp-json/siteinel/v1/push` (see the push allowlisting guide).

= My site is behind Cloudflare, a load balancer or another proxy =

Siteinel needs the address of the visitor, not that of the proxy. With "Automatic" under Settings → Siteinel → Protection → Visitor IP source, it recognizes Cloudflare, and proxies in the network of your own server, by their address. For any other proxy, choose the header it sends. There are choices for Akamai, Fastly, Sucuri, load balancers and nginx, and you can name another header under "Advanced proxy settings". Only do this when the proxy is really in front of your site; otherwise a visitor could send a fake header. If nothing is in front of your site, choose "No proxy".

Under "Advanced proxy settings" you can also list the addresses of your proxy. A forwarded address then counts only when it comes from one of them, so nobody can fake one by going around the proxy.

The Help tab shows the address at which Siteinel sees you, so you can check it.

= LiteSpeed server cache =

LiteSpeed's server-level cache can serve pages before PHP runs. Exclude requests with the `siteinel_allow` cookie from the cache (LiteSpeed Cache → Excludes → Do Not Cache Cookies) and keep "Cache Logged-in Users" off for challenged visitors.

= My host disables WP-Cron. Does Siteinel still sync? =

Siteinel pulls list updates, refreshes your account and sends behavior reports from WP-Cron. If `DISABLE_WP_CRON` is set, add a real cron job that requests `wp-cron.php` every minute, for example `* * * * * curl -s https://example.com/wp-cron.php?doing_wp_cron > /dev/null`. Until it runs, protection keeps working on the last list and behavior events wait in a bounded local buffer (at most 500).

= Which AI bots are blocked by name? =

Siteinel checks the user agent first. A bot that identifies itself as AI (GPTBot, ChatGPT-User, ClaudeBot, PerplexityBot, CCBot and others) gets a 403 on every URL you closed to AI bots under Settings → Siteinel → Protection. The default is the whole site. Add exceptions under "URLs open to AI bots"; when a URL matches both lists, the longer rule wins. `/robots.txt` stays readable. Every site starts with the crawlers of AI companies; paid plans add those of big platforms such as Meta, Google and Amazon. New bot names arrive with your list updates, on your plan's schedule, and with plugin releases. Googlebot, Bingbot and other search crawlers are not on this list. Bots that hide their identity are handled by the IP and behavior checks that follow.

= Can I block Google and other search engines? =

Yes, on every plan and without an account: tick "Block web search engines" under Settings → Siteinel → Protection. It is off by default, so search engines are let through. When on, search engines get a 403 on every URL except `/robots.txt`, recognized by their published addresses (Google, Bing and Amazon) and by their user agent. Amazon's search crawlers, Amzn-SearchBot and Amzn-User, follow this setting; Amazonbot, its AI crawler, is blocked with the other AI bots. Your pages will drop out of search results.

= How are agents caught that pretend to be a normal browser? =

With the behavior check, on by default on every plan. It looks for very fast reading (tools such as Go-http-client get a lower limit), several different tools from one address, a visitor that claims to be a browser but lacks that browser's headers, pages read without ever running their script, opened decoys, and a browser driven by software. One weak sign does nothing; a strong one, or several together within an hour, gets the visitor a captcha. An address that the list says to watch needs less. A person can pass it, and nobody is blocked by behavior alone.

An address that gets five captchas wrong within 24 hours, and none right, is refused with 403 Forbidden for the next 24 hours. Passing one starts the count again, and search engines are never blocked by this. With an account, the Siteinel team sees these blocks and can end one early for a person who is bad at captchas. After that, the address is checked like any other. You can turn this off under Settings → Siteinel → Protection.

The check adds a small script to your public pages. It sends five numbers (is the browser automated, traces of automation tools, traces of a browser without a screen, how often the mouse jumped without moving, and how many pages were opened in a row without a touch) and the page path to your own site. It keeps its count from page to page in the browser tab, where it is gone when the tab is closed. It sets no cookie and never reads text, keystrokes or form data. With a Siteinel account, suspicious visits (IP address, user agent, path, time and these numbers) are reported to Siteinel to improve the shared lists. Mention this in your privacy policy. You can turn the check off under Settings → Siteinel → Protection.

= What does a blocked visitor see? =

Only "Access denied." at first. If you turn on "Siteinel page for blocked visitors" under Settings → Siteinel → Protection, they get a page that says why, that this site is protected against AI bots by Siteinel, and where to appeal if it is a mistake. Programs that do not ask for HTML get the same as plain text. The link to the appeal form at siteinel.app contains your domain, the visitor's IP address and the reason. Nothing is sent unless the visitor opens it.

= Where do I find help with robots.txt, llms.txt and sitemaps? =

Under Settings → Siteinel → Help. It has ready texts for your site to copy, says where each file goes and how to check it, and lists how to reach us.

= What does the AI honeypot do? =

It is off by default. When on, your site answers at `/llms.txt`, `/openapi.json` and `/mcp` with decoys that only AI agents look for. They contain nothing real. With a Siteinel account, an agent that opens one is reported as suspicious, and while the behavior check is on it gets a captcha on its next request.

* A page, file or other plugin already using one of these addresses keeps it. No decoy is served there.
* robots.txt asks crawlers to stay away from the decoys, and verified search engines are never flagged. If you have a physical robots.txt file, Siteinel leaves it alone and its settings page shows the lines to add.
* URLs you opened to AI bots get no decoy.
* Decoys are only served over https.
* Responses are sent with `no-store`. If your CDN ignores that, bypass its cache for these three addresses.
* Developers can change the addresses with the `siteinel_honeypot_decoys` filter.

= Does my site need https? =

Yes. Siteinel sends visitors who come over http to the same address on https. It starts doing so after an administrator has opened wp-admin over https, so a site without a working certificate is never redirected. Login, wp-admin and certificate checks (`/.well-known/acme-challenge/`) are left alone. Without https, bots are still blocked, but no decoys are served, and Siteinel's settings screen says so.

If your site is behind a proxy or CDN, it must send the `X-Forwarded-Proto` header. Pages that your web server or CDN answers from its own cache never reach Siteinel: turn on the redirect to https there too.

= Which languages does Siteinel speak? =

The settings screens follow your WordPress language, with the translations from [translate.wordpress.org](https://translate.wordpress.org/projects/wp-plugins/siteinel/). Everybody can add or improve one there.

The quick check and the page for blocked visitors that visitors see follow the language of the visitor's browser: English, Spanish, French, German, Brazilian Portuguese, Italian or Japanese. The question in the picture stays in English, so that it can be drawn.

= Where does Siteinel keep its data? =

In your uploads folder, under `siteinel` and a random name that nobody can guess, for example `wp-content/uploads/siteinel/3f9c…/`. It is not in the WordPress database, because Siteinel checks visitors before WordPress connects to its database. The IP list, AI agent names and recent visit data are in a small SQLite database there. Settings the early check needs are in `config.php` in the same folder. Web servers are told not to serve the folder. In a network of sites, each site has its own.

If your server has no SQLite support, Siteinel uses files in that folder instead. If the uploads folder is on a network drive shared by several servers, add `define( 'SITEINEL_STORAGE', 'files' );` to `wp-config.php`: SQLite needs a local disk. To keep the data outside your website's folder, or when another plugin keeps uploads on a remote store such as S3, name a folder on your server with `define( 'SITEINEL_DATA_DIR', '/path/to/folder' );`. In a network of sites, each site gets its own folder in it. Deleting the plugin deletes the folder's Siteinel files.

= Does it work in a network of sites (multisite)? =

Yes, with sites in folders, on subdomains or on their own domains. Each site has its own settings, list and visitor data, in its own uploads folder. No site sees or uses those of another.

An account counts for one domain only. Every site where Siteinel is active has the protection without an account. A site gets the updates and features of a plan, also of the free one, when its own domain is added at [siteinel.app](https://siteinel.app) and that site is connected with its own setup code. Connecting one site changes nothing for the others. Sites in folders of the same domain share that domain, so only one of them can be connected.

When a site is copied within the network, the copy on another domain starts without an account.

= Can I lock myself out? =

No. `wp-admin`, `wp-login.php` and `wp-cron.php` are never gated (`admin-ajax.php` and `admin-post.php` are checked for visitors who are not logged in), and any error inside the check lets the request through (fail open).

== Screenshots ==

1. Overview: whether your site is guarded, and what Siteinel did. Example numbers.
2. Protection: choose what AI bots may read, and what happens to bots that hide.
3. The quick check a suspected visitor gets. A person can pass it.

== Changelog ==

= 1.2.0 =
* In a network of sites, an account counts only for the site it was connected for. All others have the protection without an account until they are connected themselves.
* Siteinel keeps its data in the uploads folder now, under a random name, and separately for each site of a network. The data of older versions is moved there by itself, and `wp-content/siteinel` is deleted.
* Notices no longer appear all over wp-admin. Only when Siteinel cannot protect the site, the dashboard and the list of plugins say so too. Everything else is on Siteinel's own screen.
* Translations of the settings screens come from WordPress.org now, not with the plugin.
* The readme says more clearly which caches answer before Siteinel can check a visitor.
* An address that gets five captchas wrong within 24 hours, and none right, is blocked for 24 hours. It only counts on your site, and you can turn it off under Protection.
* With an account, the Siteinel team can end such a block early when it is a person who is bad at captchas. The address is then checked like any other.
* New page for blocked visitors, if you want it: why they were blocked, that Siteinel protects the site, and a link to appeal. It is off until you turn it on under Protection.
* New Help tab: robots.txt, llms.txt and sitemap for your site, with texts to copy and how to check them, and how to reach us.
* Siteinel can serve llms.txt for you, built from your pages and kept up to date with your protection settings. AI bots may always read it.
* With the WordPress MCP Adapter, Siteinel can serve /.well-known/ai-catalog.json, so that AI clients find your MCP server (MCP Server Cards, SEP-2127).
* New sites get the rules for AI bots in the robots.txt that WordPress makes. A robots.txt or llms.txt file of your own that no longer matches your settings is named on the overview and under Protection.
* The Help tab checks your robots.txt: lines that do not work, a site closed to search engines, paths it gives away, decoys and AI bots it leaves open. It can add the rules for AI bots to the robots.txt of WordPress for you. A robots.txt file on your server is only read, never changed.
* The behavior check watches every page, also the sign-in page, and keeps count from page to page. Software that clicks once per page, or opens page after page without a touch, is caught now.
* IP address, user agent and behavior are judged together: tools such as Go-http-client have a lower speed limit, several different tools from one address count as a sign, and an address that the list says to watch needs less for a captcha.
* Visitor IP source is automatic now: Siteinel finds the visitor behind Cloudflare and behind a proxy in the network of your server without a setting. The Help tab shows how to check it.
* New under Protection: advanced proxy settings, with the addresses of your own proxy, more CDNs and a header of your choice.
* Captcha answers sent from another website are ignored.
* Block visitors by country, under Protection. On every plan and without an account, the country comes from Cloudflare or another CDN. On paid plans it also comes from a file on your server (IP geolocation by DB-IP).
* The AI visits box shows what became of every request: passed, passed after a captcha, got a captcha, or blocked, and why. The numbers add up to all requests. With an account they are also on your dashboard at Siteinel.
* The Siteinel team can name user agents that always get a captcha.
* Needs WordPress 6.5 or newer.

= 1.1.0 =
* New settings screen with three tabs. Overview: whether your site is guarded, what needs attention, and AI visits. Protection: every setting, grouped by what it does. Connection: account, updates and page cache.
* The AI visits box shows the numbers of the period you choose, together with the graph.
* Says when protection settings are not saved yet, and warns before you block web search engines.

= 1.0.2 =
* The AI visits box also shows how many requests were checked and how many passed. On the dashboard it is at the top, unless you have arranged your boxes.

= 1.0.1 =
* With an account, visits refused because their address is on the list are reported too, once an hour per address, so your dashboard counts them.

= 1.0.0 =
* First public release.
