<?php
/**
 * EventAdmin Volunteer Management - Optional passkey login for volunteers
 *
 * Off by default (Settings → General → "Login without email"). Lets a returning volunteer log in with
 * fingerprint, face or their device's screen lock instead of waiting for an email. Like the
 * password (includes/password-login.php) it is something a volunteer may add once logged in:
 * the email address stays required and the login link always works, so losing a device never
 * locks anyone out and there is no recovery flow.
 *
 * Rules:
 * - Only accounts that are nothing but volunteers (eventadmin_user_is_only_volunteer()).
 *   Someone who becomes a manager later can no longer use their passkey.
 * - Only on the volunteer page, never via wp-login.php; never assigns or changes roles.
 * - The device must verify the person (biometrics or PIN), not just their presence.
 *
 * Storage: one user meta entry per passkey, eventadmin_passkey_{sha256 of the credential ID},
 * so a login finds its owner by meta key. The random eventadmin_passkey_handle identifies the
 * account towards the device (no email address or user ID). Only public keys are stored.
 *
 * The WebAuthn checks themselves are done by the bundled library in includes/lib/passkeys.
 *
 * @package EventAdminVolunteerManagement
 * @namespace EventAdmin\VolunteerManagement
 */

use EventAdmin\VolunteerManagement\Passkeys\WebAuthn;

if (!defined('ABSPATH')) {
    exit; // Prevent direct access
}

const EVENTADMIN_PASSKEY_META_PREFIX = 'eventadmin_passkey_';
const EVENTADMIN_PASSKEY_COOKIE      = 'eventadmin_passkey_ref';
const EVENTADMIN_PASSKEY_TIMEOUT     = 5 * MINUTE_IN_SECONDS;
const EVENTADMIN_MAX_PASSKEYS        = 10;

/**
 * The domain passkeys are bound to. Passkeys stop working when the site moves to another one.
 */
function eventadmin_passkey_domain(): string
{
    return strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
}

/**
 * Whether this site can offer passkeys at all: browsers require HTTPS and a domain name.
 */
function eventadmin_passkeys_supported(): bool
{
    $domain = eventadmin_passkey_domain();
    $secure = wp_parse_url(home_url(), PHP_URL_SCHEME) === 'https' || $domain === 'localhost';

    return $secure
        && $domain !== ''
        && !filter_var(trim($domain, '[]'), FILTER_VALIDATE_IP)
        && function_exists('openssl_verify');
}

/**
 * Whether volunteers may set up a passkey and log in with it.
 */
function eventadmin_passkeys_enabled(): bool
{
    return get_option('eventadmin_allow_passkeys', 0) && eventadmin_passkeys_supported();
}

/**
 * Whether this account may have and use a passkey.
 */
function eventadmin_user_may_use_passkeys(int $user_id): bool
{
    $user = $user_id ? get_userdata($user_id) : false;

    return $user && eventadmin_passkeys_enabled() && eventadmin_user_is_only_volunteer($user);
}

/**
 * The volunteer's passkeys for the site's current domain, newest first.
 *
 * @return array<string, array> Keyed by meta key.
 */
function eventadmin_get_passkeys(int $user_id): array
{
    $passkeys = [];
    foreach ((array) get_user_meta($user_id) as $key => $values) {
        if (!preg_match('/^' . EVENTADMIN_PASSKEY_META_PREFIX . '[0-9a-f]{64}$/', (string) $key)) {
            continue;
        }
        $passkey = maybe_unserialize($values[0]);
        if (is_array($passkey) && ($passkey['domain'] ?? '') === eventadmin_passkey_domain()) {
            $passkeys[$key] = $passkey;
        }
    }
    uasort($passkeys, static fn($a, $b) => (int) $b['created'] <=> (int) $a['created']);

    return $passkeys;
}

function eventadmin_passkey_webauthn(): WebAuthn
{
    require_once plugin_dir_path(__FILE__) . 'lib/passkeys/WebAuthn.php';

    return new WebAuthn(wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES), eventadmin_passkey_domain(), true);
}

function eventadmin_base64url_encode(string $data): string
{
    // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WebAuthn's own encoding.
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function eventadmin_base64url_decode(string $data): string
{
    // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- WebAuthn's own encoding.
    return (string) base64_decode(strtr($data, '-_', '+/'), true);
}

/**
 * The signature part of a challenge. Signing instead of storing means that opening the login
 * page (or a bot calling the endpoint) writes nothing to the database.
 */
function eventadmin_passkey_challenge_signature(string $payload, string $purpose, string $ref): string
{
    return hash_hmac('sha256', $payload . '|' . $purpose . '|' . $ref . '|' . get_current_user_id(), wp_salt('nonce'), true);
}

/**
 * A new challenge, valid for a few minutes and only in the browser that asked for it (cookie),
 * so nobody can log someone else's browser in to their own account.
 *
 * @param string $purpose 'login' or 'register'
 * @return string Binary.
 */
function eventadmin_create_passkey_challenge(string $purpose): string
{
    $ref = bin2hex(random_bytes(16));
    setcookie(EVENTADMIN_PASSKEY_COOKIE, $ref, [
        'expires'  => time() + EVENTADMIN_PASSKEY_TIMEOUT,
        'path'     => '/',
        'secure'   => is_ssl(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    $payload = pack('J', time() + EVENTADMIN_PASSKEY_TIMEOUT) . random_bytes(16);

    return $payload . eventadmin_passkey_challenge_signature($payload, $purpose, $ref);
}

/**
 * Takes the challenge out of the browser's answer and checks that it is ours, still valid and
 * not used before.
 *
 * @throws RuntimeException
 */
function eventadmin_verify_passkey_challenge(string $client_data, string $purpose): string
{
    $data      = json_decode($client_data, true);
    $challenge = is_array($data) && is_string($data['challenge'] ?? null) ? eventadmin_base64url_decode($data['challenge']) : '';
    $ref       = isset($_COOKIE[EVENTADMIN_PASSKEY_COOKIE]) ? sanitize_text_field(wp_unslash($_COOKIE[EVENTADMIN_PASSKEY_COOKIE])) : '';

    if (strlen($challenge) !== 56 || $ref === '') {
        throw new RuntimeException('challenge missing');
    }

    $payload = substr($challenge, 0, 24);
    if (!hash_equals(eventadmin_passkey_challenge_signature($payload, $purpose, $ref), substr($challenge, 24))) {
        throw new RuntimeException('challenge not ours');
    }
    if (unpack('J', $payload)[1] < time()) {
        throw new RuntimeException('challenge expired');
    }

    // The library also accepts subdomains of the domain; only the site itself is expected here.
    $home   = wp_parse_url(home_url());
    $origin = $home['scheme'] . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '');
    if (!is_string($data['origin'] ?? null) || strcasecmp($data['origin'], $origin) !== 0) {
        throw new RuntimeException('unexpected origin');
    }

    $used_key = 'eventadmin_passkey_used_' . md5($challenge);
    if (get_transient($used_key)) {
        throw new RuntimeException('challenge already used');
    }
    set_transient($used_key, 1, EVENTADMIN_PASSKEY_TIMEOUT);

    return $challenge;
}

/**
 * A base64url value from the request, decoded. Real values are well below the size limit.
 */
function eventadmin_passkey_post_value(string $name): string
{
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the callers
    $value = isset($_POST[$name]) && is_string($_POST[$name]) ? sanitize_text_field(wp_unslash($_POST[$name])) : '';

    return strlen($value) <= 8192 ? eventadmin_base64url_decode($value) : '';
}

/**
 * A recognisable name for the device in the profile list.
 */
function eventadmin_passkey_device_name(): string
{
    $agent = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
    foreach (['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Macintosh' => 'Mac', 'Windows' => 'Windows', 'CrOS' => 'Chromebook', 'Linux' => 'Linux'] as $needle => $name) {
        if (str_contains($agent, $needle)) {
            return $name;
        }
    }

    return '';
}

/**
 * Ends the request unless it comes from a logged-in volunteer who may use passkeys.
 */
function eventadmin_require_passkey_user(): int
{
    if (!check_ajax_referer('eventadmin_passkeys', 'nonce', false)) {
        wp_send_json_error(['message' => __('Security check failed. Please reload the page and try again.', 'eventadmin-volunteer-management')]);
    }

    $user_id = get_current_user_id();
    if (!eventadmin_user_may_use_passkeys($user_id) || !eventadmin_current_user_may_volunteer()) {
        wp_send_json_error(['message' => __('This isn\'t available for your account.', 'eventadmin-volunteer-management')]);
    }

    return $user_id;
}

/**
 * AJAX: what the browser needs to create a passkey.
 */
function eventadmin_ajax_passkey_register_options(): void
{
    $user_id  = eventadmin_require_passkey_user();
    $user     = get_userdata($user_id);
    $passkeys = eventadmin_get_passkeys($user_id);

    if (count($passkeys) >= EVENTADMIN_MAX_PASSKEYS) {
        wp_send_json_error(['message' => __('You have reached the maximum number of passkeys. Please remove one first.', 'eventadmin-volunteer-management')]);
    }

    $handle = (string) get_user_meta($user_id, 'eventadmin_passkey_handle', true);
    if ($handle === '') {
        $handle = bin2hex(random_bytes(32));
        update_user_meta($user_id, 'eventadmin_passkey_handle', $handle);
    }

    try {
        $args = eventadmin_passkey_webauthn()->getCreateArgs(
            (string) hex2bin($handle),
            $user->user_email,
            $user->display_name,
            120,
            true,
            true,
            null,
            array_map(static fn($passkey) => eventadmin_base64url_decode($passkey['id']), array_values($passkeys))
        )->publicKey;
    } catch (Throwable $e) {
        wp_send_json_error(['message' => __('That didn\'t work. You can still log in with a link sent by email.', 'eventadmin-volunteer-management')]);
    }

    unset($args->extensions);
    $args->challenge = eventadmin_base64url_encode(eventadmin_create_passkey_challenge('register'));
    wp_send_json_success($args);
}

add_action('wp_ajax_eventadmin_passkey_register_options', 'eventadmin_ajax_passkey_register_options');

/**
 * AJAX: checks and stores a new passkey.
 */
function eventadmin_ajax_passkey_register(): void
{
    $user_id = eventadmin_require_passkey_user();

    // Malformed data can also raise plain PHP errors inside the parser, hence Throwable.
    try {
        $client_data = eventadmin_passkey_post_value('clientData');
        $challenge   = eventadmin_verify_passkey_challenge($client_data, 'register');
        $result      = eventadmin_passkey_webauthn()->processCreate($client_data, eventadmin_passkey_post_value('attestation'), $challenge, true);
        $meta_key    = EVENTADMIN_PASSKEY_META_PREFIX . hash('sha256', $result->credentialId);

        if (eventadmin_find_passkey_owner($meta_key)) {
            throw new RuntimeException('passkey already registered');
        }
        if (!openssl_pkey_get_public($result->credentialPublicKey)) {
            throw new RuntimeException('unusable public key');
        }
    } catch (Throwable $e) {
        wp_send_json_error(['message' => __('That didn\'t work. You can still log in with a link sent by email.', 'eventadmin-volunteer-management')]);
    }

    add_user_meta($user_id, $meta_key, [
        'id'        => eventadmin_base64url_encode($result->credentialId),
        'key'       => $result->credentialPublicKey,
        'counter'   => (int) $result->signatureCounter,
        'domain'    => eventadmin_passkey_domain(),
        'device'    => eventadmin_passkey_device_name(),
        'created'   => time(),
        'last_used' => 0,
    ], true);

    wp_send_json_success(['list' => eventadmin_passkey_list_html($user_id), 'passkey' => $meta_key]);
}

add_action('wp_ajax_eventadmin_passkey_register', 'eventadmin_ajax_passkey_register');

/**
 * AJAX: removes one of the volunteer's own passkeys.
 */
function eventadmin_ajax_passkey_remove(): void
{
    $user_id = eventadmin_require_passkey_user();
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above
    $key = isset($_POST['passkey']) ? sanitize_key(wp_unslash($_POST['passkey'])) : '';

    // Only keys from the volunteer's own list, never another meta key.
    if (isset(eventadmin_get_passkeys($user_id)[$key])) {
        delete_user_meta($user_id, $key);
    }

    wp_send_json_success(['list' => eventadmin_passkey_list_html($user_id)]);
}

add_action('wp_ajax_eventadmin_passkey_remove', 'eventadmin_ajax_passkey_remove');

/**
 * The account a passkey belongs to (0 = unknown passkey).
 */
function eventadmin_find_passkey_owner(string $meta_key): int
{
    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- meta_key is indexed
    $ids = get_users(['meta_key' => $meta_key, 'fields' => 'ID', 'number' => 1]);

    return $ids ? (int) $ids[0] : 0;
}

/**
 * AJAX: what the browser needs to log in with a passkey. The same answer for everyone, so it
 * says nothing about who is registered. No nonce on both login requests: for logged-out
 * visitors it is no secret, and it would break a login page that was left open for a day. The
 * signed challenge and its cookie protect the login instead.
 */
function eventadmin_ajax_passkey_login_options(): void
{
    if (!eventadmin_passkeys_enabled()) {
        wp_send_json_error(['message' => eventadmin_passkey_login_failed_message()]);
    }

    try {
        $args = eventadmin_passkey_webauthn()->getGetArgs([], 120, true, true, true, true, true, true)->publicKey;
    } catch (Throwable $e) {
        wp_send_json_error(['message' => eventadmin_passkey_login_failed_message()]);
    }

    $args->challenge = eventadmin_base64url_encode(eventadmin_create_passkey_challenge('login'));
    wp_send_json_success($args);
}

add_action('wp_ajax_eventadmin_passkey_login_options', 'eventadmin_ajax_passkey_login_options');
add_action('wp_ajax_nopriv_eventadmin_passkey_login_options', 'eventadmin_ajax_passkey_login_options');

function eventadmin_passkey_login_failed_message(): string
{
    return __('That didn\'t work. Please use the login link by email instead.', 'eventadmin-volunteer-management');
}

/**
 * AJAX: checks the passkey and logs its owner in, the same way as a login link does.
 */
function eventadmin_ajax_passkey_login(): void
{
    try {
        if (!eventadmin_passkeys_enabled()) {
            throw new RuntimeException('passkeys are off');
        }

        $client_data = eventadmin_passkey_post_value('clientData');
        $challenge   = eventadmin_verify_passkey_challenge($client_data, 'login');
        $meta_key    = EVENTADMIN_PASSKEY_META_PREFIX . hash('sha256', eventadmin_passkey_post_value('id'));
        $user_id     = eventadmin_find_passkey_owner($meta_key);
        $passkey     = $user_id ? (eventadmin_get_passkeys($user_id)[$meta_key] ?? null) : null;

        if (!$passkey || !eventadmin_user_may_use_passkeys($user_id)) {
            throw new RuntimeException('unknown passkey');
        }
        if (!hash_equals((string) get_user_meta($user_id, 'eventadmin_passkey_handle', true), bin2hex(eventadmin_passkey_post_value('userHandle')))) {
            throw new RuntimeException('passkey belongs to another account');
        }

        $webauthn = eventadmin_passkey_webauthn();
        $webauthn->processGet(
            $client_data,
            eventadmin_passkey_post_value('authenticator'),
            eventadmin_passkey_post_value('signature'),
            $passkey['key'],
            $challenge,
            (int) $passkey['counter'],
            true
        );
    } catch (Throwable $e) {
        wp_send_json_error(['message' => eventadmin_passkey_login_failed_message()]);
    }

    $passkey['counter']   = (int) $webauthn->getSignatureCounter();
    $passkey['last_used'] = time();
    update_user_meta($user_id, $meta_key, $passkey);

    wp_set_current_user($user_id);
    wp_set_auth_cookie($user_id, true);
    eventadmin_mark_user_verified($user_id);

    wp_send_json_success(['passkey' => $meta_key]);
}

add_action('wp_ajax_eventadmin_passkey_login', 'eventadmin_ajax_passkey_login');
add_action('wp_ajax_nopriv_eventadmin_passkey_login', 'eventadmin_ajax_passkey_login');

/**
 * Loads the script behind the passkey buttons. They start hidden; the script shows them in
 * browsers that support passkeys.
 */
function eventadmin_enqueue_passkey_script(): void
{
    $js_path = plugin_dir_path(__FILE__) . '../assets/js/passkeys.js';
    if (wp_script_is('eventadmin-passkeys')) {
        return;
    }

    wp_enqueue_script(
        'eventadmin-passkeys',
        plugin_dir_url(__FILE__) . '../assets/js/passkeys.js',
        [],
        file_exists($js_path) ? filemtime($js_path) : null,
        true
    );
    wp_localize_script('eventadmin-passkeys', 'EVENTADMIN_PASSKEYS', [
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce'    => is_user_logged_in() ? wp_create_nonce('eventadmin_passkeys') : '',
        'i18n'     => [
            'login_failed'     => eventadmin_passkey_login_failed_message(),
            'login_cancelled'  => __('You are not logged in yet. First time on this device? Log in the usual way, then open "Profile" and choose "Set up on this device".', 'eventadmin-volunteer-management'),
            'create_failed'    => __('That didn\'t work. You can still log in with a link sent by email.', 'eventadmin-volunteer-management'),
            'create_cancelled' => __('Nothing was set up. You can do this any time in your profile.', 'eventadmin-volunteer-management'),
            'exists'           => __('This device is already set up.', 'eventadmin-volunteer-management'),
            'this_device'      => __('this device', 'eventadmin-volunteer-management'),
            'created'          => __('Done! Next time you can log in here with your fingerprint, face or screen lock.', 'eventadmin-volunteer-management'),
            'removed'          => __('Removed. You can also delete the passkey in your device\'s password settings.', 'eventadmin-volunteer-management'),
        ],
    ]);
}

/**
 * The passkey login on the login form: a plain link below the form, because most visitors
 * don't have a passkey. On a device that has used one here before, the script moves it to the
 * top as the main button.
 */
function eventadmin_passkey_login_button_html(string $redirect_to): string
{
    if (!eventadmin_passkeys_enabled()) {
        return '';
    }
    eventadmin_enqueue_passkey_script();

    ob_start(); ?>
    <div class="eventadmin-form eventadmin-passkey-login" data-eventadmin-passkey="login" data-redirect="<?php echo esc_url($redirect_to); ?>" hidden>
        <p class="eventadmin-passkey-intro"><?php esc_html_e('Already set up login without email?', 'eventadmin-volunteer-management'); ?></p>
        <button type="button" class="eventadmin-link-button" data-eventadmin-passkey-action="login"><?php esc_html_e('Log in with fingerprint, face or screen lock', 'eventadmin-volunteer-management'); ?></button>
        <p class="eventadmin-passkey-first-time"><?php esc_html_e('First time? Log in the usual way, then set it up in your profile.', 'eventadmin-volunteer-management'); ?></p>
        <p class="eventadmin-passkey-message" role="status" hidden></p>
        <p class="eventadmin-passkey-or"><span><?php esc_html_e('or', 'eventadmin-volunteer-management'); ?></span></p>
    </div>
    <?php
    return (string) ob_get_clean();
}

/**
 * Remembers that someone just logged in with an emailed link or their password: the one moment
 * when "faster next time" makes sense. Called by eventadmin_magic_login_check() and
 * eventadmin_handle_password_login().
 */
function eventadmin_offer_passkey_after_login(int $user_id): void
{
    if (eventadmin_user_may_use_passkeys($user_id) && eventadmin_get_passkeys($user_id) === []) {
        set_transient('eventadmin_passkey_offer_' . $user_id, 1, 10 * MINUTE_IN_SECONDS);
    }
}

/**
 * Whether this page view is the first one after such a login. Asking uses the offer up, so the
 * next page view has none; the answer stays the same within one request.
 */
function eventadmin_passkey_offered_now(): bool
{
    static $offered = null;
    if ($offered === null) {
        $key     = 'eventadmin_passkey_offer_' . get_current_user_id();
        $offered = (bool) get_transient($key);
        delete_transient($key);
    }
    return $offered;
}

/**
 * One quiet line at the top of the cockpit offering passkey login, only on the first page view
 * after logging in with an emailed link or a password. Afterwards it is in the profile. Shown by the script,
 * and only on devices with a fingerprint reader, face recognition or screen lock; it then
 * replaces the password banner.
 */
function eventadmin_render_passkey_prompt(): string
{
    $user_id = get_current_user_id();
    if (!eventadmin_user_may_use_passkeys($user_id) || !eventadmin_passkey_offered_now()) {
        return '';
    }
    eventadmin_enqueue_passkey_script();

    ob_start(); ?>
    <div class="eventadmin-passkey-hint" data-eventadmin-passkey="prompt" hidden>
        <div class="eventadmin-passkey-hint-line">
            <span><?php esc_html_e('Log in with fingerprint, face or screen lock next time?', 'eventadmin-volunteer-management'); ?></span>
            <button type="button" data-eventadmin-passkey-action="create"><?php esc_html_e('Set up', 'eventadmin-volunteer-management'); ?></button>
        </div>
        <p class="eventadmin-passkey-message" role="status" hidden></p>
    </div>
    <?php
    return (string) ob_get_clean();
}

/**
 * The volunteer's passkeys with a "Remove" button each (empty when there are none).
 */
function eventadmin_passkey_list_html(int $user_id): string
{
    $html = '';
    foreach (eventadmin_get_passkeys($user_id) as $key => $passkey) {
        $created = wp_date((string) get_option('date_format'), (int) $passkey['created']);
        $html   .= '<li><span><strong>' . esc_html($passkey['device'] !== '' ? $passkey['device'] : __('Device', 'eventadmin-volunteer-management')) . '</strong><br>'
            /* translators: %s = date */
            . esc_html(sprintf(__('Set up on %s', 'eventadmin-volunteer-management'), $created)) . '</span>'
            . '<button type="button" class="eventadmin-link-button" data-eventadmin-passkey-action="remove" data-passkey="' . esc_attr($key) . '">'
            . esc_html__('Remove', 'eventadmin-volunteer-management') . '</button></li>';
    }

    return $html;
}

/**
 * The passkey section below the profile form.
 */
function eventadmin_passkey_profile_html(): string
{
    $user_id = get_current_user_id();
    if (!eventadmin_user_may_use_passkeys($user_id) || !eventadmin_current_user_may_volunteer()) {
        return '';
    }
    eventadmin_enqueue_passkey_script();

    ob_start(); ?>
    <div class="eventadmin-form eventadmin-pref-group eventadmin-passkey-profile" data-eventadmin-passkey="profile" hidden>
        <h3 class="eventadmin-pref-heading"><?php esc_html_e('Log in without email', 'eventadmin-volunteer-management'); ?></h3>
        <p class="eventadmin-field-hint"><?php esc_html_e('Log in with your fingerprint, face or screen lock. Your device calls this a "passkey". We never see your fingerprint or face. Only set this up on your own device. The login link by email always keeps working.', 'eventadmin-volunteer-management'); ?></p>
        <ul class="eventadmin-passkey-list" aria-label="<?php esc_attr_e('Your devices', 'eventadmin-volunteer-management'); ?>"><?php echo eventadmin_passkey_list_html($user_id); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside ?></ul>
        <button type="button" class="eventadmin-button-secondary" data-eventadmin-passkey-action="create"><?php esc_html_e('Set up on this device', 'eventadmin-volunteer-management'); ?></button>
        <p class="eventadmin-passkey-message" role="status" hidden></p>
    </div>
    <?php
    return (string) ob_get_clean();
}
