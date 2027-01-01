<?php
/**
 * EventAdmin Volunteer Management - A volunteer's own shifts in their phone or computer calendar
 *
 * Every volunteer has a personal, secret address that calendar apps subscribe to (iCalendar
 * format). The app fetches it again regularly, so new, moved and cancelled shifts update by
 * themselves. It only contains that volunteer's own shifts: title, time and description, never
 * other volunteers' names.
 *
 * @package EventAdminVolunteerManagement
 * @namespace EventAdmin\VolunteerManagement
 */

if (!defined('ABSPATH')) {
    exit; // Prevent direct access
}

const EVENTADMIN_CALENDAR_PAST_DAYS = 90;

/**
 * The volunteer's calendar address. The secret part is created the first time it is shown.
 */
function eventadmin_calendar_feed_url(int $user_id): string
{
    $token = (string) get_user_meta($user_id, 'eventadmin_calendar_token', true);
    if ($token === '') {
        $token = bin2hex(random_bytes(16));
        update_user_meta($user_id, 'eventadmin_calendar_token', $token);
    }

    return add_query_arg('eventadmin_calendar', $user_id . '-' . $token, home_url('/'));
}

/**
 * Answers calendar apps. They can't log in, so the secret address is what authenticates; it
 * stops working when the account is deleted or no longer allowed to volunteer.
 */
function eventadmin_serve_calendar_feed(): void
{
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, protected by the secret token
    $value = isset($_GET['eventadmin_calendar']) && is_string($_GET['eventadmin_calendar']) ? sanitize_text_field(wp_unslash($_GET['eventadmin_calendar'])) : '';
    if ($value === '') {
        return;
    }

    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    nocache_headers();
    header('X-Robots-Tag: noindex');

    [$user_id, $token] = array_pad(explode('-', $value, 2), 2, '');
    $user_id = absint($user_id);
    $saved   = $user_id ? (string) get_user_meta($user_id, 'eventadmin_calendar_token', true) : '';

    if ($saved === '' || !hash_equals($saved, $token) || !eventadmin_user_may_volunteer($user_id)) {
        status_header(404);
        exit;
    }

    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: inline; filename="shifts.ics"');
    echo eventadmin_calendar_feed_content($user_id); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/calendar, escaped for that format
    exit;
}

add_action('init', 'eventadmin_serve_calendar_feed', 20);

/**
 * One line of the calendar file: text escaped and folded to 75 bytes, as the format requires.
 */
function eventadmin_calendar_line(string $name, string $text): string
{
    $text = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\\;', '\\,', '\\n', '\\n', '\\n'], trim($text));

    $line  = $name . ':' . $text;
    $lines = [];
    while (strlen($line) > 74) {
        $part    = mb_strcut($line, 0, 74, 'UTF-8');
        $lines[] = $part;
        $line    = ' ' . substr($line, strlen($part));
    }
    $lines[] = $line;

    return implode("\r\n", $lines) . "\r\n";
}

/**
 * Shift times are stored as the site's local time; calendars get them in UTC.
 */
function eventadmin_calendar_time(string $local): string
{
    try {
        return $local === '' ? '' : (new DateTimeImmutable($local, wp_timezone()))->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    } catch (Exception $e) {
        return '';
    }
}

/**
 * The calendar file with the volunteer's upcoming and recent shifts.
 */
function eventadmin_calendar_feed_content(int $user_id): string
{
    $host  = (string) wp_parse_url(home_url(), PHP_URL_HOST);
    $since = eventadmin_calendar_time(wp_date('Y-m-d H:i:s', time() - EVENTADMIN_CALENDAR_PAST_DAYS * DAY_IN_SECONDS));
    /* translators: %s = name of the website */
    $name  = sprintf(__('My shifts – %s', 'eventadmin-volunteer-management'), get_bloginfo('name'));

    $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//EventAdmin//Volunteer Management//EN\r\nCALSCALE:GREGORIAN\r\nMETHOD:PUBLISH\r\n"
        . eventadmin_calendar_line('X-WR-CALNAME', $name)
        . "REFRESH-INTERVAL;VALUE=DURATION:PT4H\r\nX-PUBLISHED-TTL:PT4H\r\n";

    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- meta_key is indexed
    $shifts = get_posts(['post_type' => 'eventadmin_shift', 'numberposts' => -1, 'meta_key' => 'assigned_user_' . $user_id]);
    usort($shifts, 'eventadmin_sort_shifts_by_start');

    foreach ($shifts as $shift) {
        $start = eventadmin_calendar_time((string) get_post_meta($shift->ID, 'shift_start', true));
        $end   = eventadmin_calendar_time((string) get_post_meta($shift->ID, 'shift_end', true));
        if ($start === '' || max($start, $end) < $since) {
            continue;
        }

        $ics .= "BEGIN:VEVENT\r\n"
            . 'UID:eventadmin-shift-' . $shift->ID . '@' . $host . "\r\n"
            . 'DTSTAMP:' . gmdate('Ymd\THis\Z') . "\r\n"
            . 'DTSTART:' . $start . "\r\n"
            . ($end > $start ? 'DTEND:' . $end . "\r\n" : '')
            . eventadmin_calendar_line('SUMMARY', $shift->post_title)
            . (trim($shift->post_content) !== '' ? eventadmin_calendar_line('DESCRIPTION', $shift->post_content) : '')
            . "END:VEVENT\r\n";
    }

    return $ics . "END:VCALENDAR\r\n";
}

/**
 * "Add to my calendar" below the volunteer's own shifts. Hidden while they have none.
 */
function eventadmin_calendar_feed_html(int $user_id, bool $visible): string
{
    $url    = eventadmin_calendar_feed_url($user_id);
    $webcal = (string) preg_replace('/^https?:/', 'webcal:', $url);

    ob_start(); ?>
    <details class="eventadmin-calendar-feed"<?php echo $visible ? '' : ' hidden'; ?>>
        <summary><?php esc_html_e('Add to my calendar', 'eventadmin-volunteer-management'); ?></summary>
        <p><?php esc_html_e('Your shifts appear in your own calendar. Changes follow by themselves, depending on the calendar app within a few hours or a day.', 'eventadmin-volunteer-management'); ?></p>
        <p class="eventadmin-calendar-links">
            <a href="<?php echo esc_url($webcal, ['webcal']); ?>"><?php esc_html_e('iPhone, iPad or Mac', 'eventadmin-volunteer-management'); ?></a>
            <a href="<?php echo esc_url('https://calendar.google.com/calendar/r?cid=' . rawurlencode($webcal)); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Google Calendar or Android (on a computer)', 'eventadmin-volunteer-management'); ?></a>
        </p>
        <label><?php esc_html_e('Other calendars: add this address as a calendar subscription', 'eventadmin-volunteer-management'); ?>
            <input type="text" readonly value="<?php echo esc_url($url); ?>" onfocus="this.select()">
        </label>
        <button type="button" class="eventadmin-calendar-copy"><?php esc_html_e('Copy address', 'eventadmin-volunteer-management'); ?></button>
        <details class="eventadmin-calendar-help">
            <summary><?php esc_html_e('How it works in different calendar apps', 'eventadmin-volunteer-management'); ?></summary>
            <ul>
                <li><?php esc_html_e('Mac: the button opens the calendar app your Mac uses by default, which may be a different one than Apple Calendar.', 'eventadmin-volunteer-management'); ?></li>
                <li><?php esc_html_e('Google and Android: add it once on a computer, with the Google account you use on your phone. If your shifts are missing on your phone, open the menu of the Google Calendar app and tick the new calendar.', 'eventadmin-volunteer-management'); ?></li>
                <li><?php esc_html_e('Outlook: open Outlook in your browser, go to the calendar, choose "Add calendar", then "Subscribe from web", and paste the address.', 'eventadmin-volunteer-management'); ?></li>
                <li><?php esc_html_e('Thunderbird: create a new calendar "On the Network", paste the address, leave the username empty and tick "This location doesn\'t require credentials".', 'eventadmin-volunteer-management'); ?></li>
            </ul>
            <p><?php esc_html_e('Your shifts are always a calendar of their own. They can\'t be added to an existing one, such as a family calendar.', 'eventadmin-volunteer-management'); ?></p>
        </details>
        <p class="eventadmin-calendar-note"><?php esc_html_e('This address is personal. Anyone who has it can see your shifts.', 'eventadmin-volunteer-management'); ?></p>
    </details>
    <?php
    return (string) ob_get_clean();
}
