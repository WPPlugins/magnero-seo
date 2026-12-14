=== Magnero SEO ===
Contributors: magnero
Tags: seo, sitemap, schema, redirects, open graph
Requires at least: 7.1
Tested up to: 7.1
Requires PHP: 8.3
Stable tag: 0.2.3
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Independent SEO toolkit for WordPress: metadata, sitemaps, structured data, redirects and optional services.

== Description ==

Magnero SEO writes the SEO tags of your pages from one resolver, so the title, meta description, canonical link, robots directives and social tags agree. It also has modules for sitemaps, structured data, redirects, a 404 monitor, local and shop SEO, content and link checks, a role policy, a REST API, an optional MCP server, and optional IndexNow and Google connections.

Titles and social tags are on by default; optional modules and every connection are off until you switch them on. Non-public content is kept out of search results. No ranking result is promised.

Every feature that works on your own site is free and needs no account or licence. The optional Magnero platform at https://seo.magnero.app provides an account and the optional remote services: the Google connection (Search Console, Analytics 4, site verification, AdSense earnings, sitemap submission) and the rank tracker. Only those remote services can have usage limits, set by the service itself.

= How to use =

1. Open the **Magnero SEO** menu in the WordPress admin to review the defaults.
2. Optional: run the setup guide from the menu or from the link in the plugin's row on the Plugins screen. It never opens by itself.
3. Edit a post or page and fill in the **Magnero SEO** box in the editor (title, description, social image, robots).
4. Switch on the modules you need under **Overview** (sitemaps, structured data, redirects and others). Optional modules stay off until you do.
5. Connections to other services are optional (see "External services").

Limits: AI features, notifications, visitor measurement, imports from other SEO plugins, CSV and settings export and import, bulk editing, SEO field history, WP-CLI commands and the keyword and PageSpeed tools are not run or validated against real accounts; do not rely on them. Multisite is not supported. Developed against PHP 8.3 and WordPress 7.1.3 only.
Admin screens load nothing from another address; bundled icons and font are listed under "Third-party notices".

== External services ==

By default nothing is sent to any other server. Each feature below is off until an administrator switches it on and, where noted, adds a key, address or consent. This describes the source, not a third-party service's behavior.

Server requests use fixed lists of allowed addresses (no redirects, certificates verified), except the link checker, diagnostics and the platform address. User agent: `Magnero-SEO` (`Magnero-SEO-WordPress` for the platform).

= Central platform (Magnero) =

Purpose: account and the optional remote services (Google connection, AdSense earnings, rank tracker). The address defaults to `https://seo.magnero.app`; the operator can change or disable it with `wp-config.php` constants or the filter `magneroseo_platform_config`.

When: nothing is sent until an administrator starts connecting this site in the optional Magnero service step of the setup guide (pairing, entitlement renewal while connected, or disconnect; see below).

Sent before connecting: nothing (no license, user, visitor or other site data).

Terms: [Magnero platform terms](https://seo.magnero.app/terms). Privacy: [Magnero platform privacy policy](https://seo.magnero.app/privacy).

= IndexNow (off by default) =

Purpose: telling IndexNow search engines that public pages changed. Off until an administrator makes a key and switches it on under Connections.

Sent: one POST to `https://api.indexnow.org/indexnow` with your host name, the key, the key-file address and canonical addresses (at most 10,000) of published, indexable public pages (never drafts, private, password-protected, noindex or redirected pages). No page text, user or visitor data; the request shows your server's IP address. Your site serves the public key file at `<your home address>/<key>.txt` while on. A notification cannot be withdrawn.

[IndexNow documentation](https://www.indexnow.org/documentation). [IndexNow terms](https://www.indexnow.org/terms). No IndexNow privacy policy address is linked here.

= Google: Search Console and Analytics 4 reports (off by default) =

Purpose: read-only reports from your own Google account (the default "direct" source, with your own OAuth client).

When: only after an administrator switches connections on under Magnero SEO → Connections, saves their own "Web application" OAuth client ID and secret and completes Google's consent (read-only scopes `https://www.googleapis.com/auth/webmasters.readonly` and `https://www.googleapis.com/auth/analytics.readonly`). Then only on explicit action (plus token refresh).

Sent:

* `accounts.google.com`: consent page in the administrator's browser (client ID, callback address, scope, one-time state).
* `oauth2.googleapis.com/token` (POST): client ID, the **client secret** (Google's flow requires it) and the authorization code or refresh token. `oauth2.googleapis.com/revoke` (POST): a token, on disconnect.
* `www.googleapis.com/webmasters/v3/sites` and `analyticsadmin.googleapis.com/v1beta/accountSummaries` (GET): readable sites and properties.
* `www.googleapis.com/webmasters/v3/sites/<property>/searchAnalytics/query` and `analyticsdata.googleapis.com/v1beta/properties/<id>:runReport` (POST): property, dates, up to two groupings, one filter text, at most 100 rows.

No visitor, post or user data is sent and no Analytics tag is added. If the connections switch is off, disconnecting removes only the local copy, so also remove access in your Google Account.

[Google Terms](https://policies.google.com/terms), [Google Privacy](https://policies.google.com/privacy).

= Google: URL Inspection, keyword watchlist and PageSpeed (off by default) =

Purpose: URL Inspection shows what Google indexed for one public page; the watchlist and daily rank tracker follow the average position of phrases you choose; PageSpeed runs Lighthouse for public addresses of your site.
When: each has its own off-by-default switch and needs the Google connections switch. Inspection and watchlist reuse the Search Console connection; PageSpeed uses your own Google Cloud API key. Requests follow an explicit action or enabled schedule.

Sent:

* `searchconsole.googleapis.com/v1/urlInspection/index:inspect` (POST): one public page address and the property; the token is in the `Authorization` header.
* `www.googleapis.com/webmasters/v3/sites/<property>/searchAnalytics/query` (POST): property, window (up to 92 days), phrase (or `query` and `date` dimensions for bulk refresh), optional page, device, country, search type (at most 100 rows per page). Results stay on this site. Up to 500 watched keywords.
* `pagespeedonline.googleapis.com/pagespeedonline/v5/runPagespeed` (GET): the public address, strategy, one category and your **API key, as a query parameter in the request address, not a header**.

No page text, visitor or cookie data is sent, but public page addresses and watched phrases leave your site to Google.

Google terms and privacy: linked above.

= Google through the Magnero platform (optional, off by default) =

Purpose: the same reports, inspection and watchlist without your own OAuth client. An administrator must select it; direct stays default and central failure never falls back to your client.

When: only while central is selected and used by a person or an enabled schedule. Connecting sends one unsigned POST: the product name, the full site address, an instance id and the public half of a signing key made for this site. Later signed requests never carry a Google token or client secret; those stay on the platform.

Sent: signed requests to `<platform address>/v1/installations/<id>/google/...` for Search Console and Analytics 4 reports (dates, dimensions, metrics, filter), sitemap submission (`webmasters` scope; your sitemap index address), URL Inspection (one public page address), watch reads (phrase, optional page, device, country, search type, window), Site Verification (`siteverification.verify_only` scope; your verification meta tag token, printed on your home page) and AdSense earnings (`adsense.readonly` scope; last 7, 28 or 90 days, only when someone presses refresh). The platform learns your site address, the mapped property or AdSense account ID and this query metadata, and talks to Google under its own terms. No page text or visitor data is sent. Your site caches AdSense data for up to 7 days (see the FAQ). Revoke it with "Disconnect" in Connections, at the platform, or in your Google account.

Terms and privacy: as for the central platform above; Google's (linked above) apply to the Google side.

= AI suggestions and AI visibility sampling (optional, off by default; not run against a real account) =

Purpose: suggestions for titles, meta descriptions, FAQ and how-to steps; optionally image alternative text; and a free-text prompt for AI visibility sampling, with your own Anthropic API key (stored encrypted).

When: never in the background. A call needs the module switch, your key, a budget and your consent to the exact request you previewed; applying an answer needs a second consent.

Sent: `POST https://api.anthropic.com/v1/messages` and `POST https://api.anthropic.com/v1/messages/count_tokens` only, with your key in the `x-api-key` header: the model, a fixed instruction and the task, language and page parts you approved (at most 12,000 characters, 500 per field). No tool, link or file is sent. An image (at most 128 KiB) goes only after a separate option and your consent to that exact image. Sampling sends only the typed prompt. Anthropic processes this under its own terms.

Endpoints: `https://api.anthropic.com/v1/messages` and `https://api.anthropic.com/v1/messages/count_tokens`. [Anthropic terms](https://www.anthropic.com/legal/commercial-terms), [Anthropic privacy policy](https://www.anthropic.com/legal/privacy).

= Notifications: email and Slack (optional, off by default) =

Sent only after an administrator enables the module and channel with a recipient or webhook (an administrator confirms each email recipient agreed). Email: one plain-text message through `wp_mail`. Slack: one `POST` to your stored, encrypted webhook (`https://hooks.slack.com/services/...`). A message holds only counts of audit findings, sitemap status and a 404 summary, with your site name; no page address, title, text, IP address or user data.

Slack: [webhooks](https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/), [terms](https://slack.com/main-services-agreement), [privacy](https://slack.com/trust/privacy/privacy-policy). Email follows your own mail system's rules.

= Visitor measurement and ad tags (optional, off by default; consent first) =

Purpose: counting visits with Google Analytics 4 or Matomo, showing Google AdSense ads or tagging Google Ads conversions. Nothing is added until an administrator switches a provider on.

Eligible public pages (not cart, checkout or account) carry a script reading WP Consent API and loading provider code in the visitor's browser only after explicit allow: `https://www.googletagmanager.com/gtag/js?id=<your G- or AW- id>`, `https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=<your ca-pub- id>` or `<your Matomo address>/matomo.js`. AdSense and Google Ads need the "marketing" category. The plugin sets no cookie and your server sends nothing to the provider; after consent the provider's script may set cookies and receives visitor data under its terms. Advertising is non-personalized.

Terms: Google's terms and privacy policy (links above), [AdSense terms](https://www.google.com/adsense/new/localized-terms). The Matomo address is YOUR instance; its operator decides processing ([Matomo privacy policy](https://matomo.org/privacy-policy/), [terms](https://matomo.org/website-terms/)).

= ads.txt for AdSense (optional, off by default; sends nothing) =

When switched on, the plugin answers `/ads.txt` of the site itself, without writing a file: the AdSense line for the saved publisher ID plus lines the administrator adds. An existing `ads.txt` file is never touched. Nothing is sent to Google or any other server.

= Link checker (off by default) =

Purpose: find links in your posts that answer 404 or 410. It runs only after an administrator switches it on under Links & images, and a check only when someone with permission queues links.

Sent: to the linked site, one HEAD request (GET after 405 or 501) and, if needed, one GET of `/robots.txt`, never with `Authorization`, cookie or referrer. That operator sees the address, time, user agent and your server's IP address; no page text or visitor data. Only public addresses on ports 80 and 443, never private or local networks.

= Diagnostics: site self-checks (off by default) =

Requests start only after an administrator switches Diagnostics and its request option on and starts a check. Your server then requests its own robots.txt, sitemaps and public pages and, in the robots.txt import preview, the address typed in, under the link checker's limits (public addresses, ports 80 and 443, no `Authorization`, cookie or referrer). A typed address's operator sees the address, time, user agent and your server's IP address.

= Map links =

A Local SEO location can show a plain link to Google Maps or OpenStreetMap (only if you choose one); nothing is requested unless a visitor follows it.

== Installation ==

1. Upload the `magnero-seo` folder to the `/wp-content/plugins/` directory, or upload the plugin zip file on the Plugins screen.
2. Activate the plugin on the Plugins screen.
3. Open the Magnero SEO menu to review the defaults. Optional modules, including the connections to other services, stay off until you switch them on.
4. Optional: open the setup guide from the menu or the plugin row link on the Plugins screen. It never opens by itself and you can skip it.

Configuration: the settings live under Magnero SEO → General settings; modules are switched on under Overview; connections to other services are under Connections. Per-post and per-term SEO fields are in the editor box.

== Frequently Asked Questions ==

= Does it send data to other services? =

Not by default. Nothing is sent until an administrator switches one of these on or starts it: IndexNow; Google directly with your own OAuth client (Search Console and Analytics 4 reports); the Google tools (URL Inspection, keyword watchlist, PageSpeed); the Magnero platform (pairing this site, and Google through it, including sitemap submission, site verification and AdSense earnings); Anthropic AI suggestions; notifications by email or Slack; visitor measurement and ad tags (Google Analytics 4, Matomo, Google AdSense, Google Ads); the link checker; and the diagnostics self-checks. The platform pairing is also an opt-in action started by an administrator. Each has its own switch and is off by default. See "External services" for what each one sends, when, and what stays on your site.

= Does it track my visitors? =

Not by default: no tracking code, and no cookie of its own. If an administrator switches on visitor measurement, a page loads the provider's script (Google Analytics 4, Matomo, Google AdSense or Google Ads) only after the visitor's explicit consent, and then the provider's own cookies and data handling apply. The optional 404 monitor stores the path of a missing page with a count and the first and last time seen, and no visitor details.

= Does it work together with another SEO plugin? =

No. If Rank Math, Yoast SEO, SEOPress or All in One SEO is active, Magnero SEO prints no title, robots, canonical or social tags and removes no hook of that plugin. Use the sitemap, structured data and redirect modules of only one SEO plugin at a time.

= Does it clear page caches when SEO data changes? =

Yes. When Magnero SEO saves post or term SEO data or site-wide SEO settings outside a normal post save (admin screens, bulk edits, REST, MCP or imports), it calls the local purge hooks of SiteGround Speed Optimizer, WP Rocket, LiteSpeed Cache, W3 Total Cache and WP Super Cache once on shutdown (only if that plugin is installed on your site; nothing is sent to an external service). Custom caches and CDNs can also hook the `magneroseo_after_save` action (`$type`, `$ids`).

= What does the plugin store on my site and how is it cleaned up? =

Secrets are stored only encrypted, bound to this site's salts or a `MAGNERO_SEO_SECRET_KEY` setting, and never shown or logged. Switching a feature off or deactivating the plugin sends nothing more and deletes nothing; data stays until an administrator empties it or deletes the plugin with the data deletion option on.

* IndexNow: a queue of at most 20,000 page IDs and 200 history entries over 30 days.
* Google reports: client ID, properties and the last report tables (search queries, page addresses). Disconnecting tries to drop them without reporting success.
* Google tools: bounded rows. Disconnecting Search Console cancels waiting jobs and removes its inspection results and keyword history in separate writes, so cleanup is never called complete; watched items and the PageSpeed key stay. Cleanup needs WordPress cron.
* Central: sealed pairing, saved pin and bounded results, removed by age; results of another pin become unreachable, not deleted.
* AdSense earnings cache (financial data): site transients (`magneroseo_adsense_earnings_*`) holding the last fetched 7-, 28- and 90-day estimated earnings, currency, page views, clicks, RPM and AdSense account ID for up to 7 days; cleared on disconnect, on AdSense account change, when the broker reports no mapped account or link, or on uninstall.
* Rank tracker: `{prefix}magneroseo_rank_series` daily position, clicks and impressions table (up to 16 months / 480 days retention, up to 500 watched keywords), plus small state/schema options; table dropped and options deleted on uninstall.
* Sitemap submission record: automatic-submission switch and last submission address/time/result (no Search Console listing is stored); deleted on uninstall.
* Link checker: at most 2,000 queued links and result rows over 30 days, no body or header.

= Does it delete its data when the plugin is deleted? =

Not unless you ask it to. Deactivating never deletes data, and deleting keeps it by default. To remove it, turn on "Also delete all Magnero SEO data" under Magnero SEO → General settings before deleting the plugin. The plugin then removes only what is on its own fixed list of stored data, by exact name: its settings, SEO fields, check results, redirect rules and tables, secrets, pairing state and the data of its optional features. Data of other plugins is kept. On a multisite network nothing is deleted.

= Does deleting the plugin disconnect Google or IndexNow? =

No. Neither deactivating nor deleting contacts Google, IndexNow, the central platform, Anthropic, Slack or a measurement provider. Disconnect each Google service on the Connections screen first; that revokes only the direct token (nothing at the central service, no license). IndexNow has no account: its key file stops being served when the module is switched off or the plugin is deactivated or deleted.

= What happens to my stored data when the plugin is updated? =

Nothing is converted automatically. Older data is converted only by the data check under Magnero SEO → Tools & data; newer, unknown or changed data is left as it is and reported.

= What does the package contain? =

Titles, meta descriptions, canonical links, one robots tag and social tags with per-post and per-term overrides; XML and HTML sitemaps, structured data, redirects with a 404 monitor, Local SEO and shop SEO (all off by default); content, link and site checks that read data stored on your site; a role policy; a setup guide, an admin menu and a REST API under `magnero-seo/v1` whose routes check capabilities.

= What is not in the package yet, and what is not validated? =

Not available: scheduled or automatic import, export or backup, a recorded history for the site settings, the redirect rules or the template library, and a central panel for several sites (a separate application, not part of this plugin).

In the development source but not run and not validated, so do not rely on them: AI suggestions and sampling, notifications and visitor measurement; import from other SEO plugins and export and import of the settings file and of a CSV file of SEO fields (continuing a large import part by part is incomplete); bulk SEO editing; SEO field history with a restore; bulk link editing; further structured-data types; the `wp magnero-seo` WP-CLI commands; and the keyword watchlist and PageSpeed tools. Their presence does not mean they are complete. The central platform, the Google connection through it, AdSense earnings, sitemap submission, site verification, URL Inspection and the rank tracker run live against https://seo.magnero.app.

Multisite networks are not supported. The product plan is larger than this package; do not assume that a feature that is not named is included. The plugin is developed against PHP 8.3 and WordPress 7.1.3. No other versions are claimed to work.

= What can the MCP server do? =

It is off by default. An assistant that you connect yourself can use the SEO functions of this site as a signed-in WordPress user, within that user's rights. It needs the WordPress Abilities API and the separate MCP Adapter plugin, works over HTTPS only, is read-only until a second switch allows changes, and logs the changes made. Its Google and IndexNow tools contact those services only as described under "External services". What an assistant's provider does with the data it reads is governed by that provider.

= Which WP-CLI commands exist? =

The `wp magnero-seo` commands are connected in this development source but have not been run, and nothing is promised to work. They run the same services as the admin screens, make no request to another server, and need WP-CLI's `--user` (except `contract`, which prints the formats and exit codes).

== Changelog ==

= 0.2.3 =
* WordPress.org review fixes: all input is sanitized where it is read, every state-changing action checks a nonce and the user's capability, and all output is escaped.
* Translations are served by WordPress.org in the directory package.
* The setup guide is optional and never opens on its own.
* The Plugin URI now points to https://magnero.com/seo/.

= 0.2.2 =
* New: after the plugin changes SEO data or settings, the page cache of SiteGround Speed Optimizer, WP Rocket, LiteSpeed Cache, W3 Total Cache or WP Super Cache is purged for the changed pages (or the whole site); other plugins can hook `magneroseo_after_save`.
* New: post type archives (for example /projects/) are listed in the sitemap, and /sitemap_index.xml redirects to the sitemap index.
* New: when SEO data from Rank Math, Yoast or SEOPress is found, the plugin offers to import it (preview first).
* New: a warning when a setting belongs to a switched-off module, and when no default sharing image is set.
* MCP: the server describes its current mode (read-only or changes allowed), write tools are hidden while read-only, the tool list is much smaller (full help through magnero-seo-help), and every tool accepts expected_fingerprint.
* The keyword watchlist has one limit of 500 keywords for every site; plan limits are applied by the Magnero service.

= 0.2.1 =
* Fix: connecting an account whose only sites are free local sites no longer fails.
* Fix: the notification queue no longer locks up when the weekly summary is on.
* Fix: tracking code is no longer printed on cart, checkout and account pages of a shop.
* Fix: the sitemap no longer fails on Multisite when author sitemaps are on, and WooCommerce no longer marks the plugin as incompatible with its order storage.
* Fix: sites with more than 50 keywords in the online rank tracker refresh all of them.
* Security and reliability fixes from a full code review: admin actions accept POST requests only, stored data is read without unserializing, and several smaller fixes.

= 0.2.0 =
* The optional Magnero online service has its own plans for the Google features it runs remotely; when the service declines a request, the plugin shows a short notice and keeps the Google connection. Local features are not limited.
* Disconnecting the site from the panel now frees its seat.
* Licence keys are fixed in production builds.
* The GPL-2.0 licence text, trademark and third-party notices ship with the plugin.

= 0.1.0 =
* Titles, meta descriptions, canonical, robots, Open Graph and Twitter tags, settings, per-post and per-term fields and the REST API.
* In the code and awaiting validation: XML and HTML sitemaps, structured data, redirects and the 404 monitor, Local SEO and shop SEO, content, link and site checks, role policy, setup guide, MCP server, the optional IndexNow and Google connections, and the Magnero SEO admin screens.
* Versioned stored data with an explicit, batched data check; data of a newer version is never overwritten.
* Uninstall keeps data by default; deleting everything is an opt-in setting.

== Upgrade Notice ==

= 0.2.3 =
Security hardening from the WordPress.org review (sanitizing, nonces, escaping); the setup guide no longer opens by itself. No data changes.

= 0.2.2 =
Purges page caches after SEO changes, adds post type archives and /sitemap_index.xml to the sitemap, and offers to import Rank Math or Yoast data. No data changes.

= 0.2.1 =
Fixes connecting accounts whose sites are all local test sites, a notification queue lock-up and several security issues found in a full code review. No data changes.

= 0.2.0 =
Shows the answers of the online service for its remote Google features and frees the site's seat when you disconnect it. No data changes.

= 0.1.0 =
Data goes to other services only if an administrator switches on IndexNow, connects Google or switches on one of the Google tools (all off by default); see External services.

== Trademark ==

The code of this plugin is licensed under GPL-2.0-or-later (see the LICENSE file). The names "Magnero" and "Magnero SEO" and the logos are trademarks of Magnero and are not licensed under the GPL. A modified or redistributed copy must use another name and must not present itself as Magnero SEO or use Magnero's update or platform services under Magnero's name.

== Third-party notices ==

* Manrope font, SIL Open Font License 1.1: `assets/admin/fonts/OFL-Manrope.txt`.
* Hugeicons Free icons, MIT License: `assets/admin/hugeicons/LICENSE.txt`.

No other third-party code is bundled in the plugin's scripts or stylesheets.
