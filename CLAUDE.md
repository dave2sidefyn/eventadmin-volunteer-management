# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

**EventAdmin – Volunteer Management** is a WordPress plugin for managing volunteers at events. It allows organizers to create shifts, volunteers to self-register, and tracks sign-ups/cancellations.

- **Requires:** WordPress 5.8+, PHP 8.0+
- **No build system** – pure PHP plugin, no npm/composer/Makefile
- **Text domain:** `eventadmin-volunteer-management`

## Development Setup

This is a traditional WordPress plugin. To develop:
1. Symlink or copy this directory into a WordPress installation's `/wp-content/plugins/eventadmin-volunteer-management/`
2. Activate via WP Admin → Plugins
3. No compilation steps required

## Architecture

### Entry Point
`eventadmin-volunteer-management.php` – bootstraps the plugin, registers hooks, and includes all files from `includes/`.

### Custom Post Type & Data Storage
- **Post type:** `eventadmin_shift` – represents a single shift; not publicly queryable
- **Taxonomy:** `eventadmin_shift_category` – hierarchical departments with color term meta (`term_color`)
- **Shift meta keys:** `shift_start`, `shift_end`, `max_volunteers`, `assigned_user_{USER_ID}` (one entry per assigned volunteer)
- **User meta keys:** `eventadmin_phone`, `magic_login_token`, `magic_login_expire`, `eventadmin_password_set` (volunteer chose their own password — accounts otherwise only hold a random one), `eventadmin_password_prompt_dismissed`, `eventadmin_email_on_assign` / `eventadmin_email_on_unassign` / `eventadmin_email_reminders` ('0' = the volunteer switched off, in `[eventadmin_profile]`, the confirmation for their own sign-ups / own cancellations / the shift reminders; unset = on; checked via `eventadmin_volunteer_wants_email()` — manager-initiated emails and organizer emails ignore it; the reminder box only shows while reminder days are set), `eventadmin_department` (department term ID, one entry per linked department — admin-assigned via user-edit.php or self-subscribed via `[eventadmin_profile]`; used to target department-specific announcements independent of shift history), `eventadmin_shift_access_department` (department term ID, one entry per department the volunteer may sign up in — admin-only via the Volunteers page "Edit departments" modal, deliberately separate from `eventadmin_department` so a volunteer can't widen their access by ticking a notification box; only enforced while `eventadmin_restrict_shifts_to_departments` is on)
- **Plugin options:** prefixed `eventadmin_*` (limits, notification templates, sender config). `eventadmin_show_credit` (Settings → Display, default 0 — wordpress.org requires credit links to be opt-in) adds a "Volunteer scheduling with EventAdmin" line via `eventadmin_credit_html()` under the shift selector, open positions and sign-up form, once per page

No custom database tables – everything uses WP post meta, user meta, and options.

### Key Modules (`includes/`)

| File | Purpose |
|------|---------|
| `post-types.php` | Registers `eventadmin_shift` CPT and `eventadmin_shift_category` taxonomy. Shift add/edit screens are forced to the classic editor (`use_block_editor_for_post_type` → false): in the block editor the "Shift details" metabox hid below a blank page canvas and "Add Shift" looked broken (3.10.2). Keep `show_in_rest` on for the REST API. Since 3.10.3 "Add Shift" (`post-new.php?post_type=eventadmin_shift`, menu item hidden by default) redirects on `load-post-new.php` to the Manager with `eventadmin_new_shift=1`, which opens the "+ Add shift" window (`eventadmin_redirect_add_shift_to_manager()` in `admin/dashboard-menu.php`, flag handled in `shift-details-modal.js`); the classic screen remains only for editing via "All Shifts" |
| `helpers.php` | Core validation logic: shift limits (year/month/week/day), overlap prevention, magic link auth, role registration |
| `registration.php` | Public registration form ("I'm new" / "I already have an account" views); creates users with `eventadmin_volunteer` role; self-registration can be switched off (`eventadmin_allow_self_registration`, Settings → General → Registration, default on): then only the login view shows, a direct POST is refused, magic link / Nextend never grant the volunteer role, and cockpit/shift selector/assign AJAX require the volunteer role or a manage capability (`eventadmin_current_user_may_volunteer()`); supports magic link login and Nextend Social Login (volunteer role only assigned on Nextend's own hooks when started from the volunteer page — never on `wp_login`) |
| `password-login.php` | Optional email + password login (`eventadmin_allow_password_login`, off by default): login on the volunteer page via `wp_signon()` with per-email/IP lockout, "set a password" banner in the cockpit, password field in the profile; the login link stays the sign-up, invitation and "forgot password" path |
| `shiftselector.php` | Shortcode `[eventadmin_shiftselector]` – AJAX-driven frontend for signing up/cancelling shifts |
| `cockpit.php` | Shortcode `[eventadmin_cockpit]` – tabbed volunteer dashboard aggregating shiftselector + profile |
| `profile.php` | Shortcode `[eventadmin_profile]` – volunteer profile editing (name, phone, email) |
| `page-cache.php` | Keeps pages with the volunteer shortcodes out of page caches/CDNs: `DONOTCACHEPAGE`, LiteSpeed no-cache hook, no-store headers also for logged-out visitors, reload on back/forward-cache restore. Detected on `template_redirect` via `has_shortcode()`, with a `pre_do_shortcode_tag` fallback. `[eventadmin_open_positions]` stays cacheable |
| `notifications.php` | Email notifications on signup/cancellation; reminders (hourly cron) are due at `eventadmin_email_reminder_hour` (0–23, site time zone, default 9, Settings → Communication → Reminders) on the day N days before the shift (N from `eventadmin_email_reminder_days`, 0 = shift day); sent on the first run within 12 h after that moment and before the shift starts (only the closest one if several are due), so a missed cron run delays rather than loses a reminder; template placeholders: `{first}`, `{last}`, `{title}`, `{desc}`, `{start}`, `{end}`. The organizer emails (only sent when a volunteer signs up/cancels themselves) can each be switched off: `eventadmin_notify_organizer_assign` / `eventadmin_notify_organizer_unassign` (Settings → Communication → Organizer Notifications, default on, site-wide — per-organizer toggles were deliberately not built, 3.12.0) |
| `admin/dashboard.php` | Admin overview with shift listing (paginated, filtered), manual assignment, CSV export, Chart.js analytics; results cached via transients (5 min) |
| `admin/date-navigator.php` | "Date" control at the start of the overview toolbar (Day/Calendar/Table/Cards tabs): one button that always names what is shown (Upcoming / Past / All dates / a single day) and opens a popover with those ranges plus a month picker (`assets/js/date-navigator.js`) whose days are dotted by staffing (under minimum / open / full, one SQL query in `eventadmin_get_shift_day_stats()`). Up to 7 shift days also get chips; more switch to ◀ day ▶ + "Today". When upcoming shifts span more than 7 days, the Day tab opens on the next shift day; an explicit empty `filter_date` means "All dates". Toolbar order on Overview and Volunteers: Date → Department → Volunteer/Shift → Status, view options right, "Clear filters" below (no active-filter chips — they duplicated the dropdowns). Volunteer and Status (Empty / Full / Understaffed / Heavily understaffed) show on every manager view, Day included; Day's live row patches keep honoring them; page actions sit right-aligned in the heading row (secondary buttons like Departments / Export CSV, then the primary split button, whose menu only holds other ways to create — e.g. "Copy shifts to another day", "Grant volunteer role") |
| `admin/dashboard-tab-calendar.php` | Calendar tab on the Manager page (view slug `calendar`): month/week grid (`cal_mode`, `cal_anchor` query args, kept across tabs) with one WP_Query for exactly the visible days — no list query or pagination. Chips are `.eventadmin-view-shift-details` triggers (shared shift modal); day numbers link to the Day tab. Default tab when upcoming shifts span more than `EVENTADMIN_CALENDAR_DEFAULT_DAYS` (14) days. Multi-day shifts appear on every day they occupy (`eventadmin_shift_overlap_meta_query()` / `eventadmin_shift_occupied_days()` in `dashboard-data.php`; an end at exactly midnight doesn't occupy the next day); "+N more" expands inline. Each day has a "+" (`.eventadmin-new-shift-on-date`, `data-date`) that opens "Add shift" on that date; "+ Add shift" defaults to today / first shift day of the visible month (`eventadmin_calendar_default_new_shift_date()`), never just the anchor (the 1st after ◀/▶). Saving reloads the page (inline `eventadminOnShiftSaved`) — `admin-charts.js` only registers its in-place patch callbacks when `EVENTADMIN_SHIFT_EDIT.day_view` is set, otherwise it would override the reload (bug fixed in 3.11.0) |
| `admin/settings.php` | Settings page with three tabs (General, Display, Communication); each tab uses its own WP settings group (`eventadmin_plugin_settings_general/display/communication`) to prevent cross-tab data loss on save |
| `admin/shift-metaboxes.php` | Custom metaboxes on shift edit screen (start/end datetime, max volunteers) |
| `admin/quick-edit.php` | Inline quick-edit for shifts in post list |
| `admin/import.php` | Demo data import and bulk delete tools |
| `diagnostics.php` | Privacy-safe diagnostics for "Create new volunteer" (3.14.0): `eventadmin_create_volunteer_handler()` wraps the request, records stage/status/code/user_id/reference per request in the non-autoloaded option `eventadmin_creation_diagnostics` (max 100, 30 days; shutdown hook marks interrupted/fatal requests) and answers via `eventadmin_creation_respond()`. The modal shows copyable "Technical details" (HTTP status, stage, code, reference — never form values, response text or third-party error messages); admins see the log under Tools → EventAdmin Diagnostics (`add_management_page()`, `manage_options`; deliberately not in the Shifts menu, per David). Only whitelisted error codes are shareable |
| `admin/deactivation-feedback.php` | Optional survey when clicking "Deactivate" on the Plugins screen (3.14.0): native `<dialog>` with reasons, detail field, free text and a "David may contact me" box (email field only then). Never blocks deactivation (Skip, 4 s timeout, bulk deactivation untouched). Only "Send & deactivate" sends one plain-text `wp_mail()` to `EVENTADMIN_FEEDBACK_EMAIL` (dave@sidefyn.ch): reason, text, plugin version, site language; website + email only with consent. Markup on `admin_footer` (not `admin_footer-plugins.php`, which runs after the footer scripts). Filter `eventadmin_deactivation_feedback_enabled`. The update notice's "Tell us how you use EventAdmin" is a `mailto:` to the same address (`eventadmin_tell_us_mailto()`) |
| `rest-api.php` | WP REST API (`/wp-json/eventadmin/v1/`) for shifts and dashboard data — for MCP/external integrations |
| `abilities.php` | WordPress Abilities API (WP 6.9+, 3.13.0): the eight REST operations as abilities `eventadmin/list-shifts`, `get-shift`, `create-shift`, `get-dashboard`, `list-departments`, `notify-shift-volunteers`, `get-settings`, `get-documentation` (category `eventadmin`). Thin wrappers that call the `eventadmin_rest_*()` callbacks with a `WP_REST_Request`, so behaviour never drifts; same `eventadmin_enable_rest_api` switch and permission callbacks. Only uses arguments available since 6.9 (`permission_callback`, not 7.2's `required_capabilities`, which older versions reject); meta `show_in_rest`/`public`/`mcp.public` true. An input schema without required fields needs `'default' => []`, or a call with no input fails validation |

### Business Rules (enforced in `helpers.php`)
1. User must be logged in to sign up
2. Shift must not be full (`assigned_user_*` count < `max_volunteers`)
3. Per-period limits: year / month / week / day (configurable, 0 = unlimited)
4. Optional overlap prevention (if enabled, no two shifts can overlap in time)
5. Cancellation deadline: `eventadmin_unassign_limit_hours` hours before shift start
6. Optional "Shifts per department" (`eventadmin_restrict_shifts_to_departments`, off by default): volunteers only see and can sign up for shifts in their `eventadmin_shift_access_department` departments (plus sub-departments) — see `eventadmin_volunteer_can_see_shift()`. Never restricts shift managers, volunteers with no access departments, or shifts without a department; enforced server-side in the assign AJAX handler too. Existing sign-ups always stay under "My shifts". The profile's "Departments I want updates about" list likewise only offers those departments (`eventadmin_profile_department_offered()`, also enforced on save; links to departments not offered are preserved)

### User Roles
- `eventadmin_volunteer` – custom role; read-only WP access, admin bar hidden
- `eventadmin_shift_manager` – custom role; `eventadmin_manage_shifts` + `eventadmin_manage_volunteers` + `eventadmin_manage_departments` (shift CRUD, Volunteers screen, departments) — no Import or Settings access
- `eventadmin_volunteer_manager` – custom role; `eventadmin_manage_volunteers` only (Volunteers screen, Send Announcement) — no shift CRUD, no Import or Settings access
- `administrator` – full plugin access; also explicitly granted both custom capabilities above (WordPress does not auto-grant new capabilities to Administrator)

`eventadmin_shift` uses its own capability type (`capability_type => 'eventadmin_shift'`, `map_meta_cap => true`) rather than the default `post` one, so shift permissions are independent of blog-post editing rights. `eventadmin_shift_category` likewise declares its own `capabilities` (`eventadmin_manage_departments` for manage/edit/delete terms, `eventadmin_manage_shifts` for assigning them) instead of falling back to the generic `manage_categories`/`edit_terms`/etc., which are shared with the site's own blog post categories. Both custom roles and their capabilities are registered/synced in `eventadmin_register_management_roles()` in `includes/helpers.php`.

The Settings → General "hide All Shifts/Add Shift/Departments menu" options (`admin/dashboard-menu.php`) hide those items with CSS rather than removing them from `$submenu`. Removing an item from `$submenu` — whether via `array_filter()` or WordPress's own `remove_submenu_page()`, which does the same `unset()` — breaks `get_admin_page_parent()`'s only way of resolving `post-new.php?post_type=eventadmin_shift` back to its parent menu, which for a role without the generic `edit_posts` capability (e.g. `eventadmin_shift_manager`) falls through to an unscoped WordPress core nopriv check keyed on the bare `post-new.php` pagenow and incorrectly denies access. Keep hiding these CSS-only.

### Manager & volunteer UX decisions (3.10.0 — don't reintroduce rejected designs)
- **Table view** keeps one row per volunteer assignment plus one per open slot. A grouped roster was tried and rejected (looked too much like Cards).
- **Mobile Day view** keeps the editable timeline. A separate mobile agenda/list was tried and rejected.
- **Date/time formats**: always use `eventadmin_get_formatted_zeitraum()` and the configured `eventadmin_shift_date_format` / `eventadmin_shift_time_format`. No abbreviated or hard-coded formats.
- **Release notice** (`eventadmin_update_notice()`) keeps its current size and prominent rating button; a smaller, collapsed version was rejected.
- **No active-filter chips** — the dropdowns already show the selection; keep the mobile filter count and "Clear filters". (Date-navigator chips and calendar shift chips are something else and stay.)
- **Filters on every Manager tab**: Volunteer and Status (Empty / Full / Understaffed / Heavily understaffed; Full = assigned ≥ max) show on Day, Calendar, Table and Cards. Switching tabs keeps the volunteer; "Anyone" clears it. Day's live row patches (`replaceShiftRows()` in admin-charts.js, rows carry `staffing`, config `EVENTADMIN_SHIFT_EDIT.filters`) honor them; a just-created shift stays visible. Shift IDs passed to timeline callbacks must be numbers (strict `===`).
- **"Open slots"** is a Day-only view option (empty timeline rows). The Calendar has one chip per shift, capacity counts and a daily summary instead.
- **Shift window roster** (`includes/admin/shift-details-modal.php`, AJAX `eventadmin_change_shift_roster`): "Add volunteer" is progressive disclosure (searchable picker → "Send confirmation email" checkbox above "Add to shift" → Cancel resets); hidden when full. Removing always asks for confirmation in a native `<dialog>` naming volunteer and shift, with its own unchecked "Notify volunteer" (hidden for volunteers who can't receive email); Cancel/Escape removes nobody. No "Open full editor" link. The roster section is hidden while creating or duplicating a shift. "Delete shift" (3.11.1) sits next to Save for an existing shift the viewer may `delete_post` (`can_delete`/`assigned_count`/`notifiable_count` from `eventadmin_get_shift_details`): native `<dialog>` with the Day popover's wording and "Notify affected volunteers", same `eventadmin_delete_shift` AJAX; the Day tab patches rows via `eventadminOnShiftDeleted`, other pages reload.
- **Shift window "Repeat"** (3.11.0): only while creating or duplicating; same options/limits as "Copy shifts" (`eventadmin_repeat_dates()`, `EVENTADMIN_MAX_REPEAT_WEEKS`), handled in `eventadmin_ajax_create_shift()`; the series reloads the page with the `shifts_copied`/`copy_days`/`copy_skipped` notice. Both use `eventadmin_copy_shift_to_date()`. Changing the start moves the end by the same duration. New shifts pre-select the filtered department (`default_category`).
- **"Copy shifts" + Repeat + volunteers** (3.12.0): "Also copy the volunteers currently signed up" stays visible with Repeat and copies them into every date of the series (regulars), without emails — like a single copy.
- **"Copy shifts" by department** (3.11.0): optional department (incl. sub-departments, pre-selected from the filter; shifts without a department only with "All departments"); the "from" list only shows that department's days; redirects back to the referring tab/filters.
- **Multi-day shifts** show on every day they occupy (an end at exactly midnight doesn't occupy the next day); "Copy shifts" still copies only shifts that *start* on the source day.
- **Modal focus trap** (`assets/js/modal-accessibility.js`) must leave TinyMCE's link toolbar / WordPress link dialog alone — they render outside the overlay.

### Frontend Shortcodes
- `[eventadmin_cockpit]` – main volunteer-facing page
- `[eventadmin_shiftselector]` – shift sign-up UI (also usable standalone)
- `[eventadmin_profile]` – profile editor
- `[eventadmin]` – alias
- `department="slug,slug"` on `[eventadmin]`, `[eventadmin_cockpit]` and `[eventadmin_shiftselector]` limits the offered shifts (and the department dropdown) to those departments and their sub-departments — one page per department. "My shifts" always lists all of the volunteer's shifts; an unknown slug shows no open shifts

### AJAX Handlers
All AJAX actions use WP nonce verification and are registered in `shiftselector.php`:
- `wp_ajax_eventadmin_assign` / `wp_ajax_nopriv_eventadmin_assign`
- `wp_ajax_eventadmin_unassign` / `wp_ajax_nopriv_eventadmin_unassign`

### REST API
`includes/rest-api.php` registers `/wp-json/eventadmin/v1/` (`GET /shifts`, `GET /shifts/{id}`, `POST /shifts`, `GET /dashboard`, `POST /shifts/{id}/notify`, `GET /departments`, `GET /settings`, `GET /documentation`), off by default — enabled via Settings → General → "API access" → "Allow API access" (`eventadmin_enable_rest_api` option). Authenticated with a standard WordPress Application Password — no separate API-key system. Three capability gates, each mirroring its wp-admin equivalent exactly (never exposing more via the API than that role already sees in wp-admin): `eventadmin_manage_shifts` for shifts/dashboard/departments (same as the Manager/Overview screens), `eventadmin_manage_volunteers` for `/notify` (emailing a shift's assigned volunteers — same gate as "Send Announcement", so a Volunteer Manager account can use it despite having no shift access), and `manage_options` for `/settings` (same as the Settings page itself — a Shift Manager can't see it there either). Shift responses include an `assigned_volunteers` array (id + name); `/notify` reuses `eventadmin_send_HTML_e_mail()` and the same `{first_name}`/`{last_name}`/`{shifts}` placeholder handling as bulk-email.php, and skips volunteers who can't receive email (`eventadmin_user_can_receive_email()`). `/documentation` renders the real Documentation admin page to plain text (single source of truth, never a second copy to keep in sync) so an MCP client can ground "how does X work" answers in it instead of guessing. The same operations are also registered as WordPress abilities (`includes/abilities.php`), listed at `/wp-json/wp-abilities/v1/abilities`. Built so an MCP server (or any other external client) can manage shifts, read dashboard KPIs and settings, resolve department IDs, message a shift's roster, and answer how-it-works questions — without going through wp-admin.

### Assets
- `assets/js/cockpit.js` – tab switching and AJAX calls for the cockpit
- `assets/js/admin-charts.js` – Chart.js dashboard analytics (uses bundled `chart.umd.min.js`)
- `assets/js/quick-edit.js` – quick-edit row population
- CSS files in `assets/css/` correspond 1:1 to their PHP counterparts

### Internationalization
Regional locales without their own bundled file (fr_CH, fr_CA, nl_BE, de_LU, …) fall back to the bundled main file of their language (`load_textdomain_mofile` filter in the main plugin file) instead of a possibly incomplete wordpress.org language pack.
All strings use `__()` / `esc_html__()` with the text domain. The `.pot` template is at `languages/eventadmin-volunteer-management.pot`.
