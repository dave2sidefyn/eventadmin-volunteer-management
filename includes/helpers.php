<?php
/**
 * EventAdmin Volunteer Management - Helper functions
 * Enqueue styles, user-shift management, custom role and login check
 *
 * @package EventAdminVolunteerManagement
 * @namespace EventAdmin\VolunteerManagement
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Prevent direct access
}

/**
 * Enqueue styles for forms
 * Loads the CSS file for forms in the frontend
 */
function eventadmin_form_styles(): void
{
    $css_path = plugin_dir_path(__FILE__) . '../assets/css/forms.css';

    wp_enqueue_style(
        'eventadmin-form-css',
        plugin_dir_url(__FILE__) . '../assets/css/forms.css',
        [],
        file_exists($css_path) ? filemtime($css_path) : null
    );
}

add_action('wp_enqueue_scripts', 'eventadmin_form_styles');

/**
 * Returns the names of assigned users for a shift
 * @param int $shift_id The ID of the shift
 * @return array Array with user names
 */
function eventadmin_get_user_display_names(int $shift_id): array
{
    $meta = get_post_meta($shift_id);
    $names = [];

    foreach ($meta as $key => $val) {
        if (str_starts_with($key, 'assigned_user_')) {
            $user_id = (int)$val[0];
            if (!get_userdata($user_id)) {
                continue;
            }
            $first = get_user_meta($user_id, 'first_name', true);
            $last = get_user_meta($user_id, 'last_name', true);
            $names[] = esc_html($first . ' ' . strtoupper(mb_substr($last, 0, 1)) . '.');
        }
    }

    return $names;
}

/**
 * Counts the number of assigned users for a shift
 * @param int $shift_id The ID of the shift
 * @return int Number of assigned users
 */
function eventadmin_count_assignments(int $shift_id): int
{
    $meta = get_post_meta($shift_id);
    $count = 0;

    foreach ($meta as $key => $values) {
        if (str_starts_with($key, 'assigned_user_')) {
            if (get_userdata((int)$values[0])) {
                $count++;
            }
        }
    }

    return $count;
}

/**
 * Returns the user IDs currently assigned to a shift.
 * @param int $shift_id The ID of the shift
 * @return int[] Assigned user IDs
 */
function eventadmin_get_shift_assigned_user_ids(int $shift_id): array
{
    $meta = get_post_meta($shift_id);
    $ids  = [];

    foreach ($meta as $key => $val) {
        if (str_starts_with($key, 'assigned_user_')) {
            $ids[] = (int) $val[0];
        }
    }

    return $ids;
}

/**
 * Appends one entry to the site-wide shift-activity log (assign/unassign/move) — shown as
 * the "Recent activity" panel on the Overview dashboard (see
 * includes/admin/dashboard-tab-dashboard.php). Capped at the 200 most recent, newest first.
 *
 * Deliberately separate from eventadmin_log_volunteer_notification() (includes/
 * notifications.php), which only writes an entry when an email actually sends and therefore
 * misses offline volunteers and any assignment made with "notify volunteer" unchecked. This
 * fires at the actual point an assignment is created or removed, regardless of whether any
 * email goes out, so every volunteer type and every admin action is captured.
 *
 * @param string $type One of 'assign', 'unassign', 'move'.
 * @param int $user_id Volunteer affected.
 * @param int $shift_id Shift assigned to / removed from (for 'move', the origin shift).
 * @param string $actor 'self' (the volunteer did it themselves) or 'admin'.
 * @param int $to_shift_id For 'move' only: the destination shift.
 */
function eventadmin_log_shift_activity(string $type, int $user_id, int $shift_id, string $actor, int $to_shift_id = 0): void
{
    $log = get_option('eventadmin_activity_log', []);
    if (!is_array($log)) {
        $log = [];
    }

    array_unshift($log, [
        'date'        => current_time('mysql'),
        'type'        => $type,
        'user_id'     => $user_id,
        'shift_id'    => $shift_id,
        'to_shift_id' => $to_shift_id,
        'actor'       => $actor,
        'actor_id'    => $actor === 'admin' ? get_current_user_id() : 0,
    ]);

    update_option('eventadmin_activity_log', array_slice($log, 0, 200));
}

/**
 * Removes all shift assignments for a deleted user.
 * Prevents orphaned assigned_user_* meta from inflating shift counts.
 * @param int $user_id The ID of the deleted user
 */
function eventadmin_cleanup_user_assignments(int $user_id): void
{
    $shifts = get_posts([
        'post_type'   => 'eventadmin_shift',
        'numberposts' => -1,
        'fields'      => 'ids',
        'meta_query'  => [['key' => 'assigned_user_' . $user_id, 'compare' => 'EXISTS']],
    ]);

    foreach ($shifts as $shift_id) {
        delete_post_meta($shift_id, 'assigned_user_' . $user_id);
    }
}

add_action('deleted_user', 'eventadmin_cleanup_user_assignments');

/**
 * Returns the IDs of all shifts a user has taken in a given year
 * @param int $user_id The user ID
 * @param int $year The year for which the shifts should be queried
 * @return array Array with the IDs of the shifts
 */
function eventadmin_get_user_shifts(int $user_id, int $year): array
{
    $all_shifts = get_posts(['post_type' => 'eventadmin_shift', 'numberposts' => -1]);
    $user_shifts = [];
    foreach ($all_shifts as $shift) {
        $meta_key = 'assigned_user_' . $user_id;
        if (get_post_meta($shift->ID, $meta_key, true)) {
            $start = strtotime(get_post_meta($shift->ID, 'shift_start', true));
            if (gmdate('Y', $start) == $year) {
                $user_shifts[] = $shift->ID;
            }
        }
    }
    return $user_shifts;
}

/**
 * Registers a custom role "Volunteer"
 * @return void
 */
function eventadmin_register_custom_role(): void
{
    $display_name = esc_html__('Volunteer', 'eventadmin-volunteer-management');
    $role = add_role(
        'eventadmin_volunteer',
        $display_name,
        [
            'read' => true,
        ]
    );

    // If the role already exists, ensure display name and capabilities stay in sync.
    if (null === $role) {
        $existing = wp_roles()->get_role('eventadmin_volunteer');
        if ($existing) {
            if ($existing->name !== $display_name) {
                $existing->name                                   = $display_name;
                wp_roles()->roles['eventadmin_volunteer']['name'] = $display_name;
                wp_roles()->role_names['eventadmin_volunteer']    = $display_name;
                update_option(wp_roles()->role_key, wp_roles()->roles);
            }
            // Remove any explicit false caps (left over from older plugin versions) that would
            // silently override capabilities granted by a user's other roles, e.g. an
            // Administrator who is also a Volunteer losing access to wp-admin menus.
            // WP_Role::remove_cap() updates both the live role object (so it takes effect
            // immediately) and the persisted option, using the site's actual role option key
            // instead of a hardcoded name — required for custom table prefixes and multisite.
            foreach (['edit_posts', 'delete_posts'] as $cap) {
                if (isset($existing->capabilities[$cap])) {
                    $existing->remove_cap($cap);
                }
            }
        }
    }
}

add_action('init', 'eventadmin_register_custom_role');

/**
 * Registers the "Shift Manager" and "Volunteer Manager" roles, and grants their custom
 * capabilities to Administrator too — WordPress does not automatically add a newly
 * registered capability to Administrator, it has to be granted explicitly like any
 * other role. Follows the same self-healing pattern as eventadmin_register_custom_role()
 * above (add_role(), then sync name/capabilities on every load if it already exists)
 * rather than a one-off activation hook, so an update that adds a capability reaches
 * sites that installed an earlier version without requiring reactivation.
 *
 * @return void
 */
function eventadmin_register_management_roles(): void
{
    // Primitive capabilities WordPress derives for the eventadmin_shift post type now that
    // it has its own capability_type (see eventadmin_register_post_types() in
    // post-types.php) — map_meta_cap resolves checks like current_user_can('edit_post', $id)
    // against these, but a role still needs each primitive granted directly.
    $shift_caps = [
        'edit_eventadmin_shifts'             => true,
        'edit_others_eventadmin_shifts'      => true,
        'edit_private_eventadmin_shifts'     => true,
        'edit_published_eventadmin_shifts'   => true,
        'publish_eventadmin_shifts'          => true,
        'read_private_eventadmin_shifts'     => true,
        'delete_eventadmin_shifts'           => true,
        'delete_others_eventadmin_shifts'    => true,
        'delete_private_eventadmin_shifts'   => true,
        'delete_published_eventadmin_shifts' => true,
    ];

    $management_caps = array_merge($shift_caps, [
        'eventadmin_manage_shifts'      => true,
        'eventadmin_manage_volunteers'  => true,
        'eventadmin_manage_departments' => true,
    ]);

    $roles = [
        'eventadmin_shift_manager' => [
            'display_name' => esc_html__('Shift Manager', 'eventadmin-volunteer-management'),
            'caps' => array_merge($management_caps, ['read' => true]),
        ],
        'eventadmin_volunteer_manager' => [
            'display_name' => esc_html__('Volunteer Manager', 'eventadmin-volunteer-management'),
            'caps' => [
                'read'                         => true,
                'eventadmin_manage_volunteers' => true,
            ],
        ],
        'administrator' => [
            'display_name' => null, // Never renamed.
            'caps'         => $management_caps,
        ],
    ];

    // Reads and writes the raw wp_user_roles option directly, once, rather than going
    // through add_role()/WP_Role::add_cap()/remove_cap() for the "role already exists,
    // keep it in sync" path — those were observed, in testing, to sometimes update the
    // live WP_Roles/WP_Role object cache (so current_user_can() looks right for the rest
    // of that request) without the underlying update_option() call actually landing,
    // leaving the persisted option stale. A single direct read-modify-write avoids
    // relying on that object-caching layer for correctness. add_role() is still used
    // below for a genuinely new role, since that also needs to populate the in-memory
    // WP_Roles::$role_objects/$role_names caches other code reads this same request.
    $stored  = get_option(wp_roles()->role_key, []);
    $changed = false;

    foreach ($roles as $slug => $role_def) {
        if (!isset($stored[$slug])) {
            if ($slug === 'administrator') {
                continue; // Never happens, but nothing to "create" for a core role.
            }
            add_role($slug, $role_def['display_name'], $role_def['caps']);
            $stored  = get_option(wp_roles()->role_key, []);
            $changed = true;
            continue;
        }

        if ($role_def['display_name'] !== null && $stored[$slug]['name'] !== $role_def['display_name']) {
            $stored[$slug]['name'] = $role_def['display_name'];
            $changed                = true;
        }

        foreach (array_keys($role_def['caps']) as $cap) {
            if (empty($stored[$slug]['capabilities'][$cap])) {
                $stored[$slug]['capabilities'][$cap] = true;
                $changed                              = true;
            }
        }

        // Cleans up manage_categories, granted to eventadmin_shift_manager by an earlier
        // version of this function before eventadmin_shift_category got its own
        // capabilities — that generic capability is shared with the site's own blog post
        // categories, so leaving it granted would be scope creep.
        if ($slug === 'eventadmin_shift_manager' && isset($stored[$slug]['capabilities']['manage_categories'])) {
            unset($stored[$slug]['capabilities']['manage_categories']);
            $changed = true;
        }
    }

    if ($changed) {
        update_option(wp_roles()->role_key, $stored);
        // Rebuild the live WP_Roles cache from what was just persisted, so
        // current_user_can() reflects the change for the rest of this request too,
        // instead of only from the next request onward.
        wp_roles()->roles = $stored;
        wp_roles()->init_roles();
    }
}

add_action('init', 'eventadmin_register_management_roles');

/**
 * Checks if a user can take a shift
 * @param int $user_id The user ID
 * @param int $shift_id The shift ID
 * @return string|null Error message or 'ok' if all is fine
 */
function eventadmin_check_match_schicht_user(int $user_id, int $shift_id): ?string
{
    // Check if user is already assigned to this shift
    if (get_post_meta($shift_id, 'assigned_user_' . $user_id, true)) {
        return esc_html__('This volunteer is already assigned to this shift.', 'eventadmin-volunteer-management');
    }

    $start = strtotime(get_post_meta($shift_id, 'shift_start', true));
    $end = strtotime(get_post_meta($shift_id, 'shift_end', true));
    $year = gmdate('Y', $start);

    $user_shifts = eventadmin_get_user_shifts($user_id, $year);

    // Load limits from options
    $limits = [
        'year' => (int)get_option('eventadmin_limit_per_year'),
        'month' => (int)get_option('eventadmin_limit_per_month'),
        'week' => (int)get_option('eventadmin_limit_per_week'),
        'day' => (int)get_option('eventadmin_limit_per_day'),
    ];

    $counts = [
        'year' => 0,
        'month' => 0,
        'week' => 0,
        'day' => 0,
    ];

    foreach ($user_shifts as $sid) {
        $s_start = strtotime(get_post_meta($sid, 'shift_start', true));
        if (!$s_start) continue;

        if (gmdate('Y', $s_start) === gmdate('Y', $start)) $counts['year']++;
        if (gmdate('Ym', $s_start) === gmdate('Ym', $start)) $counts['month']++;
        if (gmdate('W', $s_start) === gmdate('W', $start)) $counts['week']++;
        if (gmdate('Ymd', $s_start) === gmdate('Ymd', $start)) $counts['day']++;
    }

    $period_names = [
        'year' => esc_html__('year', 'eventadmin-volunteer-management'),
        'month' => esc_html__('month', 'eventadmin-volunteer-management'),
        'week' => esc_html__('week', 'eventadmin-volunteer-management'),
        'day' => esc_html__('day', 'eventadmin-volunteer-management'),
    ];

    foreach ($limits as $period => $max) {
        if ($max > 0 && $counts[$period] >= $max) {
            $period_en = $period_names[$period] ?? $period; // fallback to English if not defined
            return sprintf(
            /* translators: %1$d = max number, %2$s = period (year/month/week/day) */
                esc_html__('You may only take %1$d shifts per %2$s.', 'eventadmin-volunteer-management'),
                $max,
                $period_en
            );
        }
    }

    // Check for overlaps if not allowed
    if (!get_option('eventadmin_allow_overlap')) {
        foreach ($user_shifts as $sid) {
            $s_start = strtotime(get_post_meta($sid, 'shift_start', true));
            $s_end = strtotime(get_post_meta($sid, 'shift_end', true));
            if (!($end <= $s_start || $start >= $s_end)) {
                return esc_html__('This shift overlaps with one you have already taken.', 'eventadmin-volunteer-management');
            }
        }
    }

    return 'ok';
}

/**
 * Records that a user has proven they can use their account (clicked a login link or
 * logged in some other way). Permanent: unlike the login token, it is never removed, so
 * requesting a new link later does not turn a verified volunteer back into "unverified".
 */
function eventadmin_mark_user_verified(int $user_id): void
{
    if ($user_id && !get_user_meta($user_id, 'eventadmin_verified', true)) {
        update_user_meta($user_id, 'eventadmin_verified', time());
        // A volunteer waiting for approval has now confirmed their email address: only now
        // ask the organizers to review them (unconfirmed accounts are cleaned up anyway).
        if (function_exists('eventadmin_send_approval_request')) {
            eventadmin_send_approval_request($user_id);
        }
    }
}

/**
 * Whether a user registered via the public form but has never used a login link.
 * A pending token alone is not enough: every "resend my login link" creates a new
 * token, including for volunteers who verified long ago.
 */
function eventadmin_user_is_unverified(int $user_id): bool
{
    return (bool) get_user_meta($user_id, 'magic_login_token', true)
        && !get_user_meta($user_id, 'eventadmin_verified', true);
}

/**
 * Volunteers who have been sent a login link but never used it (the "Unverified" badge) and
 * who can receive email — the recipients of "Resend login links" on the Volunteers page.
 * Offline volunteers and accounts without a usable address are left out.
 *
 * @return WP_User[] Sorted by display name.
 */
function eventadmin_get_unverified_volunteers(): array
{
    $users = get_users([
        'role'       => 'eventadmin_volunteer',
        'orderby'    => 'display_name',
        'meta_query' => [
            'relation' => 'AND',
            ['key' => 'magic_login_token', 'compare' => 'EXISTS'],
            ['key' => 'eventadmin_verified', 'compare' => 'NOT EXISTS'],
            ['key' => 'eventadmin_offline_volunteer', 'compare' => 'NOT EXISTS'],
        ],
    ]);

    return array_values(array_filter(
        $users,
        static fn(WP_User $user) => eventadmin_user_is_unverified($user->ID) && eventadmin_user_can_receive_email($user->ID)
    ));
}

/**
 * Tooltip for the "Unverified" badge. Accounts an organizer added are never auto-deleted,
 * so they get a text without the auto-delete warning.
 *
 * @param bool $is_manual Whether the volunteer was added by an organizer.
 * @return string Escaped for an HTML attribute.
 */
function eventadmin_unverified_badge_tip(bool $is_manual): string
{
    return $is_manual
        ? esc_attr__('Has not used their login link yet. Added by an organizer, so the account is never auto-deleted. The badge disappears as soon as the link is clicked. You can send a new link from the Volunteers page.', 'eventadmin-volunteer-management')
        : esc_attr__('Registered via the public form but has not yet clicked the magic login link. The account is auto-deleted once the link expires (~24 h). The badge disappears as soon as the link is clicked.', 'eventadmin-volunteer-management');
}

// Any successful login (password, social login, ...) also counts as verified.
add_action('wp_login', static function (string $user_login, WP_User $user): void {
    eventadmin_mark_user_verified($user->ID);
}, 10, 2);

/**
 * One-time migration for 3.7.3: before that, "unverified" simply meant "has a pending
 * login token", so verified volunteers who had requested a new link were treated as
 * unverified and could be auto-deleted. Marks everyone as verified except accounts that
 * registered recently and have never used their link — a genuinely unverified account
 * older than that would already have been removed by the daily cleanup.
 */
function eventadmin_migrate_verified_flag(): void
{
    if (get_option('eventadmin_verified_flag_migrated')) {
        return;
    }

    $cutoff = time() - 2 * DAY_IN_SECONDS;
    $users  = get_users([
        'role'   => 'eventadmin_volunteer',
        'fields' => ['ID', 'user_registered'],
    ]);

    foreach ($users as $user) {
        $has_pending_token = (bool) get_user_meta((int) $user->ID, 'magic_login_token', true);
        $registered_recently = strtotime($user->user_registered . ' UTC') > $cutoff;
        if ($has_pending_token && $registered_recently) {
            continue;
        }
        eventadmin_mark_user_verified((int) $user->ID);
    }

    update_option('eventadmin_verified_flag_migrated', 1, false);
}

/**
 * Checks the magic-link and logs the user in. The token is then deleted.
 * @return void
 */
function eventadmin_magic_login_check(): void
{
    // The _wpnonce parameter of links sent before 3.7.2 is ignored on purpose (see
    // eventadmin_create_login_url()): the single-use token is what authenticates.
    if (!isset($_GET['magic_login'], $_GET['uid'])) {
        return;
    }

    $token = sanitize_text_field(wp_unslash($_GET['magic_login']));
    $user_id = absint($_GET['uid']);

    $redirect_to = isset($_GET['redirect_to']) ? esc_url_raw(wp_unslash($_GET['redirect_to'])) : home_url('/');
    if (!str_starts_with($redirect_to, home_url())) {
        $redirect_to = home_url('/');
    }

    $saved_token = get_user_meta($user_id, 'magic_login_token', true);
    $expires = (int) get_user_meta($user_id, 'magic_login_expire', true);

    if ($user_id && $saved_token !== '' && hash_equals((string) $saved_token, $token) && time() < $expires) {
        wp_set_current_user($user_id);
        wp_set_auth_cookie($user_id, true);
        delete_user_meta($user_id, 'magic_login_token');
        delete_user_meta($user_id, 'magic_login_expire');
        eventadmin_mark_user_verified($user_id);
        // One question at a time: whoever forgot their password is asked about that first.
        if (!eventadmin_offer_new_password_after_login($user_id)) {
            eventadmin_offer_passkey_after_login($user_id);
        }

        // Login links are only sent from the volunteer registration form (or by a manager
        // to a volunteer, via "Send login link"), so whoever uses one has asked to volunteer. An existing account without the volunteer role
        // (e.g. the site admin testing with their own address) would otherwise land on
        // the registration form again instead of the shifts. add_role() keeps all
        // existing roles.
        // Follows the registration mode: not while registration is closed (then only a
        // manager makes someone a volunteer), "awaiting approval" while approval is required.
        $user = get_userdata($user_id);
        if ($user) {
            eventadmin_grant_self_service_volunteer_role($user);
        }

        // For the Getting Started checklist (includes/admin/getting-started-checklist.php)
        // — confirms the magic-login flow actually works end to end, whoever used it.
        if (!get_option('eventadmin_magic_login_used')) {
            update_option('eventadmin_magic_login_used', 1);
        }
        wp_safe_redirect($redirect_to);
        exit;
    }

    // Link already used (e.g. clicked twice, or opened by a mail scanner first) by the
    // person who is now logged in: just take them where the link points.
    if ($user_id && get_current_user_id() === $user_id) {
        wp_safe_redirect($redirect_to);
        exit;
    }

    // Anyone else (expired link, or the link's single use was already taken — typically by a
    // mail scanner that opened it before the volunteer did) lands back on the volunteer page,
    // which then offers to email a new link instead of showing a dead-end error page.
    wp_safe_redirect(add_query_arg('eventadmin_login', 'expired', $redirect_to));
    exit;
}

add_action('init', 'eventadmin_magic_login_check');

const EVENTADMIN_DEFAULT_LOGIN_DAYS = 14; // What WordPress uses for "Remember me".
const EVENTADMIN_LOGIN_DAYS_CHOICES = [14, 30, 90, 180, 365];

/**
 * @param mixed $value
 * @return int One of EVENTADMIN_LOGIN_DAYS_CHOICES.
 */
function eventadmin_sanitize_login_duration($value): int
{
    $days = absint($value);

    return in_array($days, EVENTADMIN_LOGIN_DAYS_CHOICES, true) ? $days : EVENTADMIN_DEFAULT_LOGIN_DAYS;
}

/**
 * Whether the account is nothing but a volunteer. Conveniences that loosen the login (longer
 * sessions, passkeys) are limited to these: anyone with more rights keeps WordPress's defaults.
 *
 * @param WP_User $user
 * @return bool
 */
function eventadmin_user_is_only_volunteer(WP_User $user): bool
{
    if (!in_array('eventadmin_volunteer', (array) $user->roles, true)) {
        return false;
    }
    foreach (['edit_posts', 'manage_options', 'eventadmin_manage_shifts', 'eventadmin_manage_volunteers', 'eventadmin_manage_departments'] as $capability) {
        if (user_can($user, $capability)) {
            return false;
        }
    }

    return true;
}

/**
 * Keeps volunteers logged in for the time set under Settings → General → Registration, so
 * regulars don't need a login link every two weeks. Only accounts that are nothing but
 * volunteers: anyone with more rights keeps the normal, shorter session. Only ever extends,
 * and only logins that are remembered (all of the plugin's own logins are).
 *
 * @param int  $length   Seconds.
 * @param int  $user_id
 * @param bool $remember
 * @return int
 */
function eventadmin_volunteer_login_duration($length, $user_id, $remember): int
{
    $length = (int) $length;
    $days   = eventadmin_sanitize_login_duration(get_option('eventadmin_login_duration_days', EVENTADMIN_DEFAULT_LOGIN_DAYS));
    if (!$remember || $days === EVENTADMIN_DEFAULT_LOGIN_DAYS) {
        return $length;
    }

    $user = get_userdata((int) $user_id);

    return $user && eventadmin_user_is_only_volunteer($user) ? max($length, $days * DAY_IN_SECONDS) : $length;
}

add_filter('auth_cookie_expiration', 'eventadmin_volunteer_login_duration', 10, 3);

/**
 * Takes volunteers who log in on the WordPress login page to the volunteer page; WordPress
 * itself would show them their WordPress profile. Only accounts that are nothing but
 * volunteers, and only when the login wasn't on its way to a particular page. Changes no roles.
 *
 * @param string           $redirect_to
 * @param string           $requested
 * @param WP_User|WP_Error $user
 * @return string
 */
function eventadmin_volunteer_login_redirect($redirect_to, $requested, $user)
{
    if (!$user instanceof WP_User || !in_array((string) $requested, ['', 'wp-admin/', admin_url()], true) || !eventadmin_user_is_only_volunteer($user)) {
        return $redirect_to;
    }

    // The page they registered on, if it still exists (a site can have one per department).
    $registered_from = (string) get_user_meta($user->ID, 'eventadmin_registered_from', true);
    $page_id         = $registered_from !== '' ? url_to_postid($registered_from) : 0;
    if (!$page_id || get_post_status($page_id) !== 'publish') {
        $page_id = eventadmin_get_getting_started_public_page_id();
    }

    return $page_id ? (string) get_permalink($page_id) : $redirect_to;
}

add_filter('login_redirect', 'eventadmin_volunteer_login_redirect', 10, 3);

/**
 * Schedules the daily cleanup of unverified volunteer accounts.
 */
function eventadmin_schedule_cleanup(): void
{
    if (!wp_next_scheduled('eventadmin_cleanup_unverified')) {
        wp_schedule_event(time(), 'daily', 'eventadmin_cleanup_unverified');
    }
}

add_action('init', 'eventadmin_schedule_cleanup');

/**
 * Schedules hourly reminder processing for upcoming shifts.
 */
function eventadmin_schedule_shift_reminders(): void
{
    if (!wp_next_scheduled('eventadmin_send_shift_reminders')) {
        wp_schedule_event(time(), 'hourly', 'eventadmin_send_shift_reminders');
    }
}

add_action('init', 'eventadmin_schedule_shift_reminders');

/**
 * Deletes volunteer accounts that were registered but never verified via magic link.
 * Only removes users whose token has already expired, who have never verified (see
 * eventadmin_mark_user_verified()), who have no role other than volunteer, and who
 * have no shift assignments.
 */
function eventadmin_cleanup_unverified_volunteers(): void
{
    // Never delete anyone while verified flags may still be missing for existing users.
    eventadmin_migrate_verified_flag();

    $users = get_users([
        'role'       => 'eventadmin_volunteer',
        'meta_query' => [
            'relation' => 'AND',
            ['key' => 'magic_login_token', 'compare' => 'EXISTS'],
            ['key' => 'magic_login_expire', 'value' => time(), 'compare' => '<', 'type' => 'NUMERIC'],
            ['key' => 'eventadmin_manually_added', 'compare' => 'NOT EXISTS'],
            ['key' => 'eventadmin_verified', 'compare' => 'NOT EXISTS'],
        ],
    ]);

    if (empty($users)) {
        return;
    }

    require_once ABSPATH . 'wp-admin/includes/user.php';

    $log = get_option('eventadmin_cleanup_log', []);

    foreach ($users as $user) {
        // An account with any other role (e.g. an admin who registered with their own
        // address) was not created by the registration form — never delete it here.
        if (array_diff((array) $user->roles, ['eventadmin_volunteer'])) {
            continue;
        }

        $assigned = get_posts([
            'post_type'   => 'eventadmin_shift',
            'numberposts' => 1,
            'fields'      => 'ids',
            'meta_query'  => [['key' => 'assigned_user_' . $user->ID, 'compare' => 'EXISTS']],
        ]);

        if (!empty($assigned)) {
            continue;
        }

        $log[] = [
            'time'  => time(),
            'name'  => trim($user->first_name . ' ' . $user->last_name) ?: $user->user_login,
            'email' => $user->user_email,
        ];

        wp_delete_user($user->ID);
    }

    // Keep only the 100 most recent log entries.
    update_option('eventadmin_cleanup_log', array_slice($log, -100), false);
}

add_action('eventadmin_cleanup_unverified', 'eventadmin_cleanup_unverified_volunteers');

/**
 * Formatting of the period for shifts
 * @param string $start Start time of the shift
 * @param string $end End time of the shift
 * @return string Formatted period
 */
function eventadmin_get_formatted_zeitraum(string $start, string $end): string
{
    $defaults     = eventadmin_get_option_defaults();
    $start_format = get_option('eventadmin_shift_date_format', $defaults['eventadmin_shift_date_format']) ?: $defaults['eventadmin_shift_date_format'];
    $end_format   = get_option('eventadmin_shift_time_format', $defaults['eventadmin_shift_time_format']) ?: $defaults['eventadmin_shift_time_format'];

    // date_i18n automatically translates weekday, month, etc. based on WP language
    $start_fmt = date_i18n($start_format, strtotime($start));

    // An empty $end means "start only" — bail out before strtotime('') / date_i18n(false)
    // silently fall back to the current time instead of a real end time.
    if ($end === '') {
        return $start_fmt;
    }

    // From 24 hours on, the end needs its date too: "7 January, 08:00 – 18:00" would hide that
    // the shift ends two days later. Overnight shifts keep the short form.
    if (strtotime($end) - strtotime($start) >= DAY_IN_SECONDS) {
        $end_format = $start_format;
    }
    $end_fmt = date_i18n($end_format, strtotime($end));

    return $start_fmt . ' – ' . $end_fmt;
}

/**
 * Normalizes a shift_start/shift_end datetime value to the canonical 'Y-m-d H:i:s' format.
 *
 * The `<input type="datetime-local">` fields in the shift editor submit
 * 'Y-m-d\TH:i' (no seconds, 'T' separator), while other write paths (e.g. the demo
 * data importer) already use 'Y-m-d H:i:s'. Left un-normalized, this format drift
 * breaks any `orderby => 'meta_value'` sort on shift_start, since it compares the
 * stored strings byte-for-byte rather than as dates.
 *
 * @param string $raw Raw datetime string from the client.
 * @return string Canonical 'Y-m-d H:i:s', or '' if $raw is empty/unparseable.
 */
function eventadmin_normalize_datetime_input(string $raw): string
{
    if ($raw === '') {
        return '';
    }
    $ts = strtotime($raw);
    return $ts ? date('Y-m-d H:i:s', $ts) : '';
}

/**
 * Converts a shift_start/shift_end wall-clock string to a Unix timestamp *without* any
 * timezone shift — i.e. "2026-09-04 17:00:00" always becomes the timestamp for 17:00,
 * regardless of the server's php.ini date.timezone (which, unlike WP's own timezone_string
 * option, plain strtotime()/date() silently fall back to — commonly UTC, while the site
 * itself runs in a different zone). This is what the Timeline chart's JS side needs: it
 * displays and edits these timestamps using the browser's own local time formatting with
 * an explicit UTC timezone, so both ends have to agree on "the number IS the wall clock
 * time" with no shift applied by either side.
 *
 * @param string $raw 'Y-m-d H:i:s' or 'Y-m-d\TH:i'.
 * @return int Unix timestamp, or 0 if unparseable.
 */
function eventadmin_wallclock_to_ts(string $raw): int
{
    if ($raw === '') {
        return 0;
    }
    $dt = DateTime::createFromFormat('Y-m-d H:i:s', $raw, new DateTimeZone('UTC'))
        ?: DateTime::createFromFormat('Y-m-d\TH:i', $raw, new DateTimeZone('UTC'));
    return $dt ? $dt->getTimestamp() : 0;
}

/**
 * Re-orders a flat list of hierarchical terms into parent-then-children order,
 * annotating each term with a `depth` property so callers can indent it for display.
 * Shared by every admin department dropdown/filter so they all show the same
 * parent/child structure instead of a flat, unordered list.
 *
 * @param WP_Term[] $terms  Flat term list (e.g. from get_terms()).
 * @param int       $parent Parent term_id to start from; 0 for top-level terms.
 * @param int       $depth  Current nesting depth (used internally for recursion).
 * @return WP_Term[]
 */
function eventadmin_flatten_term_hierarchy(array $terms, int $parent = 0, int $depth = 0): array
{
    $result = [];
    foreach ($terms as $term) {
        if ((int) $term->parent !== $parent) {
            continue;
        }
        $term->depth = $depth;
        $result[]    = $term;
        $result      = array_merge($result, eventadmin_flatten_term_hierarchy($terms, $term->term_id, $depth + 1));
    }
    return $result;
}

/**
 * Fetches every department term, ordered parent-then-children (see
 * eventadmin_flatten_term_hierarchy()) and ready to render as a dropdown.
 *
 * @return WP_Term[]
 */
function eventadmin_get_hierarchical_shift_categories(): array
{
    $terms = get_terms(['taxonomy' => 'eventadmin_shift_category', 'hide_empty' => false, 'orderby' => 'name']);
    return eventadmin_flatten_term_hierarchy(is_array($terms) ? $terms : []);
}

/**
 * Returns the department term IDs a volunteer is linked to — set either by an admin
 * (includes/admin/user-profile.php) or by the volunteer themselves (includes/profile.php).
 * Used to target department-specific announcements (includes/admin/bulk-email.php)
 * independent of whether the volunteer has ever actually worked a shift there.
 *
 * @param int $user_id
 * @return int[]
 */
function eventadmin_get_volunteer_department_ids(int $user_id): array
{
    return array_values(array_unique(array_map('absint', get_user_meta($user_id, 'eventadmin_department'))));
}

/**
 * Replaces a volunteer's department links with the given, already-unslashed term IDs —
 * validated against the real eventadmin_shift_category list so a stray/removed term ID
 * can't linger in user meta. Shared by the admin save handler (user-profile.php) and the
 * volunteer's own front-end profile form (profile.php).
 *
 * @param int   $user_id
 * @param array $term_ids Raw (but already wp_unslash()ed) values, e.g. from $_POST.
 * @return void
 */
function eventadmin_save_volunteer_department_ids(int $user_id, array $term_ids): void
{
    delete_user_meta($user_id, 'eventadmin_department');

    $valid_terms = wp_list_pluck(eventadmin_get_hierarchical_shift_categories(), 'term_id');
    foreach ($term_ids as $term_id) {
        $term_id = absint($term_id);
        if (in_array($term_id, $valid_terms, true)) {
            add_user_meta($user_id, 'eventadmin_department', $term_id);
        }
    }
}

/**
 * Returns the department term IDs a volunteer may sign up for shifts in — admin-assigned
 * only, via the "Edit departments" modal (includes/admin/volunteer-list.php). Deliberately
 * stored separately from eventadmin_department (the "notify me about" links a volunteer can
 * set themselves), so a volunteer can't widen what they see by ticking a notification box.
 * Only enforced while the "Shifts per department" setting is on, see
 * eventadmin_volunteer_can_see_shift().
 *
 * @param int $user_id
 * @return int[]
 */
function eventadmin_get_volunteer_access_department_ids(int $user_id): array
{
    return array_values(array_unique(array_map('absint', get_user_meta($user_id, 'eventadmin_shift_access_department'))));
}

/**
 * Replaces a volunteer's "may sign up for shifts in" departments — same validation as
 * eventadmin_save_volunteer_department_ids().
 *
 * @param int   $user_id
 * @param array $term_ids Raw (but already wp_unslash()ed) values, e.g. from $_POST.
 * @return void
 */
function eventadmin_save_volunteer_access_department_ids(int $user_id, array $term_ids): void
{
    delete_user_meta($user_id, 'eventadmin_shift_access_department');

    $valid_terms = wp_list_pluck(eventadmin_get_hierarchical_shift_categories(), 'term_id');
    foreach (array_unique(array_map('absint', $term_ids)) as $term_id) {
        if (in_array($term_id, $valid_terms, true)) {
            add_user_meta($user_id, 'eventadmin_shift_access_department', $term_id);
        }
    }
}

/**
 * Whether the "Shifts per department" setting (Settings → General → Rules) is on.
 *
 * @return bool
 */
function eventadmin_shifts_restricted_to_departments(): bool
{
    return (bool) get_option('eventadmin_restrict_shifts_to_departments', 0);
}

/**
 * Expands department term IDs with all of their descendants, so being allowed in (or
 * filtering by) a parent department always covers its sub-departments too.
 *
 * @param int[] $term_ids
 * @return int[]
 */
function eventadmin_expand_department_ids(array $term_ids): array
{
    $expanded = [];
    foreach ($term_ids as $term_id) {
        $term_id    = absint($term_id);
        $expanded[] = $term_id;
        $children   = get_term_children($term_id, 'eventadmin_shift_category');
        if (is_array($children)) {
            $expanded = array_merge($expanded, array_map('absint', $children));
        }
    }
    return array_values(array_unique($expanded));
}

/**
 * The departments (with all their sub-departments) a volunteer is limited to under the
 * "Shifts per department" setting, or null when they're not limited at all — setting off,
 * a shift manager, or a volunteer with no access departments set (so turning the setting on
 * never leaves anyone with an empty page).
 *
 * @param int $user_id
 * @return int[]|null
 */
function eventadmin_get_volunteer_allowed_department_ids(int $user_id): ?array
{
    if (!eventadmin_shifts_restricted_to_departments() || user_can($user_id, 'eventadmin_manage_shifts')) {
        return null;
    }

    // No static cache: user meta and the term hierarchy are already cached by WordPress.
    $access = eventadmin_get_volunteer_access_department_ids($user_id);
    return empty($access) ? null : eventadmin_expand_department_ids($access);
}

/**
 * Whether the [eventadmin_profile] "Departments I want updates about" list offers a
 * department to this volunteer: never departments hidden from volunteers, and — while
 * "Shifts per department" limits them — only their shift-access departments (plus
 * sub-departments), so they don't learn about departments they can't see.
 *
 * @param int $user_id
 * @param int $term_id
 * @return bool
 */
function eventadmin_profile_department_offered(int $user_id, int $term_id): bool
{
    if ($term_id <= 0 || eventadmin_is_shift_category_hidden($term_id)) {
        return false;
    }
    $allowed = eventadmin_get_volunteer_allowed_department_ids($user_id);
    return $allowed === null || in_array($term_id, $allowed, true);
}

/**
 * A shift's departments. Unlike wp_get_post_terms() this uses WordPress's cache, which matters
 * on pages that go through hundreds of shifts.
 *
 * @param int $shift_id
 * @return WP_Term[]
 */
function eventadmin_get_shift_departments(int $shift_id): array
{
    $terms = get_the_terms($shift_id, 'eventadmin_shift_category');

    return is_array($terms) ? array_values($terms) : [];
}

/**
 * @param int $shift_id
 * @return int[]
 */
function eventadmin_get_shift_department_ids(int $shift_id): array
{
    return array_map(static fn($term) => (int) $term->term_id, eventadmin_get_shift_departments($shift_id));
}

/**
 * All published shifts except those that ended before yesterday, with everything the volunteer
 * pages need already loaded (details, departments, assigned people) instead of one query per
 * shift. Deliberately a day generous: whether a shift is over right now is up to the caller
 * (eventadmin_shift_has_ended()). Shifts without a date are included.
 *
 * @return WP_Post[]
 */
function eventadmin_get_current_shifts(): array
{
    global $wpdb;

    // Dates are stored as "Y-m-d H:i:s" or "Y-m-dTH:i"; both compare correctly with a plain date.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WP_Query can't express "end, or else start"
    $ids = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
         LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = 'shift_start'
         LEFT JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = 'shift_end'
         WHERE p.post_type = 'eventadmin_shift' AND p.post_status = 'publish'
         AND COALESCE(NULLIF(e.meta_value, ''), NULLIF(s.meta_value, ''), '9999') >= %s",
        wp_date('Y-m-d', time() - DAY_IN_SECONDS)
    ));
    if (!$ids) {
        return []; // an empty post__in would mean "all posts"
    }

    $shifts = get_posts(['post_type' => 'eventadmin_shift', 'numberposts' => -1, 'post__in' => array_map('intval', $ids)]);

    $user_ids = [];
    foreach ($shifts as $shift) {
        $user_ids = array_merge($user_ids, eventadmin_get_shift_assigned_user_ids($shift->ID));
    }
    cache_users(array_unique($user_ids));

    return $shifts;
}

/**
 * Whether a volunteer may see (and sign up for) a shift under the "Shifts per department"
 * setting. Shifts without a department are never restricted.
 *
 * @param int $user_id
 * @param int $shift_id
 * @return bool
 */
function eventadmin_volunteer_can_see_shift(int $user_id, int $shift_id): bool
{
    $allowed = eventadmin_get_volunteer_allowed_department_ids($user_id);
    if ($allowed === null) {
        return true;
    }

    $shift_terms = eventadmin_get_shift_department_ids($shift_id);

    return $shift_terms === [] || (bool) array_intersect($shift_terms, $allowed);
}

/**
 * Normalizes a shortcode's department="slug,slug" attribute into a safe comma-separated
 * slug list, for passing it on to a nested shortcode ([eventadmin] → [eventadmin_cockpit]
 * → [eventadmin_shiftselector]).
 *
 * @param array|string $atts
 * @return string
 */
function eventadmin_department_shortcode_attr($atts): string
{
    $raw = is_array($atts) && isset($atts['department']) ? (string) $atts['department'] : '';
    return implode(',', array_filter(array_map('sanitize_title', explode(',', $raw))));
}

/**
 * Builds the nested-shortcode attribute string for a department filter, e.g.
 * ' department="pantry,warehouse"', or '' when there is none.
 *
 * @param array|string $atts
 * @return string
 */
function eventadmin_department_shortcode_passthrough($atts): string
{
    $slugs = eventadmin_department_shortcode_attr($atts);
    return $slugs === '' ? '' : ' department="' . $slugs . '"';
}

/**
 * Builds indented <option> markup for a hierarchical department dropdown. Shared by every
 * admin department filter/select so children are always shown nested under their parent
 * the same way, instead of each screen re-implementing its own flat option loop.
 *
 * Every call site of this function is admin-only (Overview filters, the Edit/Add Shift
 * modal, Quick Edit, bulk email, the volunteer list) — a department hidden from volunteers
 * (see eventadmin_is_shift_category_hidden(), Shifts → Departments → "Hide from
 * volunteers") still needs to be selectable and recognizable here, just visibly marked, so
 * an admin isn't left guessing why a department volunteers keep asking about doesn't show
 * up for them. The volunteer-facing side (open-positions.php, shiftselector.php,
 * registration.php) filters hidden departments out entirely and does not use this function.
 *
 * @param WP_Term[]  $categories  From eventadmin_get_hierarchical_shift_categories().
 * @param string|int $selected    Currently selected value, matched against $value_field.
 * @param string     $value_field 'slug' or 'term_id' — which term property becomes the option value.
 * @return string
 */
function eventadmin_category_dropdown_options(array $categories, $selected, string $value_field = 'slug'): string
{
    $html = '';
    foreach ($categories as $cat) {
        $value  = $value_field === 'term_id' ? $cat->term_id : $cat->slug;
        $prefix = $cat->depth > 0 ? str_repeat('&nbsp;&nbsp;&nbsp;', $cat->depth) . '&#8211; ' : '';
        $suffix = eventadmin_is_shift_category_hidden($cat->term_id)
            ? ' ' . esc_html__('(hidden from volunteers)', 'eventadmin-volunteer-management')
            : '';
        $html  .= '<option value="' . esc_attr($value) . '"' . selected($selected, $value, false) . '>' . $prefix . esc_html($cat->name) . $suffix . '</option>';
    }
    return $html;
}

/**
 * Echoes the opening markup for the simple centered modal dialog (dark overlay + white box)
 * shared by every "quick popup form" in the admin — copy shifts, add/move/edit volunteer,
 * view profile, create volunteer, grant role, etc. Kept in one place instead of repeating
 * the same overlay/box styling in each of those call sites.
 *
 * @param string $overlay_id HTML id for the outer overlay element (shown/hidden by this id).
 * @param int    $max_width  Box width in pixels — wider for content-heavy modals (e.g. the
 *                            volunteer profile modal), 480 (the common case) by default.
 * @return void
 */
function eventadmin_render_modal_open(string $overlay_id, int $max_width = 480): void
{
    wp_enqueue_script('eventadmin-modal-accessibility', plugin_dir_url(__FILE__) . '../assets/js/modal-accessibility.js', [], filemtime(plugin_dir_path(__FILE__) . '../assets/js/modal-accessibility.js'), true);
    echo '<div id="' . esc_attr($overlay_id) . '" class="eventadmin-modal-overlay" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:100000;">';
    echo '<div role="dialog" aria-modal="true" tabindex="-1" style="position:relative;background:#fff;max-width:' . esc_attr($max_width) . 'px;margin:60px auto;padding:20px;border-radius:6px;max-height:80vh;overflow-y:auto;">';
}

/**
 * Echoes the "×" close button shared by every modal opened via eventadmin_render_modal_open().
 * Always carries the "eventadmin-modal-close" class (some pages close any open modal via a
 * single delegated handler on that class); pass $id as well for a page that instead binds
 * its own dedicated click handler to a specific button.
 *
 * @param string $id Optional HTML id, for a page with its own dedicated close handler.
 * @return void
 */
function eventadmin_render_modal_close_button(string $id = ''): void
{
    $id_attr = $id !== '' ? ' id="' . esc_attr($id) . '"' : '';
    echo '<button type="button"' . $id_attr . ' class="eventadmin-modal-close" aria-label="' . esc_attr__('Close', 'eventadmin-volunteer-management') . '" style="position:absolute;top:10px;right:10px;background:none;border:none;font-size:24px;line-height:1;cursor:pointer;color:#666;padding:4px 8px;">&times;</button>';
}

/**
 * Echoes the closing markup for a modal opened via eventadmin_render_modal_open().
 *
 * @return void
 */
function eventadmin_render_modal_close(): void
{
    echo '</div></div>';
}

/** Shared searchable select for manager assignment controls. */
function eventadmin_enqueue_searchable_select(): void
{
    $base = plugin_dir_path(__FILE__) . '../assets/';
    $url = plugin_dir_url(__FILE__) . '../assets/';
    wp_enqueue_script('eventadmin-searchable-select', $url . 'js/searchable-select.js', [], filemtime($base . 'js/searchable-select.js'), true);
    wp_enqueue_style('eventadmin-searchable-select', $url . 'css/searchable-select.css', [], filemtime($base . 'css/searchable-select.css'));
}

/**
 * The optional "Volunteer scheduling with EventAdmin" note under the volunteer-facing shift
 * lists (shift selector, open positions, sign-up form). Off by default, and only shown once
 * the site admin switches it on (Settings → Display → `eventadmin_show_credit`), as the
 * wordpress.org plugin guidelines require for any credit link on the public site. Printed at
 * most once per page, so the cockpit's embedded shift selector and a separate shortcode on
 * the same page don't show it twice.
 *
 * @return string HTML, or '' when switched off or already printed.
 */
function eventadmin_credit_html(): string
{
    static $printed = false;
    if ($printed || !get_option('eventadmin_show_credit', 0)) {
        return '';
    }
    $printed = true;

    $link = '<a href="' . esc_url('https://wordpress.org/plugins/eventadmin-volunteer-management/') . '" target="_blank" rel="noopener">EventAdmin</a>';
    /* translators: %s is a link with the plugin name "EventAdmin". */
    $text = sprintf(esc_html__('Volunteer scheduling with %s', 'eventadmin-volunteer-management'), $link);

    return '<p class="eventadmin-credit">' . $text . '</p>';
}
