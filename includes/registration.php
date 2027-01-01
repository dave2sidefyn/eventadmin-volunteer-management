<?php
/**
 * EventAdmin Volunteer Management - Registration of volunteers
 * Allows users to register as volunteers and create a profile.
 *
 * @package EventAdminVolunteerManagement
 * @namespace EventAdmin\VolunteerManagement
 */

if (!defined('ABSPATH')) {
    exit; // Prevent direct access
}

/**
 * Normalizes the email address, especially for Gmail addresses.
 *
 * @param string $email The email address to normalize.
 * @return string The normalized email address.
 */
function eventadmin_normalize_email(string $email): string
{
    $email = sanitize_email($email);
    if (str_contains($email, '@gmail.com')) {
        [$local, $domain] = explode('@', $email);
        $local = preg_replace('/\+.*$/', '', $local); // Remove +alias
        return $local . '@' . $domain;
    }
    return $email;
}

/**
 * Returns true when a CAPTCHA provider is selected and a site key is configured.
 * Cloudflare Turnstile is configured via the Simple Cloudflare Turnstile plugin instead,
 * so it only needs that plugin to be active.
 */
function eventadmin_captcha_is_enabled(): bool
{
    $provider = get_option('eventadmin_captcha_provider', 'none');
    if ($provider === 'cf_turnstile') {
        return function_exists('cfturnstile_field_show')
            && function_exists('cfturnstile_check')
            && !empty(get_option('cfturnstile_key', ''))
            && !empty(get_option('cfturnstile_secret', ''));
    }
    return $provider !== 'none' && !empty(get_option('eventadmin_captcha_site_key', ''));
}

function eventadmin_enqueue_captcha_script(): void
{
    if (!eventadmin_captcha_is_enabled()) {
        return;
    }
    $provider = get_option('eventadmin_captcha_provider', 'none');
    $site_key = get_option('eventadmin_captcha_site_key', '');

    if ($provider === 'cf_turnstile') {
        // The Simple Cloudflare Turnstile plugin enqueues its own script when the widget renders.
        return;
    } elseif ($provider === 'recaptcha_v2') {
        wp_enqueue_script('eventadmin-captcha', 'https://www.google.com/recaptcha/api.js', [], null, true);
    } elseif ($provider === 'hcaptcha') {
        wp_enqueue_script('eventadmin-captcha', 'https://js.hcaptcha.com/1/api.js', [], null, true);
    } elseif ($provider === 'recaptcha_v3') {
        wp_enqueue_script('eventadmin-captcha', 'https://www.google.com/recaptcha/api.js?render=' . urlencode($site_key), [], null, true);
        $js_path = plugin_dir_path(__FILE__) . '../assets/js/captcha-v3.js';
        wp_enqueue_script(
            'eventadmin-captcha-v3',
            plugin_dir_url(__FILE__) . '../assets/js/captcha-v3.js',
            ['eventadmin-captcha'],
            file_exists($js_path) ? filemtime($js_path) : null,
            true
        );
        wp_localize_script('eventadmin-captcha-v3', 'eventadminCaptchaV3', ['siteKey' => $site_key]);
    }
}

/**
 * Logs a blocked registration attempt to error_log and the admin-visible blocked log.
 */
function eventadmin_log_blocked_registration(string $email, string $reason): void
{
    $provider = get_option('eventadmin_captcha_provider', 'none');
    $ip       = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? ''));

    $message = sprintf(
        '[EventAdmin] Registration blocked (%s / %s) — email: %s, IP: %s',
        $reason,
        $provider,
        $email ?: '(unknown)',
        $ip
    );

    // Write to PHP error log (routes to WP_DEBUG_LOG path when WP_DEBUG_LOG is set)
    error_log($message);

    // Also write to a dedicated plugin log file as a reliable fallback
    $log_file = WP_CONTENT_DIR . '/eventadmin.log';
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
    file_put_contents($log_file, '[' . current_time('Y-m-d H:i:s') . '] ' . $message . PHP_EOL, FILE_APPEND | LOCK_EX);

    $log   = get_option('eventadmin_blocked_log', []);
    $log[] = [
        'time'     => time(),
        'email'    => $email,
        'ip'       => $ip,
        'provider' => $provider,
        'reason'   => $reason,
    ];
    update_option('eventadmin_blocked_log', array_slice($log, -100), false);
}

/**
 * Renders the CAPTCHA widget div if a provider is configured. The volunteer page renders
 * both its forms ("I'm new" and "I already have an account") at once, so each call gets
 * its own $suffix — Turnstile needs a unique widget ID per form, and the reCAPTCHA v3
 * token field carries no ID at all (captcha-v3.js looks it up inside the submitted form).
 *
 * @param string $suffix Unique per form on the page, e.g. '-signup' / '-login'.
 */
function eventadmin_render_captcha_widget(string $suffix = ''): void
{
    if (!eventadmin_captcha_is_enabled()) {
        return;
    }
    $provider = get_option('eventadmin_captcha_provider', 'none');
    $site_key = get_option('eventadmin_captcha_site_key', '');

    if ($provider === 'cf_turnstile') {
        cfturnstile_field_show('', '', 'eventadmin_register', '-eventadmin-register' . $suffix);
    } elseif ($provider === 'recaptcha_v3') {
        // v3 is invisible — JS populates this hidden field before submit
        echo '<input type="hidden" name="g-recaptcha-response" class="eventadmin-recaptcha-v3-token">';
    } else {
        $class = $provider === 'recaptcha_v2' ? 'g-recaptcha' : 'h-captcha';
        echo '<div class="' . esc_attr($class) . '" data-sitekey="' . esc_attr($site_key) . '"></div>';
    }
}

/**
 * Verifies the CAPTCHA token server-side. Returns true when CAPTCHA is disabled.
 */
function eventadmin_verify_captcha_response(): bool
{
    if (!eventadmin_captcha_is_enabled()) {
        return true;
    }
    $provider = get_option('eventadmin_captcha_provider', 'none');
    $secret   = get_option('eventadmin_captcha_secret_key', '');

    if ($provider === 'cf_turnstile') {
        $result = cfturnstile_check();
        return !empty($result['success']);
    }

    if ($provider === 'recaptcha_v3') {
        $token = trim(wp_unslash($_POST['g-recaptcha-response'] ?? ''));
        if (empty($token)) {
            return false;
        }
        $result = wp_remote_post('https://www.google.com/recaptcha/api/siteverify', [
            'body'    => 'secret=' . rawurlencode($secret) . '&response=' . rawurlencode($token),
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
        ]);
        if (is_wp_error($result)) {
            return true; // Fail open: don't block registrations if the CAPTCHA API is unreachable
        }
        $data      = json_decode(wp_remote_retrieve_body($result), true);
        $threshold = (float) get_option('eventadmin_captcha_v3_threshold', 0.5);
        return !empty($data['success']) && isset($data['score']) && (float) $data['score'] >= $threshold;
    }

    $field      = $provider === 'recaptcha_v2' ? 'g-recaptcha-response' : 'h-captcha-response';
    $token      = trim(wp_unslash($_POST[$field] ?? ''));
    $verify_url = $provider === 'recaptcha_v2'
        ? 'https://www.google.com/recaptcha/api/siteverify'
        : 'https://hcaptcha.com/siteverify';

    if (empty($token)) {
        return false;
    }
    $result = wp_remote_post($verify_url, [
        'body'    => 'secret=' . rawurlencode($secret) . '&response=' . rawurlencode($token),
        'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
    ]);
    if (is_wp_error($result)) {
        return true; // Fail open: don't block registrations if the CAPTCHA API is unreachable
    }
    $body = wp_remote_retrieve_body($result);
    $data = json_decode($body, true);
    if (empty($data['success'])) {
        error_log('[EventAdmin] CAPTCHA verification failed. Provider: ' . $provider . ', Response: ' . $body);
    }
    return !empty($data['success']);
}

/**
 * Who may become a volunteer through the volunteer page (Settings → General → Registration →
 * "New volunteers", option eventadmin_registration_mode):
 * - 'open' (default): anyone can register and sign up for shifts right away;
 * - 'approval': anyone can register, but sees no shifts until an organizer approves them on
 *   the Volunteers page (user meta eventadmin_pending_approval, see
 *   eventadmin_mark_pending_approval());
 * - 'closed': no registration; only volunteers a manager adds can log in and see shifts.
 */
function eventadmin_registration_mode(): string
{
    $mode = (string) get_option('eventadmin_registration_mode', 'open');
    return in_array($mode, ['open', 'approval', 'closed'], true) ? $mode : 'open';
}

/**
 * Whether new volunteers may create their own account on the volunteer page. When not, the
 * "I'm new" form is hidden and refused server-side, and logging in with a login link or
 * social login never grants the volunteer role to an account that doesn't have it yet.
 */
function eventadmin_self_registration_enabled(): bool
{
    return eventadmin_registration_mode() !== 'closed';
}

/**
 * Whether a volunteer registered while approval was required and hasn't been approved yet.
 */
function eventadmin_volunteer_is_pending(int $user_id): bool
{
    return (bool) get_user_meta($user_id, 'eventadmin_pending_approval', true);
}

/**
 * Gives an account the volunteer role from the volunteer page (registration form, login link,
 * social login), following the registration mode: nothing when registration is closed, and
 * "awaiting approval" when approval is required.
 */
function eventadmin_grant_self_service_volunteer_role(WP_User $user, bool $replace_default_role = false): void
{
    if (!eventadmin_self_registration_enabled() || in_array('eventadmin_volunteer', (array) $user->roles, true)) {
        return;
    }
    $roles = (array) $user->roles;
    if ($replace_default_role && ($roles === [] || $roles === [get_option('default_role')])) {
        $user->set_role('eventadmin_volunteer');
    } else {
        $user->add_role('eventadmin_volunteer');
    }
    if (eventadmin_registration_mode() === 'approval') {
        eventadmin_mark_pending_approval((int) $user->ID);
    }
}

/**
 * Marks a volunteer as awaiting approval. The organizers are emailed once the person has
 * confirmed their email address (used their login link or logged in) — accounts that never
 * do are deleted by the daily cleanup, so nobody has to review those.
 */
function eventadmin_mark_pending_approval(int $user_id): void
{
    update_user_meta($user_id, 'eventadmin_pending_approval', time());
    if (get_user_meta($user_id, 'eventadmin_verified', true)) {
        eventadmin_send_approval_request($user_id);
    }
}

/**
 * Where approval requests go: Settings → General → Registration → "Send approval requests
 * to", falling back to the site's admin email.
 */
function eventadmin_get_approval_email(): array
{
    $emails = eventadmin_parse_email_list((string) get_option('eventadmin_approval_email', ''));
    return $emails ?: [(string) get_option('admin_email')];
}

/**
 * Splits a comma-separated list of email addresses and keeps only the valid ones.
 *
 * @return string[]
 */
function eventadmin_parse_email_list(string $value): array
{
    $emails = array_map('sanitize_email', array_map('trim', explode(',', $value)));
    return array_values(array_unique(array_filter($emails, 'is_email')));
}

/**
 * Sanitizes the "Send approval requests to" setting: comma-separated valid addresses.
 */
function eventadmin_sanitize_email_list($value): string
{
    return implode(', ', eventadmin_parse_email_list(is_string($value) ? $value : ''));
}

/**
 * Emails the organizers that a volunteer is waiting for approval (once per volunteer).
 */
function eventadmin_send_approval_request(int $user_id): void
{
    $user = get_userdata($user_id);
    if (!$user || !eventadmin_volunteer_is_pending($user_id) || get_user_meta($user_id, 'eventadmin_approval_requested', true)) {
        return;
    }
    update_user_meta($user_id, 'eventadmin_approval_requested', time());

    $name  = trim($user->first_name . ' ' . $user->last_name) ?: $user->user_login;
    $phone = (string) get_user_meta($user_id, 'eventadmin_phone', true);
    $url   = admin_url('edit.php?post_type=eventadmin_shift&page=eventadmin-volunteers&pending=1');
    $body  = sprintf(
        /* translators: %1$s = site name, %2$s = volunteer name, %3$s = email, %4$s = phone */
        __('A new volunteer registered at %1$s and is waiting for your approval:<br><br>Name: %2$s<br>Email: %3$s<br>Phone: %4$s<br><br>They can only see and sign up for shifts once you approve them.', 'eventadmin-volunteer-management'),
        esc_html(get_bloginfo('name')),
        esc_html($name),
        esc_html($user->user_email),
        esc_html($phone !== '' ? $phone : '—')
    ) . '<br><br><a href="' . esc_url($url) . '">' . esc_html__('Review on the Volunteers page', 'eventadmin-volunteer-management') . '</a>';

    eventadmin_send_HTML_e_mail(
        eventadmin_get_approval_email(),
        /* translators: %s = volunteer name */
        sprintf(__('New volunteer waiting for approval: %s', 'eventadmin-volunteer-management'), $name),
        $body
    );
}

/**
 * Builds a customizable volunteer email (Settings → Communication → Registration): the
 * saved subject/text or the translated default, with {first}, {last}, {site} and {link}
 * replaced. The login link is appended when the text leaves out {link}, so the volunteer
 * always gets a way to log in.
 *
 * @param array{subject: string, text: string} $defaults
 * @return array{subject: string, body: string}
 */
function eventadmin_build_volunteer_email(string $key, array $defaults, WP_User $user, string $login_url): array
{
    $subject = (string) get_option('eventadmin_email_subject_' . $key, '') ?: $defaults['subject'];
    $text    = (string) get_option('eventadmin_email_text_' . $key, '') ?: $defaults['text'];
    if (strpos($text, '{link}') === false) {
        $text .= "\n\n{link}";
    }
    $site = get_bloginfo('name');
    return [
        'subject' => strtr($subject, ['{first}' => $user->first_name, '{last}' => $user->last_name, '{site}' => $site, '{link}' => '']),
        'body'    => wpautop(strtr($text, [
            '{first}' => esc_html($user->first_name),
            '{last}'  => esc_html($user->last_name),
            '{site}'  => esc_html($site),
            '{link}'  => eventadmin_login_link_html($login_url),
        ])),
    ];
}

/**
 * Defaults of the email sent right after someone registers on the volunteer page.
 *
 * @return array{subject: string, text: string}
 */
function eventadmin_welcome_email_defaults(): array
{
    return [
        'subject' => __('Your login', 'eventadmin-volunteer-management'),
        'text'    => __("Hello {first},\n\nThank you for registering at {site}.\n\nHere is your login link:\n{link}", 'eventadmin-volunteer-management'),
    ];
}

/**
 * Defaults of the "here is your login link" email (new link requested, invitation, "Send
 * login link" on the Volunteers page).
 *
 * @return array{subject: string, text: string}
 */
function eventadmin_login_email_defaults(): array
{
    return [
        'subject' => __('Your login', 'eventadmin-volunteer-management'),
        'text'    => __("Hello {first},\n\nYour login link:\n{link}", 'eventadmin-volunteer-management'),
    ];
}

/**
 * Default subject and text of the "you have been approved" email (Settings → Communication →
 * Registration overrides them). Placeholders: {first}, {last}, {site}, {link}.
 *
 * @return array{subject: string, text: string}
 */
function eventadmin_approved_email_defaults(): array
{
    return [
        'subject' => __('You can now sign up for shifts', 'eventadmin-volunteer-management'),
        'text'    => __("Hello {first},\n\nYour registration at {site} has been approved. You can now sign up for shifts.\n\nHere is your login link:\n{link}", 'eventadmin-volunteer-management'),
    ];
}

/**
 * Approves a waiting volunteer and emails them a login link.
 */
function eventadmin_approve_volunteer(int $user_id): bool
{
    $user = get_userdata($user_id);
    if (!$user || !eventadmin_volunteer_is_pending($user_id)) {
        return false;
    }
    delete_user_meta($user_id, 'eventadmin_pending_approval');
    delete_user_meta($user_id, 'eventadmin_approval_requested');

    if (eventadmin_user_can_receive_email($user_id)) {
        $page      = (string) get_user_meta($user_id, 'eventadmin_registered_from', true);
        $login_url = eventadmin_create_login_url($user_id, $page ?: home_url('/'), EVENTADMIN_INVITE_LINK_LIFETIME);
        $mail      = eventadmin_build_volunteer_email('approved', eventadmin_approved_email_defaults(), $user, $login_url);
        eventadmin_send_HTML_e_mail($user->user_email, $mail['subject'], $mail['body']);
    }
    return true;
}

/**
 * "N volunteers are waiting for your approval" notice on the WordPress Dashboard and the
 * Manager page, for everyone who can approve them (the Volunteers page has its own notice).
 */
function eventadmin_pending_approval_admin_notice(): void
{
    if (!current_user_can('eventadmin_manage_volunteers')) {
        return;
    }
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    $page   = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    if (!($screen && $screen->id === 'dashboard') && $page !== 'eventadmin-shift-manager') {
        return;
    }
    $pending = eventadmin_count_pending_volunteers();
    if ($pending < 1) {
        return;
    }
    $url = admin_url('edit.php?post_type=eventadmin_shift&page=eventadmin-volunteers&pending=1');
    echo '<div class="notice notice-warning eventadmin-pending-approval-notice"><p>'
        . esc_html(sprintf(
            /* translators: %d = number of volunteers waiting for approval */
            _n('%d volunteer is waiting for your approval.', '%d volunteers are waiting for your approval.', $pending, 'eventadmin-volunteer-management'),
            $pending
        ))
        . ' <a href="' . esc_url($url) . '" class="button button-primary" style="margin-left:8px">' . esc_html__('Review on the Volunteers page', 'eventadmin-volunteer-management') . '</a>'
        . '</p></div>';
}

add_action('admin_notices', 'eventadmin_pending_approval_admin_notice');

/**
 * Number of volunteers waiting for approval (for the menu bubble and the Volunteers page).
 */
function eventadmin_count_pending_volunteers(): int
{
    return count(get_users([
        'role'       => 'eventadmin_volunteer',
        'fields'     => 'ID',
        'meta_query' => [['key' => 'eventadmin_pending_approval', 'compare' => 'EXISTS']],
    ]));
}

/**
 * Why the current (logged-in) user sees no shifts, for the cockpit and shift selector
 * (escaped text; see eventadmin_volunteer_access_notice() for the boxed version).
 */
function eventadmin_volunteer_access_message(): string
{
    if (is_user_logged_in() && eventadmin_volunteer_is_pending(get_current_user_id())) {
        return esc_html__('Thank you for registering! The organizers are checking your registration. We will email you as soon as you can sign up for shifts.', 'eventadmin-volunteer-management');
    }
    return esc_html__('Your account is not set up as a volunteer yet. Please contact the organizers.', 'eventadmin-volunteer-management');
}

/**
 * eventadmin_volunteer_access_message() in the same info box as the volunteer page's notices.
 */
function eventadmin_volunteer_access_notice(): string
{
    return '<div class="eventadmin-form-wrapper"><div class="eventadmin-info">' . eventadmin_volunteer_access_message() . '</div></div>';
}

/**
 * Whether the current user may see and sign up for shifts. Never while waiting for approval.
 * Otherwise any logged-in account while registration is open (unchanged behaviour); while
 * approval is required or registration is closed, only volunteers (role
 * eventadmin_volunteer) and people who manage shifts or volunteers. (Before 3.15.1, approval
 * mode let any logged-in account without the role book on a page with [eventadmin_cockpit]
 * or [eventadmin_shiftselector] — e.g. someone whose volunteer role an organizer had removed.
 * They now have to go through the volunteer page again, which marks them as awaiting approval.)
 */
function eventadmin_current_user_may_volunteer(): bool
{
    return is_user_logged_in() && eventadmin_user_may_volunteer(get_current_user_id());
}

/**
 * The same for any account, e.g. for a calendar app that isn't logged in.
 */
function eventadmin_user_may_volunteer(int $user_id): bool
{
    $user = get_userdata($user_id);
    // Waiting for approval: no shifts, whatever the registration mode is now.
    if (!$user || eventadmin_volunteer_is_pending($user_id)) {
        return false;
    }

    return eventadmin_registration_mode() === 'open'
        || in_array('eventadmin_volunteer', (array) $user->roles, true)
        || user_can($user, 'eventadmin_manage_shifts')
        || user_can($user, 'eventadmin_manage_volunteers');
}

function eventadmin_main_shortcode($atts = []): string
{

    if (is_user_logged_in()) {
        $user = wp_get_current_user();
        if (in_array('eventadmin_volunteer', $user->roles)) {
            // Show cockpit instead of registration
            return do_shortcode('[eventadmin_cockpit' . eventadmin_department_shortcode_passthrough($atts) . ']');
        }
    }

    return do_shortcode('[eventadmin_register]');

}

function eventadmin_registration_form_shortcode($atts = []): bool|string
{

    if (is_user_logged_in()) {
        $user = wp_get_current_user();
        if (in_array('eventadmin_volunteer', $user->roles)) {
            // Show cockpit instead of registration form
            return do_shortcode('[eventadmin_cockpit' . eventadmin_department_shortcode_passthrough($atts) . ']');
        }
    }

    // Generate one-time token
    $token = wp_generate_password(16, false);
    $nonce = wp_create_nonce('eventadmin_register_' . $token);

    // Set cookie
    setcookie('eventadmin_register_token', $token, time() + 3600, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
    setcookie('eventadmin_register_nonce', $nonce, time() + 3600, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);

    // Save transient for server-side (optional for extra security)
    set_transient('eventadmin_token_' . $token, $nonce, HOUR_IN_SECONDS);

    eventadmin_enqueue_captcha_script();

    $tabs_js_path = plugin_dir_path(__FILE__) . '../assets/js/registration-tabs.js';
    wp_enqueue_script(
        'eventadmin-registration-tabs',
        plugin_dir_url(__FILE__) . '../assets/js/registration-tabs.js',
        [],
        file_exists($tabs_js_path) ? filemtime($tabs_js_path) : null,
        true
    );

    $registration_nonce_valid = isset($_GET['registration'], $_GET['eventadmin_register_nonce'])
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['eventadmin_register_nonce'])), 'eventadmin_register_action');
    $registration_success = $registration_nonce_valid && $_GET['registration'] === 'success';
    $registration_exists   = $registration_nonce_valid && $_GET['registration'] === 'exists';
    $link_requested        = $registration_nonce_valid && $_GET['registration'] === 'link_requested';
    // These only switch which view / notice is shown, so they need no nonce. "expired" is set
    // by eventadmin_magic_login_check() for an expired or already-used login link; the login
    // errors by eventadmin_handle_password_login().
    $login_link_expired    = isset($_GET['eventadmin_login']) && $_GET['eventadmin_login'] === 'expired';
    $login_error           = isset($_GET['eventadmin_login_error']) ? sanitize_key(wp_unslash($_GET['eventadmin_login_error'])) : '';
    $show_login_view       = $login_link_expired || $login_error !== ''
        || (isset($_GET['eventadmin_view']) && $_GET['eventadmin_view'] === 'login');
    $login_email           = eventadmin_recall_login_email();
    $password_enabled      = eventadmin_password_login_enabled();
    $self_registration     = eventadmin_self_registration_enabled();
    if (!$self_registration) {
        $show_login_view = true;
    }
    $signup_url            = remove_query_arg(['eventadmin_view', 'eventadmin_login', 'eventadmin_login_error', 'eventadmin_login_ref', 'registration', 'eventadmin_register_nonce']);
    $login_url             = add_query_arg('eventadmin_view', 'login', $signup_url);

    // Logged in, but not a volunteer, while only organizers add volunteers: nothing to log
    // in to or sign up for here.
    if (is_user_logged_in() && !$self_registration) {
        return eventadmin_volunteer_access_notice();
    }

    ob_start(); ?>
    <div class="eventadmin-form-wrapper">
        <?php if ($registration_success) : ?>
            <div class="eventadmin-success">
                <?php if (eventadmin_registration_mode() === 'approval') : ?>
                    <?php esc_html_e('Thank you for your registration. Please confirm your email address with the login link we are sending you. The organizers will then check your registration and email you once you can sign up for shifts.', 'eventadmin-volunteer-management'); ?>
                <?php else : ?>
                    <?php esc_html_e('Thank you for your registration. You will receive an email with your login link shortly.', 'eventadmin-volunteer-management'); ?>
                <?php endif; ?>
            </div>
        <?php elseif ($registration_exists) : ?>
            <div class="eventadmin-info">
                <?php esc_html_e('This email is already registered. We have resent your login link.', 'eventadmin-volunteer-management'); ?>
            </div>
        <?php elseif ($link_requested) : ?>
            <div class="eventadmin-info">
                <?php if ($login_email !== '') : ?>
                    <?php echo wp_kses(sprintf(
                    /* translators: %s = the email address the visitor entered */
                        __('If %s is registered, we have sent a login link to it.', 'eventadmin-volunteer-management'),
                        '<strong>' . esc_html($login_email) . '</strong>'
                    ), ['strong' => []]); ?>
                <?php else : ?>
                    <?php esc_html_e('If this email address is registered, we have sent you a new login link.', 'eventadmin-volunteer-management'); ?>
                <?php endif; ?>
                <br>
                <?php esc_html_e('Nothing there after a few minutes? Check your spam folder or try again with a different address.', 'eventadmin-volunteer-management'); ?>
                <br>
                <a href="<?php echo esc_url($login_url); ?>"><?php esc_html_e('Use a different email address', 'eventadmin-volunteer-management'); ?></a>
            </div>
        <?php else : ?>
            <?php
            if (shortcode_exists('nextend_social_login')) {
                echo do_shortcode('[nextend_social_login]');
                echo '<hr />';
            }
            ?>
            <?php // Both views are rendered; the tabs switch between them in the browser without a
            // reload (assets/js/registration-tabs.js). They stay real links, so without
            // JavaScript — and for server-chosen views like a login error or an expired link —
            // the ?eventadmin_view=login URL still decides which one is shown. ?>
            <?php if ($self_registration) : ?>
            <nav class="eventadmin-view-tabs">
                <a href="<?php echo esc_url($signup_url); ?>" data-eventadmin-view-tab="signup"<?php echo $show_login_view ? '' : ' class="is-active" aria-current="page"'; ?>><?php esc_html_e('I\'m new', 'eventadmin-volunteer-management'); ?></a>
                <a href="<?php echo esc_url($login_url); ?>" data-eventadmin-view-tab="login"<?php echo $show_login_view ? ' class="is-active" aria-current="page"' : ''; ?>><?php esc_html_e('I already have an account', 'eventadmin-volunteer-management'); ?></a>
            </nav>
            <?php endif; ?>
            <div class="eventadmin-view" data-eventadmin-view="login"<?php echo $show_login_view ? '' : ' hidden'; ?>>
                <?php if ($login_link_expired) : ?>
                    <div class="eventadmin-info">
                        <?php esc_html_e('This login link has expired or was already used. Enter your email address and we will send you a new one.', 'eventadmin-volunteer-management'); ?>
                    </div>
                <?php elseif ($login_error === 'invalid') : ?>
                    <div class="eventadmin-error">
                        <?php esc_html_e('Email or password is incorrect. If you usually log in with a link, we can email you one.', 'eventadmin-volunteer-management'); ?>
                    </div>
                <?php elseif ($login_error === 'email') : ?>
                    <div class="eventadmin-error">
                        <?php esc_html_e('Please enter a valid email address.', 'eventadmin-volunteer-management'); ?>
                    </div>
                <?php elseif ($login_error === 'locked') : ?>
                    <div class="eventadmin-error">
                        <?php esc_html_e('Too many failed attempts. Please wait 15 minutes, or log in with a link sent by email.', 'eventadmin-volunteer-management'); ?>
                    </div>
                <?php endif; ?>
                <?php if (!$self_registration) : ?>
                    <p class="eventadmin-field-hint"><?php esc_html_e('New volunteers are added by the organizers. Once you have been added, enter your email address to receive your login link.', 'eventadmin-volunteer-management'); ?></p>
                <?php endif; ?>
                <form method="post" class="eventadmin-form">
                    <?php wp_nonce_field('eventadmin_request_login_link', 'eventadmin_request_link_nonce'); ?>
                    <label><?php esc_html_e('E-Mail', 'eventadmin-volunteer-management'); ?>
                        <input type="email" name="eventadmin_email" autocomplete="email" value="<?php echo esc_attr($login_email); ?>" required/>
                    </label>
                    <?php if ($password_enabled) : ?>
                        <label><?php esc_html_e('Password', 'eventadmin-volunteer-management'); ?>
                            <input type="password" name="eventadmin_password" autocomplete="current-password" required/>
                        </label>
                    <?php endif; ?>
                    <input type="hidden" name="eventadmin_redirect_to" value="<?php echo esc_url(get_permalink()); ?>"/>
                    <?php eventadmin_render_captcha_widget('-login'); ?>
                    <input type="hidden" name="eventadmin_hp" value="">
                    <?php if ($password_enabled) : ?>
                        <button type="submit" name="eventadmin_login_action" value="password"><?php esc_html_e('Log in', 'eventadmin-volunteer-management'); ?></button>
                        <p class="eventadmin-login-alt">
                            <?php esc_html_e('Forgot your password, or don\'t have one?', 'eventadmin-volunteer-management'); ?>
                            <?php // formnovalidate skips the required password, so the email is checked here.
                            // Clearing the password makes "send a link" unambiguous even when the
                            // submit goes through form.submit() (reCAPTCHA v3), which drops the button's value. ?>
                            <button type="submit" name="eventadmin_login_action" value="link" class="eventadmin-link-button" formnovalidate
                                    onclick="if (!this.form.eventadmin_email.reportValidity()) { return false; } this.form.eventadmin_password.value='';"><?php esc_html_e('Email me a login link', 'eventadmin-volunteer-management'); ?></button>
                        </p>
                    <?php else : ?>
                        <button type="submit" name="eventadmin_login_action" value="link"><?php esc_html_e('Email me a login link', 'eventadmin-volunteer-management'); ?></button>
                    <?php endif; ?>
                </form>
                <?php echo eventadmin_passkey_login_button_html($signup_url); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside ?>
            </div>
            <?php if ($self_registration) : ?>
            <div class="eventadmin-view" data-eventadmin-view="signup"<?php echo $show_login_view ? ' hidden' : ''; ?>>
            <p class="eventadmin-field-hint"><?php esc_html_e('Register, then check your email for a login link. No password needed. All fields are required.', 'eventadmin-volunteer-management'); ?></p>
            <form method="post" class="eventadmin-form">
                <?php wp_nonce_field('eventadmin_register_action', 'eventadmin_register_nonce'); ?>
                <label><?php esc_html_e('First name', 'eventadmin-volunteer-management'); ?>
                    <input type="text" name="eventadmin_firstname" autocomplete="given-name" required/>
                </label>
                <label><?php esc_html_e('Last name', 'eventadmin-volunteer-management'); ?>
                    <input type="text" name="eventadmin_lastname" autocomplete="family-name" required/>
                </label>
                <label><?php esc_html_e('Phone number', 'eventadmin-volunteer-management'); ?>
                    <input type="tel" name="eventadmin_phone" autocomplete="tel" required/>
                    <span class="eventadmin-field-hint"><?php esc_html_e('So we can reach you about last-minute changes.', 'eventadmin-volunteer-management'); ?></span>
                </label>
                <label><?php esc_html_e('E-Mail', 'eventadmin-volunteer-management'); ?>
                    <input type="email" name="eventadmin_email" autocomplete="email" required/>
                </label>
                <input type="hidden" name="eventadmin_redirect_to" value="<?php echo esc_url(get_permalink()); ?>"/>
                <?php eventadmin_render_captcha_widget('-signup'); ?>
                <input type="hidden" name="eventadmin_hp" value="">
                <input type="submit" name="eventadmin_register_submit" value="<?php esc_attr_e('Register and email me a login link', 'eventadmin-volunteer-management'); ?>"/>
            </form>
            </div>
            <?php endif; ?>
            <?php // Honeypot: bots that don't run JavaScript leave this empty (checked in
            // eventadmin_handle_registration() / eventadmin_handle_login_link_request()). ?>
            <script>document.querySelectorAll('.eventadmin-form input[name="eventadmin_hp"]').forEach(function (el) { el.value = '1'; });</script>
        <?php endif; ?>
        <?php echo eventadmin_credit_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts ?>
    </div>
    <?php
    return ob_get_clean();
}

add_shortcode('eventadmin', 'eventadmin_main_shortcode');
add_shortcode('eventadmin_register', 'eventadmin_registration_form_shortcode');

/**
 * Whether the current request carries the short-lived cookies the registration form sets
 * when it is shown — i.e. whether this browser came through the volunteer page. Clears
 * them once used so they can't apply to a later, unrelated login.
 *
 * @return bool
 */
function eventadmin_consume_registration_cookie(): bool
{
    $token = isset($_COOKIE['eventadmin_register_token']) ? sanitize_text_field(wp_unslash($_COOKIE['eventadmin_register_token'])) : '';
    $nonce = isset($_COOKIE['eventadmin_register_nonce']) ? sanitize_text_field(wp_unslash($_COOKIE['eventadmin_register_nonce'])) : '';

    if (!$token || !$nonce || !wp_verify_nonce($nonce, 'eventadmin_register_' . $token)) {
        return false;
    }

    delete_transient('eventadmin_token_' . $token);
    setcookie('eventadmin_register_token', '', time() - 3600, COOKIEPATH, COOKIE_DOMAIN);
    setcookie('eventadmin_register_nonce', '', time() - 3600, COOKIEPATH, COOKIE_DOMAIN);
    unset($_COOKIE['eventadmin_register_token'], $_COOKIE['eventadmin_register_nonce']);

    return true;
}

/**
 * Social login (Nextend Social Login) started from the volunteer page: a brand-new account
 * becomes a volunteer, exactly like one created by the registration form.
 *
 * Only Nextend's own hooks are used, never the generic wp_login: volunteers sign in on the
 * page we provide for them, while anyone logging in through wp-login.php / wp-admin is
 * usually not a volunteer and must never have their role changed. (Before 3.7.4 this ran
 * on wp_login and replaced the role of e.g. an Editor or Shift Manager who had viewed the
 * volunteer page and then logged in normally within the hour.)
 *
 * Runs before Nextend triggers WordPress's new-user notification, so the "suppress
 * WordPress password email" setting already sees the volunteer role.
 *
 * @param int $user_id
 * @return void
 */
function eventadmin_nsl_register_new_user(int $user_id): void
{
    if (!eventadmin_consume_registration_cookie()) {
        return;
    }

    $user = get_userdata($user_id);
    if (!$user) {
        return;
    }

    // The account was created a moment ago and only holds WordPress's default role
    // (normally Subscriber), so that is replaced. Anything else is only ever added to.
    eventadmin_grant_self_service_volunteer_role($user, true);
}

add_action('nsl_register_new_user', 'eventadmin_nsl_register_new_user', 10, 1);

/**
 * Social login of an existing account started from the volunteer page: that person asked
 * to volunteer, so add the volunteer role — never replacing roles they already have (same
 * as the magic link does for existing accounts, see eventadmin_magic_login_check()).
 *
 * @param int $user_id
 * @return void
 */
function eventadmin_nsl_login(int $user_id): void
{
    $user = get_userdata($user_id);
    if (!$user || in_array('eventadmin_volunteer', (array) $user->roles, true)) {
        return;
    }

    if (eventadmin_consume_registration_cookie()) {
        eventadmin_grant_self_service_volunteer_role($user);
    }
}

add_action('nsl_login', 'eventadmin_nsl_login', 10, 1);

// Needed for is_plugin_active:
if (!function_exists('is_plugin_active')) {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
}

/**
 * Handles the registration process for volunteers.
 *
 * @throws \Random\RandomException
 */
function eventadmin_handle_registration(): void
{
    // 1. Only run on form submit
    if (empty($_POST['eventadmin_register_nonce'])) {
        return;
    }

    // 2. Check nonce
    if (
        empty($_POST['eventadmin_register_nonce']) ||
        !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['eventadmin_register_nonce'])), 'eventadmin_register_action')
    ) {
        wp_die(esc_html__('Invalid form submission.', 'eventadmin-volunteer-management'));
    }

    // Self-registration switched off: the form isn't shown, so refuse a direct POST too.
    if (!eventadmin_self_registration_enabled()) {
        wp_die(esc_html__('New volunteers are added by the organizers. Please contact them.', 'eventadmin-volunteer-management'));
    }

    // 3. JS-based bot check — JS sets this to '1' on page load; bots that skip JS submit empty
    if (($_POST['eventadmin_hp'] ?? '') !== '1') {
        return;
    }

    // 4. CAPTCHA verification
    if (!eventadmin_verify_captcha_response()) {
        $attempted_email = isset($_POST['eventadmin_email']) ? sanitize_email(wp_unslash($_POST['eventadmin_email'])) : '';
        $captcha_provider = get_option('eventadmin_captcha_provider', 'none');
        $token_field      = match ($captcha_provider) {
            'hcaptcha'     => 'h-captcha-response',
            'cf_turnstile' => 'cf-turnstile-response',
            default        => 'g-recaptcha-response',
        };
        $captcha_token    = sanitize_text_field(wp_unslash($_POST[$token_field] ?? ''));
        $reason           = empty($captcha_token) ? 'captcha_token_missing' : 'captcha_score_failed';
        eventadmin_log_blocked_registration($attempted_email, $reason);
        wp_die(esc_html__('CAPTCHA verification failed. Please try again.', 'eventadmin-volunteer-management'));
    }

    // 5. Check fields
    $email = isset($_POST['eventadmin_email']) ? eventadmin_normalize_email(sanitize_email(wp_unslash($_POST['eventadmin_email']))) : '';
    $first = isset($_POST['eventadmin_firstname']) ? sanitize_text_field(wp_unslash($_POST['eventadmin_firstname'])) : '';
    $last = isset($_POST['eventadmin_lastname']) ? sanitize_text_field(wp_unslash($_POST['eventadmin_lastname'])) : '';
    $phone = isset($_POST['eventadmin_phone']) ? sanitize_text_field(wp_unslash($_POST['eventadmin_phone'])) : '';

    // 6. Email validation
    if (!is_email($email)) {
        wp_die(esc_html__('Please enter a valid email address.', 'eventadmin-volunteer-management'));
    }

    // 7. Check required fields (optional)
    if (empty($first) || empty($last) || empty($phone)) {
        wp_die(esc_html__('Please fill in all required fields.', 'eventadmin-volunteer-management'));
    }

    // 8. Check if email already exists, if so, send new magic link
    $referer_url = isset($_POST['eventadmin_redirect_to']) ? esc_url_raw(wp_unslash($_POST['eventadmin_redirect_to'])) : site_url();
    if (email_exists($email)) {
        $existing_user = get_user_by('email', $email);

        eventadmin_send_login_link((int) $existing_user->ID, $referer_url);

        wp_safe_redirect(add_query_arg([
            'registration' => 'exists',
            'eventadmin_register_nonce' => wp_create_nonce('eventadmin_register_action')
        ], wp_get_referer()));
        exit;
    }

    // 9. Create user
    $userdata = [
        'user_login' => $email,
        'user_email' => $email,
        'user_pass' => wp_generate_password(), // Passwordless registration
        'first_name' => $first,
        'last_name' => $last,
        'role' => 'eventadmin_volunteer', // Role for volunteers
    ];

    // wp_insert_user() never sends WordPress's "set your password" email itself, so nothing
    // needs suppressing here — volunteers registering through this form only ever get
    // their login link.
    $user_id = wp_insert_user($userdata);

    if (is_wp_error($user_id)) {
        wp_die(esc_html__('Registration error. Please try again later.', 'eventadmin-volunteer-management'));
    }

    // 10. Save additional metadata
    update_user_meta($user_id, 'eventadmin_phone', $phone);
    // The page they registered on: the approval email's login link leads back there.
    update_user_meta($user_id, 'eventadmin_registered_from', $referer_url);
    if (eventadmin_registration_mode() === 'approval') {
        eventadmin_mark_pending_approval((int) $user_id);
    }

    // 11. Generate login link
    $login_url = eventadmin_create_login_url($user_id, $referer_url);

    // 12. Send email to new user (customizable under Settings → Communication → Registration)
    $mail = eventadmin_build_volunteer_email('welcome', eventadmin_welcome_email_defaults(), get_userdata((int) $user_id), $login_url);
    eventadmin_send_HTML_e_mail(
        $email,
        $mail['subject'],
        $mail['body'] . (eventadmin_registration_mode() === 'approval'
            ? '<p>' . esc_html__('Please use this link to confirm your email address. The organizers will then check your registration and email you once you can sign up for shifts.', 'eventadmin-volunteer-management') . '</p>'
            : eventadmin_password_tip_html((int) $user_id))
    );

    // 13. Redirect with success
    wp_safe_redirect(add_query_arg([
        'registration' => 'success',
        'eventadmin_register_nonce' => wp_create_nonce('eventadmin_register_action')
    ], wp_get_referer()));
    exit;
}


/**
 * Creates a magic login URL for a user.
 * This URL can be used to log in without a password.
 *
 * @param WP_Error|int $user_id
 * @param string $referer_url Optional. The URL to redirect to after login.
 * @param int    $lifetime    Seconds the link stays valid: a day for links the volunteer asked
 *                            for themselves, EVENTADMIN_INVITE_LINK_LIFETIME for links an
 *                            organizer sends (invitations are often opened days later).
 * @return string
 * @throws \Random\RandomException
 */
function eventadmin_create_login_url(WP_Error|int $user_id, string $referer_url, int $lifetime = DAY_IN_SECONDS): string
{
    // Generate magic login token (replaces any earlier one, so only the newest link works)
    $token = bin2hex(random_bytes(16));
    update_user_meta($user_id, 'magic_login_token', $token);
    update_user_meta($user_id, 'magic_login_expire', time() + max(HOUR_IN_SECONDS, $lifetime));

    // No WordPress nonce here: a nonce is bound to the session of whoever triggered the
    // email (a logged-out visitor, or an admin), so it failed as soon as the recipient's
    // session differed and the link was silently ignored. The 128-bit single-use token
    // is the actual secret.
    return add_query_arg([
        'magic_login' => $token,
        'uid' => $user_id,
        'redirect_to' => $referer_url ?: get_permalink()
    ], home_url('/'));
}

/**
 * Renders a login URL as a clickable link for HTML emails. Some mail clients don't
 * auto-link a bare URL, which left volunteers copy-pasting it.
 *
 * @param string $login_url
 * @return string
 */
function eventadmin_login_link_html(string $login_url): string
{
    return '<a href="' . esc_url($login_url) . '">' . esc_html($login_url) . '</a>';
}

/**
 * Emails a volunteer a fresh single-use login link — the same "Your login" email the
 * registration form sends when an address is already registered. Used there and by the
 * "Send login link" actions on the Volunteers screen, so a manager can invite someone they
 * added themselves without that person having to go through the registration form first.
 *
 * @param int    $user_id
 * @param string $redirect_to Where the link lands after logging in; defaults to the page
 *                            carrying the plugin's shortcode (or the home page if none).
 * @param int    $lifetime    Seconds the link stays valid (see eventadmin_create_login_url()).
 * @return bool Whether the email was handed to wp_mail() successfully.
 */
function eventadmin_send_login_link(int $user_id, string $redirect_to = '', int $lifetime = DAY_IN_SECONDS): bool
{
    $user = get_userdata($user_id);
    if (!$user || !eventadmin_user_can_receive_email($user_id)) {
        return false;
    }

    if ($redirect_to === '') {
        $page_id     = eventadmin_get_getting_started_public_page_id();
        $redirect_to = $page_id ? (string) get_permalink($page_id) : home_url('/');
    }

    $login_url = eventadmin_create_login_url($user_id, $redirect_to, $lifetime);

    $mail = eventadmin_build_volunteer_email('login', eventadmin_login_email_defaults(), $user, $login_url);
    return eventadmin_send_HTML_e_mail($user->user_email, $mail['subject'], $mail['body'] . eventadmin_password_tip_html($user_id));
}

add_action('init', 'eventadmin_handle_registration');

/**
 * Remembers the address typed into the login form across the redirect, so the page can name
 * it in the confirmation and refill the field after a failed login. Only a random reference
 * goes into the URL: an address there would end up in browser history and server logs.
 *
 * @param string $email
 * @return string Reference for the eventadmin_login_ref query argument.
 */
function eventadmin_remember_login_email(string $email): string
{
    $ref = strtolower(wp_generate_password(20, false));
    set_transient('eventadmin_login_ref_' . $ref, $email, 15 * MINUTE_IN_SECONDS);

    return $ref;
}

/**
 * The address behind the current request's eventadmin_login_ref. It is what the visitor typed,
 * not a sign that it is registered.
 *
 * @return string Empty when there is none or it has expired.
 */
function eventadmin_recall_login_email(): string
{
    $ref = isset($_GET['eventadmin_login_ref']) ? sanitize_key(wp_unslash($_GET['eventadmin_login_ref'])) : '';

    return $ref !== '' ? (string) get_transient('eventadmin_login_ref_' . $ref) : '';
}

/**
 * Handles the "I already have an account" form on the volunteer page (also shown after an
 * expired or already-used login link): emails a new login link, so a returning volunteer
 * doesn't have to fill in the whole registration form again — or, if password login is
 * enabled and they chose "Log in", hands over to eventadmin_handle_password_login(). Same bot
 * protection as the registration form; one link email per address per minute; and always the
 * same answer, so it can't be used to find out who is registered.
 */
function eventadmin_handle_login_link_request(): void
{
    if (empty($_POST['eventadmin_request_link_nonce'])) {
        return;
    }

    if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['eventadmin_request_link_nonce'])), 'eventadmin_request_login_link')) {
        wp_die(esc_html__('Invalid form submission.', 'eventadmin-volunteer-management'));
    }

    // JS-based bot check, same as the registration form
    if (($_POST['eventadmin_hp'] ?? '') !== '1') {
        return;
    }

    $email = isset($_POST['eventadmin_email']) ? eventadmin_normalize_email(sanitize_email(wp_unslash($_POST['eventadmin_email']))) : '';

    if (!eventadmin_verify_captcha_response()) {
        eventadmin_log_blocked_registration($email, 'login_link_request_captcha_failed');
        wp_die(esc_html__('CAPTCHA verification failed. Please try again.', 'eventadmin-volunteer-management'));
    }

    $redirect_to = isset($_POST['eventadmin_redirect_to']) ? esc_url_raw(wp_unslash($_POST['eventadmin_redirect_to'])) : home_url('/');
    if (!str_starts_with($redirect_to, home_url())) {
        $redirect_to = home_url('/');
    }

    // Without an address nothing can be sent, so don't claim that a link is on its way.
    if (!is_email($email)) {
        wp_safe_redirect(add_query_arg([
            'eventadmin_view'        => 'login',
            'eventadmin_login_error' => 'email',
        ], remove_query_arg(['eventadmin_login', 'eventadmin_login_ref'], $redirect_to)));
        exit;
    }

    // "Log in" with a password (only when that's enabled); anything else sends a login link.
    // Passwords are taken verbatim — sanitizing would change what the user typed.
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    $password = isset($_POST['eventadmin_password']) ? (string) wp_unslash($_POST['eventadmin_password']) : '';
    $action   = isset($_POST['eventadmin_login_action']) ? sanitize_key(wp_unslash($_POST['eventadmin_login_action'])) : '';
    if ($action === '') {
        $action = $password !== '' ? 'password' : 'link';
    }
    if ($action === 'password' && eventadmin_password_login_enabled()) {
        eventadmin_handle_password_login($email, $password, $redirect_to);
    }

    $user = get_user_by('email', $email);
    if ($user) {
        eventadmin_remember_forgotten_password((int) $user->ID);
        $throttle_key = 'eventadmin_link_request_' . md5(strtolower($email));
        if (!get_transient($throttle_key)) {
            set_transient($throttle_key, 1, MINUTE_IN_SECONDS);
            eventadmin_send_login_link((int) $user->ID, $redirect_to);
        }
    }

    wp_safe_redirect(add_query_arg([
        'registration'              => 'link_requested',
        'eventadmin_login_ref'      => eventadmin_remember_login_email($email),
        'eventadmin_register_nonce' => wp_create_nonce('eventadmin_register_action'),
    ], remove_query_arg(['eventadmin_login', 'eventadmin_view', 'eventadmin_login_error'], $redirect_to)));
    exit;
}

add_action('init', 'eventadmin_handle_login_link_request');

/**
 * Whether WordPress's own "set your password" email should be withheld from this user:
 * volunteers log in with a login link, so (if the setting is on) they don't need one.
 *
 * That email is never sent by this plugin's registration form; it only comes from accounts
 * created elsewhere — social login (Nextend triggers WordPress's new-user notification) or
 * Users → Add New with "Send the new user an email" ticked. Social sign-ups from the volunteer
 * page already hold the volunteer role by then (see eventadmin_nsl_register_new_user()).
 *
 * @param WP_User $user
 * @return bool
 */
function eventadmin_should_suppress_password_email(WP_User $user): bool
{
    return in_array('eventadmin_volunteer', (array) $user->roles, true)
        && (bool) get_option('eventadmin_suppress_wp_password_email', 1);
}

/**
 * WordPress 6.1+: cancels the user's copy of the new-user notification outright.
 *
 * @param bool    $send
 * @param WP_User $user
 * @return bool
 */
function eventadmin_send_new_user_notification_to_user(bool $send, WP_User $user): bool
{
    return eventadmin_should_suppress_password_email($user) ? false : $send;
}

add_filter('wp_send_new_user_notification_to_user', 'eventadmin_send_new_user_notification_to_user', 10, 2);

/**
 * Fallback for WordPress before 6.1, which has no filter to cancel the email: blank its
 * recipient instead. On 6.1+ this never runs for a suppressed user, because
 * eventadmin_send_new_user_notification_to_user() already stopped the email.
 *
 * @param array   $email The email data.
 * @param WP_User $user  The user object.
 * @return array Modified email data.
 */
function eventadmin_wp_new_user_notification_email(array $email, WP_User $user): array
{
    if (eventadmin_should_suppress_password_email($user)) {
        return [
            'to' => '',
            'subject' => '',
            'message' => '',
            'headers' => '',
        ];
    }

    return $email;
}

add_filter('wp_new_user_notification_email', 'eventadmin_wp_new_user_notification_email', 10, 3);
