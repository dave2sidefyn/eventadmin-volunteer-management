<?php
/** Focused, privacy-safe diagnostics for administrator-created volunteers. */
defined('ABSPATH') || exit;

/** Request-local context. Never store form values, exception messages or mail bodies. */
function &eventadmin_creation_diagnostic_context(): array
{
    static $context = [];
    return $context;
}

function eventadmin_creation_diagnostic_update(array $changes): void
{
    $context = &eventadmin_creation_diagnostic_context();
    $context = array_merge($context, $changes);
    $log = get_option('eventadmin_creation_diagnostics', []);
    $log = is_array($log) ? $log : [];
    $log = array_filter($log, static fn($entry) => ($entry['time'] ?? 0) >= time() - 30 * DAY_IN_SECONDS);
    $log[$context['reference']] = $context;
    update_option('eventadmin_creation_diagnostics', array_slice($log, -100, null, true), false);
}

function eventadmin_creation_diagnostic_start(): void
{
    $context = &eventadmin_creation_diagnostic_context();
    $context = [
        'reference' => wp_generate_uuid4(),
        'time' => time(),
        'version' => EVENTADMIN_VERSION,
        'stage' => 'validation',
        'status' => 'in_progress',
        'code' => '',
        'user_id' => 0,
    ];
    header('X-EventAdmin-Reference: ' . $context['reference']);
    eventadmin_creation_diagnostic_update([]);
    add_action('wp_mail_failed', static function () {
        // The WP_Error data includes recipients, message and headers; do not retain it.
        eventadmin_creation_diagnostic_update(['mail_error' => 'wp_mail_failed']);
    });
    // A pending entry also survives a timeout/termination that cannot run this callback.
    register_shutdown_function(static function () {
        $context = &eventadmin_creation_diagnostic_context();
        if ($context['status'] !== 'in_progress') {
            return;
        }
        $error = error_get_last();
        $fatal = $error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true);
        eventadmin_creation_diagnostic_update([
            'status' => 'failed',
            'code' => $fatal ? 'php_fatal_error' : 'request_interrupted',
        ]);
    });
}

/** Only known codes are shareable; third-party error text can contain personal data. */
function eventadmin_creation_diagnostic_code(string $code): string
{
    return in_array($code, ['existing_user_login', 'existing_user_email', 'invalid_username', 'invalid_email', 'empty_user_login', 'user_login_too_long', 'db_insert_error'], true)
        ? $code : 'account_creation_failed';
}

function eventadmin_creation_respond(bool $success, array $data, string $code = ''): void
{
    eventadmin_creation_diagnostic_update([
        'status' => $success ? (!empty($data['mail_failed']) ? 'warning' : 'completed') : 'failed',
        'code' => $code,
    ]);
    $data['diagnostic'] = eventadmin_creation_diagnostic_context();
    wp_send_json(['success' => $success, 'data' => $data]);
}

add_action('admin_menu', static function () {
    // Under Tools rather than the Shifts menu: a support page, not something organizers need day to day.
    add_management_page(__('EventAdmin Diagnostics', 'eventadmin-volunteer-management'), __('EventAdmin Diagnostics', 'eventadmin-volunteer-management'), 'manage_options', 'eventadmin-diagnostics', 'eventadmin_render_creation_diagnostics');
}, 100);

function eventadmin_render_creation_diagnostics(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    echo '<div class="wrap"><h1>' . esc_html__('EventAdmin Diagnostics', 'eventadmin-volunteer-management') . '</h1>';
    echo '<p>' . esc_html__('Recent volunteer creation requests, including completed requests. Stores up to 100 entries and shows the last 30 days; older entries are removed on the next request. An unfinished entry indicates an interrupted request; its stage is the last recorded step. Requests blocked before WordPress starts cannot appear here.', 'eventadmin-volunteer-management') . '</p>';
    $log = get_option('eventadmin_creation_diagnostics', []);
    $log = is_array($log) ? array_filter($log, static fn($entry) => ($entry['time'] ?? 0) >= time() - 30 * DAY_IN_SECONDS) : [];
    if (!$log) {
        echo '<p>' . esc_html__('No volunteer creation requests logged yet.', 'eventadmin-volunteer-management') . '</p>';
    }
    foreach (array_reverse($log) as $entry) {
        $entry['time'] = gmdate('Y-m-d\TH:i:s\Z', $entry['time']);
        echo '<pre style="white-space:pre-wrap;overflow-wrap:anywhere;background:#fff;padding:12px;">' . esc_html(wp_json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . '</pre>';
    }
    echo '</div>';
}
