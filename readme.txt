=== CommunityTech Workflow ===
Contributors: communitytech
Tags: elementor, mcp, automation, rest-api, workflow
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.6.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Companion plugin for CommunityTech automation workflows. Exposes REST API endpoints for MCP integrations and future workflow tooling.

== Description ==

CommunityTech Workflow is a modular companion plugin that bridges WordPress/Elementor with external automation tools (MCP servers, CI/CD, etc.).

**Current Modules:**

* **Elementor Kit Settings** — Exposes global colors, typography, and theme style via REST API endpoints, enabling programmatic read/write of the Elementor design system.
* **Elementor CSS Manager** — Regenerate Elementor CSS files after programmatic page data updates.
* **Elementor Widget Registry** — Discover all registered widgets, their controls, content fields, and categories via REST API.
* **SiteSEO** — Read and update SEO metadata per post/page, audit SEO completeness across the site, and read/update global SiteSEO settings.
* **Elementor Render Rebuild** — Force Elementor to rebuild rendered HTML (post_content) after programmatic data updates via REST API.
* **WP Options** — Read, update, and delete wp_options entries via REST API (admin only).
* **Updates** — Update plugins and themes one at a time via REST API. The current copy is zipped into `wp-content/communitytech-rollback/` before each update, so the update can be undone in seconds. That folder is closed to visitors on Apache, LiteSpeed and IIS; on nginx it relies on unguessable file names.

The plugin uses an auto-discovery module system. Drop a new module folder into `includes/modules/` and it will be picked up automatically.

== Installation ==

1. Upload the `communitytech-plugin` folder to `/wp-content/plugins/`.
2. Activate via the Plugins admin page.
3. Visit the **CommunityTech** menu item to see module status and available endpoints.

== REST API Endpoints ==

All endpoints require authentication (Application Passwords or cookie auth).

= Elementor Kit =

* `GET  /wp-json/communitytech/v1/elementor/kit`             — Full kit settings
* `POST /wp-json/communitytech/v1/elementor/kit`             — Update kit settings (merge)
* `GET  /wp-json/communitytech/v1/elementor/kit/colors`      — Global colors
* `POST /wp-json/communitytech/v1/elementor/kit/colors`      — Update global colors
* `GET  /wp-json/communitytech/v1/elementor/kit/typography`   — Global typography
* `POST /wp-json/communitytech/v1/elementor/kit/typography`   — Update global typography
* `GET  /wp-json/communitytech/v1/elementor/kit/theme-style`  — Theme style settings
* `POST /wp-json/communitytech/v1/elementor/kit/theme-style`  — Update theme style
* `GET  /wp-json/communitytech/v1/elementor/kit/css-variables` — CSS variable map (read-only)

= Elementor CSS =

* `POST /wp-json/communitytech/v1/elementor/css/regenerate`    — Regenerate CSS for a page (requires post_id)

= Elementor Widgets =

* `GET  /wp-json/communitytech/v1/elementor/widgets`            — List all registered widgets
* `GET  /wp-json/communitytech/v1/elementor/widgets/categories` — Widget categories with counts
* `GET  /wp-json/communitytech/v1/elementor/widgets/<name>`     — Single widget detail with controls

= SiteSEO =

* `GET  /wp-json/communitytech/v1/siteseo/post/<id>`    — Get all SEO meta for a post/page
* `POST /wp-json/communitytech/v1/siteseo/post/<id>`    — Update SEO meta for a post/page
* `GET  /wp-json/communitytech/v1/siteseo/audit`        — Audit SEO completeness across posts
* `GET  /wp-json/communitytech/v1/siteseo/settings`     — Read global SiteSEO configuration
* `POST /wp-json/communitytech/v1/siteseo/settings`     — Update global SiteSEO configuration

= Elementor Render =

* `POST /wp-json/communitytech/v1/elementor/render/rebuild` — Rebuild rendered HTML for a page (requires post_id)

= WP Options =

* `GET    /wp-json/communitytech/v1/options?names=opt1,opt2` — Read options
* `POST   /wp-json/communitytech/v1/options`                 — Update options (body: `{"options":{"key":"value"}}`)
* `DELETE /wp-json/communitytech/v1/options`                  — Delete options (body: `{"names":["opt1","opt2"]}`)

= Updates =

* `GET  /wp-json/communitytech/v1/updates`                  — Fresh list of plugin, theme and core updates, with any saved copy
* `POST /wp-json/communitytech/v1/updates/plugin`           — Save the current copy, then update (body: `{"item":"elementor/elementor.php"}`)
* `POST /wp-json/communitytech/v1/updates/theme`            — Save the current copy, then update (body: `{"item":"hello-elementor"}`)
* `POST /wp-json/communitytech/v1/updates/plugin/rollback`  — Put back the copy saved before the last update
* `POST /wp-json/communitytech/v1/updates/theme/rollback`   — Put back the copy saved before the last update

Requires the `update_plugins` and `update_themes` capabilities. Only one update or rollback runs at a time on a site (others get HTTP 409). `GET /updates` returns HTTP 502 if WordPress.org could not be reached, rather than an empty list. One saved copy is kept per plugin or theme. Before updating a plugin, its partner plugin is saved too (the installed plugin whose folder name it extends, e.g. `gosmtp` for `gosmtp-pro`, `elementor` for `elementor-pro`); if the update changes the partner, that copy is kept and rolling back the plugin also rolls back the partner. Any other plugin or theme whose version changed during an update is listed under `also_changed`. A rollback reply lists partner rollbacks under `partners`; a partner that could not be put back has an `error` there while the reply is still HTTP 200. After a rollback Elementor's cache (stored widget output and CSS) is cleared, because otherwise pages can keep showing what the newer version rendered. The clear runs at the start of the next request to the site that loads Elementor (the rollback request itself still runs the replaced code), and only one request does it. The rollback reply's `elementor_cache` is an object (it was a string in 1.6.1): `{"status":"due","id":"…","requested":<time>}`. `GET /updates` reports the latest one under `elementor_cache` (`null` before any rollback) with the same `id`, a `status` of `cleared`, `not active`, `error: …`, `due` (not yet run) or `clearing` (started but never finished), and `done` (time) once finished. On multisite only the site whose endpoint was called is cleared. Rolling back restores files only; database changes made by the newer version are not undone, so use a full backup if a rollback alone does not fix the site.

== Changelog ==

= 1.6.2 =
* Fix: the Elementor cache clear after a rollback now runs on the next request. Clearing inside the rollback request failed when Elementor itself had just been rolled back. The rollback reply's `elementor_cache` is now an object (it was a string), and `GET /updates` reports the outcome.

= 1.6.1 =
* Fix: a rollback now clears Elementor's cache, so pages stop showing widget output from the version that was rolled back.

= 1.6.0 =
* New: Updates module — update plugins and themes one at a time via REST API, keeping the previous copy so an update can be rolled back.
* Requires WordPress 6.2 or later.

= 1.5.0 =
* New: Redirects module — 301 redirects managed via the communitytech_redirects option.

= 1.4.2 =
* Add: Writable SiteSEO global settings endpoint (POST /siteseo/settings) with whitelisted option-group updates.

= 1.4.1 =
* Add: Option search endpoint (GET /options/search?pattern=...) for querying wp_options by LIKE pattern.

= 1.4.0 =
* New: WP Options module — read, update, and delete wp_options entries via REST API. Restricted to administrators.

= 1.3.0 =
* New: Elementor Render Rebuild module — force Elementor to rebuild rendered HTML (post_content) after programmatic _elementor_data updates via REST API.

= 1.2.0 =
* New: SiteSEO module — read/update per-post SEO metadata, audit SEO completeness across the site, and read global SiteSEO settings.

= 1.1.0 =
* New: Elementor Widget Registry module — discover all registered widgets, controls, and content fields via REST API.
* Fix: CSS regeneration endpoint — use correct `get_path()` method instead of non-existent `get_file_path()`.

= 1.0.2 =
* Tested up to WordPress 6.9.

= 1.0.1 =
* Fix plugin and author URIs to communitytech.co.uk.
* Add GitHub-based auto-updates via plugin-update-checker.

= 1.0.0 =
* Initial release.
* Elementor Kit Settings module with full REST API for global colors, typography, and theme style.
