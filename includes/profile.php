<?php
/**
 * EventAdmin Volunteer Management - Profile management for volunteers
 * Allows volunteers to edit their own profile (first name, last name, phone number, email).
 *
 * @package EventAdminVolunteerManagement
 * @namespace EventAdmin\VolunteerManagement
 */

if (!defined('ABSPATH')) {
    exit; // Prevent direct access
}

/**
 * Shortcode for the profile form
 *
 * @return bool|string|null HTML output of the profile form
 */
function eventadmin_profile_shortcode($atts = []): bool|string|null
{
    if (!is_user_logged_in()) return esc_html__('Please log in first.', 'eventadmin-volunteer-management');

    // Personal data and email settings are one form with one save button. notifications="no"
    // leaves the email settings out, for sites that show [eventadmin_notifications] elsewhere.
    $atts = shortcode_atts(['notifications' => 'yes'], is_array($atts) ? $atts : [], 'eventadmin_profile');

    $user         = wp_get_current_user();
    $phone        = get_user_meta($user->ID, 'eventadmin_phone', true);
    ob_start(); ?>
    <div class="eventadmin-form-wrapper eventadmin-settings">

        <?php if (
            isset($_GET['update'], $_GET['_wpnonce']) &&
            $_GET['update'] === 'success' &&
            wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'eventadmin_profile_success')
        ) : ?>
            <div class="hinweis-box hinweis-box-success">
                <?php esc_html_e('✅ Your profile was saved successfully.', 'eventadmin-volunteer-management'); ?>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['password_error']) && $_GET['password_error'] === 'too_short') : ?>
            <div class="hinweis-box hinweis-box-warning">
                <?php echo esc_html(sprintf(
                /* translators: %d = minimum number of characters */
                    __('Your other changes were saved, but the password was not: it must be at least %d characters long.', 'eventadmin-volunteer-management'),
                    EVENTADMIN_MIN_PASSWORD_LENGTH
                )); ?>
            </div>
        <?php endif; ?>

        <?php if (empty($phone)) : ?>
            <div class="hinweis-box hinweis-box-warning">
                <?php echo wp_kses_post(__('<strong>Profile incomplete:</strong> Please enter your phone number so we can reach you in case of last-minute changes.', 'eventadmin-volunteer-management')); ?>

            </div>
        <?php endif; ?>

        <form method="post" class="eventadmin-form">
        <div class="eventadmin-settings-cards">
        <div class="eventadmin-settings-column">
        <section class="eventadmin-pref-group">
            <h3 class="eventadmin-pref-heading"><?php esc_html_e('My details', 'eventadmin-volunteer-management'); ?></h3>
            <div class="eventadmin-field-grid">
            <label><?php esc_html_e('First name', 'eventadmin-volunteer-management'); ?>
                <input type="text" name="eventadmin_first_name" value="<?php echo esc_attr($user->first_name); ?>"
                       required>
            </label>

            <label><?php esc_html_e('Last name', 'eventadmin-volunteer-management'); ?>
                <input type="text" name="eventadmin_last_name" value="<?php echo esc_attr($user->last_name); ?>"
                       required>
            </label>
            <label><?php esc_html_e('Phone number', 'eventadmin-volunteer-management'); ?>
                <input type="text" name="eventadmin_phone" value="<?php echo esc_attr($phone); ?>">
            </label>
            <label><?php esc_html_e('E-Mail', 'eventadmin-volunteer-management'); ?>
                <input type="text" name="eventadmin_email" value="<?php echo esc_attr($user->user_email); ?>" readonly
                       style="background: #eee;">
            </label>
            </div>

            <?php if (eventadmin_password_login_enabled()) : ?>
                <label><?php echo eventadmin_user_has_own_password($user->ID)
                        ? esc_html__('New password (leave empty to keep your current one)', 'eventadmin-volunteer-management')
                        : esc_html__('Password (optional)', 'eventadmin-volunteer-management'); ?>
                    <input type="password" id="eventadmin-new-password" name="eventadmin_new_password" autocomplete="new-password"
                           minlength="<?php echo esc_attr(EVENTADMIN_MIN_PASSWORD_LENGTH); ?>">
                </label>
                <p class="eventadmin-field-hint"><?php esc_html_e('You can always log in with a link sent by email instead.', 'eventadmin-volunteer-management'); ?></p>
            <?php endif; ?>

        </section>
        <?php echo eventadmin_passkey_profile_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside ?>
        </div>
        <?php if ($atts['notifications'] !== 'no') : ?>
            <div class="eventadmin-settings-column">
                <?php eventadmin_render_notification_fields($user->ID); ?>
                <input type="hidden" name="eventadmin_with_notifications" value="1">
            </div>
        <?php endif; ?>
        </div>

            <?php wp_nonce_field('eventadmin_profile_update', 'eventadmin_profile_nonce'); ?>

            <button type="submit"
                    name="eventadmin_profile_submit"><?php esc_html_e('Save', 'eventadmin-volunteer-management'); ?></button>
        </form>
    </div>
    <?php
    return ob_get_clean();
}

add_shortcode('eventadmin_profile', 'eventadmin_profile_shortcode');

/**
 * The two groups of email settings, without form or save button: part of the profile form and
 * of a standalone [eventadmin_notifications]. Saved by eventadmin_save_notification_settings().
 */
function eventadmin_render_notification_fields(int $user_id): void
{
    $announcements     = get_user_meta($user_id, 'eventadmin_announcements', true) !== '0';
    $email_on_assign   = eventadmin_volunteer_wants_email($user_id, 'assign');
    $email_on_unassign = eventadmin_volunteer_wants_email($user_id, 'unassign');
    $email_reminders   = eventadmin_volunteer_wants_email($user_id, 'reminder');
    // Only offer the reminder switch while the site actually sends reminders.
    $reminders_enabled = eventadmin_get_reminder_days() !== [];
    // Only departments this volunteer can see are offered — a volunteer can't subscribe to
    // something they can't see (hidden departments, or ones outside their shift access).
    $departments = array_values(array_filter(
        eventadmin_get_hierarchical_shift_categories(),
        fn($term) => eventadmin_profile_department_offered($user_id, (int) $term->term_id)
    ));
    $linked_departments = eventadmin_get_volunteer_department_ids($user_id);

    $option = static function (string $name, bool $checked, string $label, array $extra = []): void {
        $style = isset($extra['depth']) && $extra['depth'] > 0 ? ' style="padding-left:' . esc_attr((string) ($extra['depth'] * 1.5)) . 'rem;"' : '';
        echo '<label class="eventadmin-pref"' . $style . '>';
        echo '<input type="checkbox" name="' . esc_attr($name) . '" value="' . esc_attr($extra['value'] ?? '1') . '"'
            . (isset($extra['class']) ? ' class="' . esc_attr($extra['class']) . '"' : '')
            . (isset($extra['depth']) ? ' data-depth="' . esc_attr((string) $extra['depth']) . '"' : '')
            . checked($checked, true, false) . '>';
        echo '<span>' . esc_html($label) . '</span>';
        echo '</label>';
    };
    ?>
            <section class="eventadmin-pref-group">
                <h3 class="eventadmin-pref-heading"><?php esc_html_e('Emails about my shifts', 'eventadmin-volunteer-management'); ?></h3>
                <?php
                $option('eventadmin_email_on_assign', $email_on_assign, __('Confirmation when I sign up for a shift', 'eventadmin-volunteer-management'));
                $option('eventadmin_email_on_unassign', $email_on_unassign, __('Confirmation when I cancel a shift', 'eventadmin-volunteer-management'));
                if ($reminders_enabled) {
                    $option('eventadmin_email_reminders', $email_reminders, __('Reminders before my shifts', 'eventadmin-volunteer-management'));
                }
                ?>
                <p class="eventadmin-pref-note"><?php esc_html_e('When the organizers add you to a shift or remove you from one, they can still let you know by email.', 'eventadmin-volunteer-management'); ?></p>
            </section>

            <section class="eventadmin-pref-group">
                <h3 class="eventadmin-pref-heading"><?php esc_html_e('News from the organizers', 'eventadmin-volunteer-management'); ?></h3>
                <?php $option('eventadmin_announcements', $announcements, __('Receive announcements about new shifts and events', 'eventadmin-volunteer-management')); ?>

                <?php if (!empty($departments)) :
                    $department_checkboxes_js_path = plugin_dir_path(__FILE__) . '../assets/js/department-checkboxes.js';
                    wp_enqueue_script(
                        'eventadmin-department-checkboxes',
                        plugin_dir_url(__FILE__) . '../assets/js/department-checkboxes.js',
                        [],
                        file_exists($department_checkboxes_js_path) ? filemtime($department_checkboxes_js_path) : null,
                        true
                    );
                    ?>
                    <h4 class="eventadmin-pref-subheading"><?php esc_html_e('Departments I want updates about', 'eventadmin-volunteer-management'); ?></h4>
                    <p class="eventadmin-pref-intro"><?php esc_html_e('These departments can send you updates independently of general announcements. This does not change which shifts you can sign up for.', 'eventadmin-volunteer-management'); ?></p>
                    <div class="eventadmin-department-checklist">
                        <?php foreach ($departments as $department) {
                            $option('eventadmin_department[]', in_array($department->term_id, $linked_departments, true), $department->name, [
                                'value' => (string) $department->term_id,
                                'class' => 'eventadmin-department-checkbox',
                                'depth' => (int) $department->depth,
                            ]);
                        } ?>
                    </div>
                <?php endif; ?>
            </section>
    <?php
}

/**
 * Shortcode [eventadmin_notifications]: which emails a volunteer gets, on a page of its own
 * (the profile already contains the same settings). Two groups in one style: "My shifts" (confirmations for their own sign-ups/cancellations, reminders) and
 * "News from the organizers" (general announcements, department updates). Saved by
 * eventadmin_handle_notification_settings_update(), separately from the profile form.
 *
 * @return string
 */
function eventadmin_notification_settings_shortcode(): string
{
    if (!is_user_logged_in()) return esc_html__('Please log in first.', 'eventadmin-volunteer-management');

    $saved = isset($_GET['notifications'], $_GET['_wpnonce']) && $_GET['notifications'] === 'saved'
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'eventadmin_notifications_saved');

    ob_start(); ?>
    <div class="eventadmin-form-wrapper eventadmin-settings eventadmin-notification-settings">
        <?php if ($saved) : ?>
            <div class="hinweis-box hinweis-box-success">
                <?php esc_html_e('✅ Your notification settings were saved.', 'eventadmin-volunteer-management'); ?>
            </div>
        <?php endif; ?>

        <form method="post" class="eventadmin-form">
            <div class="eventadmin-settings-cards">
            <?php eventadmin_render_notification_fields(get_current_user_id()); ?>
            </div>

            <?php wp_nonce_field('eventadmin_notifications_update', 'eventadmin_notifications_nonce'); ?>
            <button type="submit" name="eventadmin_notifications_submit"><?php esc_html_e('Save', 'eventadmin-volunteer-management'); ?></button>
        </form>
    </div>
    <?php
    return ob_get_clean();
}

add_shortcode('eventadmin_notifications', 'eventadmin_notification_settings_shortcode');

/**
 * Saves the submitted email settings. Callers check the nonce and that the settings were part
 * of the form: a missing checkbox means "off".
 */
function eventadmin_save_notification_settings(int $user_id): void
{
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked by the callers
    update_user_meta($user_id, 'eventadmin_announcements', isset($_POST['eventadmin_announcements']) ? 1 : 0);

    // Stored as '1'/'0' so an unset meta (accounts from before this setting) still means "on".
    update_user_meta($user_id, 'eventadmin_email_on_assign', isset($_POST['eventadmin_email_on_assign']) ? '1' : '0');
    update_user_meta($user_id, 'eventadmin_email_on_unassign', isset($_POST['eventadmin_email_on_unassign']) ? '1' : '0');
    // The reminder switch is only shown while reminders are on; don't turn it off just
    // because it wasn't on the form.
    if (eventadmin_get_reminder_days() !== []) {
        update_user_meta($user_id, 'eventadmin_email_reminders', isset($_POST['eventadmin_email_reminders']) ? '1' : '0');
    }

    $posted_departments = (isset($_POST['eventadmin_department']) && is_array($_POST['eventadmin_department']))
        ? wp_unslash($_POST['eventadmin_department'])
        : [];
    // Only accept departments the form actually offered (no subscribing to a department
    // outside the volunteer's shift access by tampering with the POST). Departments that
    // weren't offered keep any existing link (e.g. set by an admin) instead of this form
    // silently dropping it just because it wasn't an option to toggle.
    $posted_departments = array_filter(
        array_map('absint', $posted_departments),
        fn($term_id) => eventadmin_profile_department_offered($user_id, $term_id)
    );
    $preserved_departments = array_filter(
        eventadmin_get_volunteer_department_ids($user_id),
        fn($term_id) => !eventadmin_profile_department_offered($user_id, (int) $term_id)
    );
    eventadmin_save_volunteer_department_ids($user_id, array_merge($posted_departments, $preserved_departments));
    // phpcs:enable
}

/**
 * Saves the notification settings form (see eventadmin_notification_settings_shortcode()).
 */
function eventadmin_handle_notification_settings_update(): void
{
    if (!is_user_logged_in() || !isset($_POST['eventadmin_notifications_submit'])) {
        return;
    }

    if (!isset($_POST['eventadmin_notifications_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['eventadmin_notifications_nonce'])), 'eventadmin_notifications_update')) {
        wp_die();
    }

    $user_id = get_current_user_id();

    eventadmin_save_notification_settings($user_id);

    wp_safe_redirect(add_query_arg([
        'notifications'  => 'saved',
        'eventadmin_tab' => 'profile',
        '_wpnonce'       => wp_create_nonce('eventadmin_notifications_saved'),
    ], remove_query_arg(['update', 'password_error'])));
    exit;
}

add_action('init', 'eventadmin_handle_notification_settings_update');

/**
 * Handles the profile update
 * Called when the profile form is submitted
 *
 * @return void
 */
function eventadmin_handle_profile_update(): void
{
    if (!is_user_logged_in() || !isset($_POST['eventadmin_profile_submit'])) {
        return;
    }

    if (!isset($_POST['eventadmin_profile_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['eventadmin_profile_nonce'])), 'eventadmin_profile_update')) {
        wp_die();
    }

    $user_id = get_current_user_id();

    // Sanitize all inputs
    $email = isset($_POST['eventadmin_email']) ? sanitize_email(wp_unslash($_POST['eventadmin_email'])) : '';
    $first_name = isset($_POST['eventadmin_first_name']) ? sanitize_text_field(wp_unslash($_POST['eventadmin_first_name'])) : '';
    $last_name = isset($_POST['eventadmin_last_name']) ? sanitize_text_field(wp_unslash($_POST['eventadmin_last_name'])) : '';
    $phone = isset($_POST['eventadmin_phone']) ? sanitize_text_field(wp_unslash($_POST['eventadmin_phone'])) : '';

    if (!empty($email)) {
        $existing = get_user_by('email', $email);
        if ($existing && $existing->ID !== $user_id) {
            wp_die(esc_html__('This email address is already used by another user.', 'eventadmin-volunteer-management'));
        }
    }

    wp_update_user([
        'ID' => $user_id,
        'first_name' => $first_name,
        'last_name' => $last_name,
        'user_email' => $email,
    ]);

    update_user_meta($user_id, 'eventadmin_phone', $phone);

    if (isset($_POST['eventadmin_with_notifications'])) {
        eventadmin_save_notification_settings($user_id);
    }

    $redirect_args = [
        'update'         => 'success',
        'eventadmin_tab' => 'profile',
        '_wpnonce' => wp_create_nonce('eventadmin_profile_success'),
    ];

    // Optional password (only when password login is enabled). Passwords are taken verbatim —
    // sanitizing would change what the user typed.
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    $new_password = isset($_POST['eventadmin_new_password']) ? (string) wp_unslash($_POST['eventadmin_new_password']) : '';
    if ($new_password !== '' && eventadmin_password_login_enabled()) {
        if (is_wp_error(eventadmin_set_volunteer_password($user_id, $new_password))) {
            $redirect_args['password_error'] = 'too_short';
        }
    }

    $redirect_url = add_query_arg($redirect_args, remove_query_arg(['password_error', 'notifications']));

    wp_safe_redirect($redirect_url);
    exit;
}

add_action('init', 'eventadmin_handle_profile_update');
