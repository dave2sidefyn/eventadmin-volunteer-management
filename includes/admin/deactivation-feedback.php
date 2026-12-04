<?php
/**
 * EventAdmin Volunteer Management - Deactivation feedback
 *
 * Clicking "Deactivate" on the Plugins screen opens a short, optional survey asking why.
 * It never blocks deactivation: "Skip & deactivate" is always one click away, a failed or
 * slow request still deactivates, and bulk deactivation isn't intercepted at all.
 *
 * Nothing leaves the site unless the admin presses "Send & deactivate". Then one plain-text
 * email goes to the developer (EVENTADMIN_FEEDBACK_EMAIL) through the site's own wp_mail():
 * the chosen reason, the typed text, the plugin version and the site language. The website
 * address and the admin's email address are only included when the admin ticks the
 * "may contact me" box. No third-party service, no tracking, nothing stored on the site.
 *
 * Sites that don't want the survey (e.g. agencies) can turn it off with
 * add_filter('eventadmin_deactivation_feedback_enabled', '__return_false');
 *
 * @package EventAdminVolunteerManagement
 */

if (!defined('ABSPATH')) {
    exit; // Prevent direct access
}

const EVENTADMIN_FEEDBACK_EMAIL = 'dave@sidefyn.ch';

/**
 * The reasons offered in the survey, in display order. "detail" is the label of the
 * optional text field shown under a reason once it's picked (null = no extra field);
 * "note" is a short reassurance shown with it.
 *
 * @return array<string, array{label: string, detail: ?string, note?: string}>
 */
function eventadmin_deactivation_feedback_reasons(): array
{
    return [
        'just_testing'    => [
            'label'  => __('I was just trying it out', 'eventadmin-volunteer-management'),
            'detail' => null,
        ],
        'missing_feature' => [
            'label'  => __('A feature I need is missing', 'eventadmin-volunteer-management'),
            'detail' => __('Which feature would you need?', 'eventadmin-volunteer-management'),
        ],
        'too_complicated' => [
            'label'  => __('It is too complicated', 'eventadmin-volunteer-management'),
            'detail' => __('What was hard to use?', 'eventadmin-volunteer-management'),
        ],
        'not_working'     => [
            'label'  => __('Something is not working', 'eventadmin-volunteer-management'),
            'detail' => __('What happened?', 'eventadmin-volunteer-management'),
        ],
        'other_tool'      => [
            'label'  => __('I am switching to another tool', 'eventadmin-volunteer-management'),
            'detail' => __('Which tool?', 'eventadmin-volunteer-management'),
        ],
        'event_over'      => [
            'label'  => __('Our event is over, we only need it again next time', 'eventadmin-volunteer-management'),
            'detail' => null,
            'note'   => __('Good to know: your shifts, volunteers and settings stay saved while the plugin is deactivated.', 'eventadmin-volunteer-management'),
        ],
        'other'           => [
            'label'  => __('Other reason', 'eventadmin-volunteer-management'),
            'detail' => null,
        ],
    ];
}

/**
 * Whether the survey is shown to the current user on the Plugins screen.
 */
function eventadmin_deactivation_feedback_enabled(): bool
{
    if (!current_user_can('activate_plugins')) {
        return false;
    }
    /**
     * Filters whether the optional "Why are you deactivating?" survey is shown.
     *
     * @param bool $enabled Default true.
     */
    return (bool) apply_filters('eventadmin_deactivation_feedback_enabled', true);
}

/**
 * Loads the survey's script and styles on the Plugins screen only.
 *
 * @param string $hook_suffix
 */
function eventadmin_deactivation_feedback_enqueue(string $hook_suffix): void
{
    if ($hook_suffix !== 'plugins.php' || !eventadmin_deactivation_feedback_enabled()) {
        return;
    }

    $base = plugin_dir_path(__FILE__) . '../../assets/';
    $url  = plugin_dir_url(__FILE__) . '../../assets/';

    wp_enqueue_style(
        'eventadmin-deactivation-feedback',
        $url . 'css/deactivation-feedback.css',
        [],
        (string) filemtime($base . 'css/deactivation-feedback.css')
    );
    wp_enqueue_script(
        'eventadmin-deactivation-feedback',
        $url . 'js/deactivation-feedback.js',
        [],
        (string) filemtime($base . 'js/deactivation-feedback.js'),
        true
    );
    wp_localize_script('eventadmin-deactivation-feedback', 'EVENTADMIN_DEACTIVATION_FEEDBACK', [
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce'   => wp_create_nonce('eventadmin_deactivation_feedback'),
        'plugin'  => plugin_basename(dirname(__DIR__, 2) . '/eventadmin-volunteer-management.php'),
    ]);
}

add_action('admin_enqueue_scripts', 'eventadmin_deactivation_feedback_enqueue');

/**
 * Prints the survey dialog at the end of the Plugins screen.
 */
function eventadmin_deactivation_feedback_markup(): void
{
    if (($GLOBALS['hook_suffix'] ?? '') !== 'plugins.php' || !eventadmin_deactivation_feedback_enabled()) {
        return;
    }
    $user = wp_get_current_user();
    ?>
    <dialog id="eventadmin-deactivation-feedback" class="eventadmin-deactivation-feedback" aria-labelledby="eventadmin-deactivation-feedback-title">
        <form method="dialog" class="eventadmin-df-form">
            <h2 id="eventadmin-deactivation-feedback-title"><?php esc_html_e('Quick question before you go', 'eventadmin-volunteer-management'); ?></h2>
            <p class="eventadmin-df-intro"><?php esc_html_e('Why are you deactivating EventAdmin? Your answer helps me make it better for every event. It is optional, you can skip it.', 'eventadmin-volunteer-management'); ?></p>

            <fieldset class="eventadmin-df-reasons">
                <legend class="screen-reader-text"><?php esc_html_e('Reason for deactivating', 'eventadmin-volunteer-management'); ?></legend>
                <?php foreach (eventadmin_deactivation_feedback_reasons() as $key => $reason) : ?>
                    <div class="eventadmin-df-reason">
                        <label>
                            <input type="radio" name="eventadmin_df_reason" value="<?php echo esc_attr($key); ?>">
                            <?php echo esc_html($reason['label']); ?>
                        </label>
                        <?php if ($reason['detail'] !== null || !empty($reason['note'])) : ?>
                            <div class="eventadmin-df-reason-extra" data-reason="<?php echo esc_attr($key); ?>" hidden>
                                <?php if ($reason['detail'] !== null) : ?>
                                    <input type="text" class="regular-text" name="eventadmin_df_detail_<?php echo esc_attr($key); ?>" maxlength="300" aria-label="<?php echo esc_attr($reason['detail']); ?>" placeholder="<?php echo esc_attr($reason['detail']); ?>">
                                <?php endif; ?>
                                <?php if (!empty($reason['note'])) : ?>
                                    <p class="eventadmin-df-note"><?php echo esc_html($reason['note']); ?></p>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </fieldset>

            <label class="eventadmin-df-message-label" for="eventadmin-df-message"><?php esc_html_e('Anything else you would like to tell me? (optional)', 'eventadmin-volunteer-management'); ?></label>
            <textarea id="eventadmin-df-message" name="eventadmin_df_message" rows="3" maxlength="2000"></textarea>

            <label class="eventadmin-df-consent">
                <input type="checkbox" name="eventadmin_df_contact" value="1">
                <?php esc_html_e('Yes, David (the developer) may contact me to look at what EventAdmin still needs.', 'eventadmin-volunteer-management'); ?>
            </label>
            <div class="eventadmin-df-email" hidden>
                <label for="eventadmin-df-email"><?php esc_html_e('Your email address', 'eventadmin-volunteer-management'); ?></label>
                <input type="email" id="eventadmin-df-email" class="regular-text" name="eventadmin_df_email" value="<?php echo esc_attr($user->user_email); ?>" autocomplete="email">
            </div>

            <p class="eventadmin-df-privacy"><?php esc_html_e('Only sent if you press "Send & deactivate": your answer, the plugin version and the site language, by email to the developer. Your website address and email address are only included if you tick the box above.', 'eventadmin-volunteer-management'); ?></p>

            <div class="eventadmin-df-actions">
                <button type="button" class="button-link eventadmin-df-cancel"><?php esc_html_e('Cancel', 'eventadmin-volunteer-management'); ?></button>
                <span class="eventadmin-df-actions-main">
                    <button type="button" class="button eventadmin-df-skip"><?php esc_html_e('Skip & deactivate', 'eventadmin-volunteer-management'); ?></button>
                    <button type="button" class="button button-primary eventadmin-df-send" disabled><?php esc_html_e('Send & deactivate', 'eventadmin-volunteer-management'); ?></button>
                </span>
            </div>
        </form>
    </dialog>
    <?php
}

// Plain admin_footer, not admin_footer-plugins.php: that one runs after the footer scripts,
// so the dialog wouldn't exist yet when deactivation-feedback.js looks for it.
add_action('admin_footer', 'eventadmin_deactivation_feedback_markup');

/**
 * Builds the plain-text feedback email. Website and email address only with consent.
 *
 * @param array{reason: string, detail: string, message: string, contact: bool, email: string} $feedback
 * @return array{subject: string, body: string, headers: string[]}
 */
function eventadmin_deactivation_feedback_email(array $feedback): array
{
    $reasons = eventadmin_deactivation_feedback_reasons();
    // The developer reads every answer in one language, whatever the admin's language is.
    $reason_labels = [
        'just_testing'    => 'I was just trying it out',
        'missing_feature' => 'A feature I need is missing',
        'too_complicated' => 'It is too complicated',
        'not_working'     => 'Something is not working',
        'other_tool'      => 'I am switching to another tool',
        'event_over'      => 'Our event is over, we only need it again next time',
        'other'           => 'Other reason',
        ''                => 'No reason picked',
    ];
    $reason_label = $reason_labels[$feedback['reason']] ?? $reason_labels[''];

    $lines   = [];
    $lines[] = 'Reason: ' . $reason_label;
    if ($feedback['detail'] !== '' && isset($reasons[$feedback['reason']]) && $reasons[$feedback['reason']]['detail'] !== null) {
        $lines[] = 'Details: ' . $feedback['detail'];
    }
    if ($feedback['message'] !== '') {
        $lines[] = '';
        $lines[] = 'Message:';
        $lines[] = $feedback['message'];
    }
    $lines[] = '';
    $lines[] = 'Plugin version: ' . EVENTADMIN_VERSION;
    $lines[] = 'Site language: ' . get_locale();
    $user_locale = get_user_locale();
    if ($user_locale !== get_locale()) {
        $lines[] = 'Admin language: ' . $user_locale;
    }

    $headers = [];
    if ($feedback['contact']) {
        $lines[] = '';
        $lines[] = 'May be contacted: yes';
        $lines[] = 'Website: ' . home_url('/');
        if ($feedback['email'] !== '') {
            $lines[] = 'Email: ' . $feedback['email'];
            $headers[] = 'Reply-To: ' . $feedback['email'];
        }
    } else {
        $lines[] = 'May be contacted: no';
    }

    return [
        'subject' => 'EventAdmin deactivation feedback: ' . $reason_label,
        'body'    => implode("\n", $lines) . "\n",
        'headers' => $headers,
    ];
}

/**
 * AJAX: sends the survey answer. Always answers quickly; the browser deactivates either way.
 */
function eventadmin_ajax_deactivation_feedback(): void
{
    check_ajax_referer('eventadmin_deactivation_feedback', 'nonce');
    if (!eventadmin_deactivation_feedback_enabled()) {
        wp_send_json_error(null, 403);
    }

    $reason = sanitize_key(wp_unslash($_POST['reason'] ?? ''));
    if (!array_key_exists($reason, eventadmin_deactivation_feedback_reasons())) {
        $reason = '';
    }
    $detail  = mb_substr(sanitize_text_field(wp_unslash($_POST['detail'] ?? '')), 0, 300);
    $message = mb_substr(sanitize_textarea_field(wp_unslash($_POST['message'] ?? '')), 0, 2000);
    $contact = !empty($_POST['contact']) && $_POST['contact'] === '1';
    $email   = $contact ? sanitize_email(wp_unslash($_POST['email'] ?? '')) : '';
    if ($email !== '' && !is_email($email)) {
        $email = '';
    }

    if ($reason === '' && $message === '' && $detail === '') {
        wp_send_json_success(['sent' => false]); // nothing to send
    }

    // One answer per admin per few minutes is plenty — guards against double clicks.
    $throttle_key = 'eventadmin_df_sent_' . get_current_user_id();
    if (get_transient($throttle_key)) {
        wp_send_json_success(['sent' => false]);
    }
    set_transient($throttle_key, 1, 5 * MINUTE_IN_SECONDS);

    $mail = eventadmin_deactivation_feedback_email([
        'reason'  => $reason,
        'detail'  => $detail,
        'message' => $message,
        'contact' => $contact,
        'email'   => $email,
    ]);
    $sent = wp_mail(EVENTADMIN_FEEDBACK_EMAIL, $mail['subject'], $mail['body'], $mail['headers']);

    wp_send_json_success(['sent' => (bool) $sent]);
}

add_action('wp_ajax_eventadmin_deactivation_feedback', 'eventadmin_ajax_deactivation_feedback');
