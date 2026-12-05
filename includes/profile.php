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
function eventadmin_profile_shortcode(): bool|string|null
{
    if (!is_user_logged_in()) return esc_html__('Please log in first.', 'eventadmin-volunteer-management');

    $user         = wp_get_current_user();
    $phone        = get_user_meta($user->ID, 'eventadmin_phone', true);
    $announcements = get_user_meta($user->ID, 'eventadmin_announcements', true);
    // Default: opted-in (empty meta = 1)
    $announcements = ($announcements === '0') ? 0 : 1;
    $email_on_assign   = eventadmin_volunteer_wants_email($user->ID, 'assign');
    $email_on_unassign = eventadmin_volunteer_wants_email($user->ID, 'unassign');
    $email_reminders   = eventadmin_volunteer_wants_email($user->ID, 'reminder');
    // Only offer the reminder switch while the site actually sends reminders.
    $reminders_enabled = eventadmin_get_reminder_days() !== [];
    // Only departments this volunteer can see are offered — a volunteer can't subscribe to
    // something they can't see (hidden departments, or ones outside their shift access).
    $departments = array_values(array_filter(
        eventadmin_get_hierarchical_shift_categories(),
        fn($term) => eventadmin_profile_department_offered($user->ID, (int) $term->term_id)
    ));
    $linked_departments = eventadmin_get_volunteer_department_ids($user->ID);

    ob_start(); ?>
    <div class="eventadmin-form-wrapper">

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
            <label><?php esc_html_e('First name', 'eventadmin-volunteer-management'); ?>
                <input type="text" name="eventadmin_first_name" value="<?php echo esc_attr($user->first_name); ?>"
                       required>
            </label>

            <label><?php esc_html_e('Last name', 'eventadmin-volunteer-management'); ?>
                <input type="text" name="eventadmin_last_name" value="<?php echo esc_attr($user->last_name); ?>"
                       required>
            </label>
            <label><?php esc_html_e('Phone number', 'eventadmin-volunteer-management'); ?>
                <input type="text" name="eventadmin_phone" value="<?php echo esc_attr($phone); ?>" required>
            </label>
            <label><?php esc_html_e('E-Mail', 'eventadmin-volunteer-management'); ?>
                <input type="text" name="eventadmin_email" value="<?php echo esc_attr($user->user_email); ?>" readonly
                       style="background: #eee;">
            </label>

            <?php if (eventadmin_password_login_enabled()) : ?>
                <label><?php echo eventadmin_user_has_own_password($user->ID)
                        ? esc_html__('New password (leave empty to keep your current one)', 'eventadmin-volunteer-management')
                        : esc_html__('Password (optional)', 'eventadmin-volunteer-management'); ?>
                    <input type="password" name="eventadmin_new_password" autocomplete="new-password"
                           minlength="<?php echo esc_attr(EVENTADMIN_MIN_PASSWORD_LENGTH); ?>">
                </label>
                <p class="eventadmin-field-hint"><?php esc_html_e('You can always log in with a link sent by email instead.', 'eventadmin-volunteer-management'); ?></p>
            <?php endif; ?>

            <label class="eventadmin-checkbox-label">
                <input type="checkbox" name="eventadmin_announcements" value="1"<?php checked($announcements, 1); ?>>
                <?php esc_html_e('Receive announcements about new shifts and events', 'eventadmin-volunteer-management'); ?>
            </label>

            <fieldset class="eventadmin-email-preferences">
                <legend><?php esc_html_e('Emails about my shifts', 'eventadmin-volunteer-management'); ?></legend>
                <label class="eventadmin-checkbox-label">
                    <input type="checkbox" name="eventadmin_email_on_assign" value="1"<?php checked($email_on_assign); ?>>
                    <?php esc_html_e('Confirmation when I sign up for a shift', 'eventadmin-volunteer-management'); ?>
                </label>
                <label class="eventadmin-checkbox-label">
                    <input type="checkbox" name="eventadmin_email_on_unassign" value="1"<?php checked($email_on_unassign); ?>>
                    <?php esc_html_e('Confirmation when I cancel a shift', 'eventadmin-volunteer-management'); ?>
                </label>
                <?php if ($reminders_enabled) : ?>
                    <label class="eventadmin-checkbox-label">
                        <input type="checkbox" name="eventadmin_email_reminders" value="1"<?php checked($email_reminders); ?>>
                        <?php esc_html_e('Reminders before my shifts', 'eventadmin-volunteer-management'); ?>
                    </label>
                <?php endif; ?>
                <p class="eventadmin-field-hint"><?php esc_html_e('When the organizers add you to a shift or remove you from one, they can still let you know by email.', 'eventadmin-volunteer-management'); ?></p>
            </fieldset>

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
                <details class="eventadmin-departments-toggle eventadmin-department-checklist"<?php echo !empty($linked_departments) ? ' open' : ''; ?>>
                    <summary><?php esc_html_e('Departments I want updates about', 'eventadmin-volunteer-management'); ?></summary>
                    <p><?php esc_html_e('These departments can send you updates independently of general announcements. This does not change which shifts you can sign up for.', 'eventadmin-volunteer-management'); ?></p>
                    <?php foreach ($departments as $department) : ?>
                        <label class="eventadmin-checkbox-label"<?php echo $department->depth > 0 ? ' style="margin-left:' . esc_attr($department->depth * 20) . 'px;"' : ''; ?>>
                            <input type="checkbox" class="eventadmin-department-checkbox" data-depth="<?php echo esc_attr($department->depth); ?>"
                                   name="eventadmin_department[]"
                                   value="<?php echo esc_attr($department->term_id); ?>"
                                <?php checked(in_array($department->term_id, $linked_departments, true)); ?>>
                            <?php echo esc_html($department->name); ?>
                        </label>
                    <?php endforeach; ?>
                </details>
            <?php endif; ?>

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

    $announcements = isset($_POST['eventadmin_announcements']) ? 1 : 0;
    update_user_meta($user_id, 'eventadmin_announcements', $announcements);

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

    $redirect_args = [
        'update'   => 'success',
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

    $redirect_url = add_query_arg($redirect_args, remove_query_arg('password_error'));

    wp_safe_redirect($redirect_url);
    exit;
}

add_action('init', 'eventadmin_handle_profile_update');
