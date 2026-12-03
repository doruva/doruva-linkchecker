<p align="center"><a href="https://doruva.com/en/products/wordpress-plugins/doruva-linkchecker/"><img src=".github/assets/social-preview.png" alt="Doruva Linkchecker" width="100%"></a></p>

<h1 align="center"><img src=".github/assets/icon.svg" alt="" width="40" height="40" align="top"> Doruva Linkchecker</h1>

<p align="center">See how your content is connected on one interactive map, find orphan pages, get link suggestions and fix broken links in bulk.</p>

<p align="center"><a href="https://github.com/doruva/doruva-linkchecker/releases/latest"><img alt="version 1.0.3" src="https://img.shields.io/badge/version-1.0.3-0e7a57?style=flat-square"></a> <img alt="WordPress 6.4+" src="https://img.shields.io/badge/WordPress-6.4%2B-21759b?style=flat-square"> <img alt="tested up to 7.1" src="https://img.shields.io/badge/tested_up_to-7.1-21759b?style=flat-square"> <img alt="PHP 7.4+" src="https://img.shields.io/badge/PHP-7.4%2B-777bb4?style=flat-square"> <a href="LICENSE"><img alt="license GPLv2+" src="https://img.shields.io/badge/license-GPLv2%2B-0b0f14?style=flat-square"></a></p>

<p align="center"><a href="https://github.com/doruva/doruva-linkchecker/releases/latest"><b>Download the latest release</b></a> · <a href="https://doruva.com/en/products/wordpress-plugins/doruva-linkchecker/">Product page</a> · Made by <a href="https://doruva.com">Doruva</a></p>

## Description

Doruva Linkchecker shows on one screen how well your posts and pages are linked to each other. It builds an index of every link in your content, draws an interactive map of your site, highlights pages that nothing links to (orphans) and helps you pull them back into your site with one-click link suggestions. It also checks your links and lets you fix broken ones everywhere at once.

### Internal linking dashboard

* A link health score from 0 to 100 with a transparent breakdown.
* Counts of orphans (no inbound links), dead ends (no outbound links), weakly linked pages and broken links.
* A sortable, filterable table of all content with inbound, outbound, external and broken link counts, word count, type, category and a colour-coded status.
* CSV export.

### Interactive link map

* Force-directed graph of all your content, rendered on canvas so that thousands of pages stay smooth.
* Node size shows inbound links, colours show link status, content type or category. Orphans are drawn in red on an outer ring so they stand out.
* Hover to highlight neighbours (inbound and outbound links in different colours), click to open a side panel with details, inbound/outbound lists, edit/view buttons and link suggestions.
* Search to focus a page, filters by type, category and status, cluster by category, freeze physics, fit to screen, dark and light canvas, full screen and PNG export.

### Link suggestions

* For any page, see which other pages already mention its topic and should link to it – with the exact sentence highlighted.
* Insert the link with one click. The edit is block-safe, creates a revision and can be undone.
* Turkish-aware text matching: Turkish lowercase rules (I/ı, İ/i), suffix stripping (eklentileri → eklenti) and Turkish + English stopword lists.
* A block editor sidebar shows inbound/outbound counts and suggestions while you write. Outbound suggestions are inserted directly into the editor.

### Broken link checker

* Internal links are verified against your own content: deleted, trashed, draft, private and scheduled targets, missing files and 404 pages.
* External links are checked only after you opt in, with HEAD requests and GET fallback, timeouts, parallel requests, per-host rate limiting and a clear user agent.
* Statuses: OK, redirect (with final URL), broken (4xx/5xx), timeout, DNS error and SSL error.
* Actions: edit the URL everywhere, unlink (keep the text), mark as not broken, recheck, add nofollow, open in editor – individually or in bulk, with undo.
* Smart fix suggestions for broken internal links when a similar page exists.
* Optional strike-through of broken links on the site, optional email digest and admin bar counter (all off by default).

### Reports

* Anchor text distribution with over-optimised, generic and ambiguous anchors.
* Most linked external domains with nofollow and broken counts.
* Links pointing to redirects, with one-click update to the final URL.

### Also included

* Incremental re-indexing when content is saved, trashed, deleted or its slug changes.
* Resumable batch scanning with a progress bar plus WP-Cron background processing.
* Menus, widgets, block template parts and custom fields (including ACF text fields) can be scanned.
* Dashboard widget and WP-CLI commands: `wp doruva-linkchecker scan`, `wp doruva-linkchecker check`, `wp doruva-linkchecker stats`.
* Developer hooks: `doruva_lc_modules`, `doruva_lc_post_sources`, `doruva_lc_key_phrases`, `doruva_lc_suggestions`, `doruva_lc_resolve_internal`, `doruva_lc_health_score`, `doruva_lc_capability` and more.

### Privacy

Doruva Linkchecker does not track you and does not send any data to Doruva. External link checking is off by default. When you enable it, your server requests the external URLs found in your content (HEAD, then GET when needed) using the user agent `DoruvaLinkchecker/1.0.0` followed by your site URL, so that site owners can identify the requests. Internal links are checked against your own database or with requests to your own site.

## Installation

1. Upload the `doruva-linkchecker` folder to `/wp-content/plugins/`, or install the plugin from the Plugins screen.
2. Activate the plugin. The first scan starts in the background automatically.
3. Open **Linkchecker → Overview** to follow the scan and see your link health.
4. Optional: enable external link checking under **Linkchecker → Settings**.

## Frequently Asked Questions

### What is an orphan page?

A published page or post that no other content links to. Visitors and search engines can hardly find it. Menu and widget links are not counted, because they do not pass context the way links in content do.

### Does the plugin slow down my site?

No. Nothing is loaded on the front end unless you enable the optional strike-through of broken links. Scanning and checking run in small batches in the admin or in the background.

### Will it contact other websites?

Only if you enable external link checking. Internal links are checked against your own content.

### Is inserting a suggested link safe?

The link is added around the exact phrase inside a paragraph, list item or similar text block, never inside headings, buttons or existing links. A revision is saved and you can undo the change right after.

### How is the link health score calculated?

It starts at 100 and subtracts weighted penalties for the share of orphans, dead ends and weakly linked pages, the share of broken links and a low average number of inbound links. The Overview screen shows the breakdown.

### Can I scan custom post types?

Yes, every public post type can be selected in the settings.

### Does it work with large sites?

Scans run in resumable batches and the map is drawn on canvas with a Barnes–Hut force layout, so graphs with several thousand pages stay interactive.

### What happens when I delete the plugin?

Its tables and settings are removed, unless you enabled "Keep data when the plugin is deleted".

## Screenshots

**Overview with link health score, status distribution and orphans to fix.**

<img src=".github/assets/screenshots/screenshot-1.png" alt="Overview with link health score, status distribution and orphans to fix." width="100%">

**Interactive link map (dark canvas) with neighbour highlighting and the side panel.**

<img src=".github/assets/screenshots/screenshot-2.png" alt="Interactive link map (dark canvas) with neighbour highlighting and the side panel." width="100%">

**Content table with inbound/outbound counts and status badges.**

<img src=".github/assets/screenshots/screenshot-3.png" alt="Content table with inbound/outbound counts and status badges." width="100%">

**Link suggestions with highlighted sentences and one-click insert.**

<img src=".github/assets/screenshots/screenshot-4.png" alt="Link suggestions with highlighted sentences and one-click insert." width="100%">

**Broken links with fix suggestions and bulk actions.**

<img src=".github/assets/screenshots/screenshot-5.png" alt="Broken links with fix suggestions and bulk actions." width="100%">

**Reports: anchor texts, external domains, redirected links.**

<img src=".github/assets/screenshots/screenshot-6.png" alt="Reports: anchor texts, external domains, redirected links." width="100%">

**Block editor sidebar.**

## Changelog

### 1.0.3

* Security: external link checking can no longer be used to reach private, loopback, link-local or cloud-metadata addresses, including through redirects. Every address is checked before each request and blocked URLs are reported as "blocked". Internal links are always checked on the site's own address.
* Security: authors no longer see titles or text snippets from other users' private posts in the link panel and suggestions.
* Security: CSV export also guards against formulas preceded by spaces or line breaks.
* Performance: lower memory use when scanning and fixing links on large sites; two fewer database queries per page view on new installs.
* Fix: uninstall on multisite now cleans up every site, not only the first 100.
* Translation: fixed a broken entry in the Turkish translation.

### 1.0.2

* Links: the plugin page link now points to the new doruva.com product page (English, with the Turkish page in the Turkish translation).

### 1.0.1

* Brand: the admin menu icon and page header now use the official Doruva mark.
* Brand: the admin interface accent colour is now Doruva green (#0e7a57, WCAG AA with white text).

### 1.0.0

* First release.

## Upgrade Notice

### 1.0.0

First release.

## Installation from this repository

The easiest way is the ready-to-install ZIP on the [latest release](https://github.com/doruva/doruva-linkchecker/releases/latest) page: upload it under **Plugins → Add New → Upload Plugin** and activate it.

To use the source instead, clone the repository into `wp-content/plugins/doruva-linkchecker` (the folder must be named `doruva-linkchecker`) and activate the plugin.

## License

GPLv2 or later. See [LICENSE](LICENSE).
