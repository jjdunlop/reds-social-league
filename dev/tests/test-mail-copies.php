<?php
/**
 * Copies to a member's extra addresses (0.28.0, club request, 7 Dec 2026). The club look's
 * headers (RSL_Mail::club_headers(), reached through ReflectionMethod) carry
 * RSL_Mail::COPIES_HEADER for a player or captain and never for the league contacts (in any case,
 * as Name <address>, several of them, the site admin fallback), nor when send_now() is told no
 * copies; a player with a contact still asks. With the Club Manager's copies (2.0.5,
 * TeamOversight_Email_Copies) it also checks the whole way: a league email to a throwaway account
 * with an extra address makes one copy to that address alone, without the header; the league
 * contact's mail, the Emails screen's Send me a test and the plain path make none.
 *
 *   wp eval-file dev/tests/test-mail-copies.php
 *
 * Nothing is really sent (the dev mail stop, and pre_wp_mail answered true after it). Cleans up.
 */

if (!defined('WP_CLI') || !WP_CLI || (wp_get_environment_type() === 'production' && !getenv('RSL_DEV'))) {
    exit("Local copy only: run with wp eval-file, with RSL_DEV=1 set (docker exec -e RSL_DEV=1 ...).\n");
}
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once dirname(__DIR__) . '/lib-mail-stop.php';

$suffix = time();
$hold = rsl_dev_hold_mail($suffix);
$fails = 0;
// No rsl_dev_park_mail(): nothing here is queued (send_now() and the test send go straight away).
$check = function ($label, $ok, $detail = '') use (&$fails) {
    if (!$ok) { $fails++; }
    echo ($ok ? "OK: $label\n" : "FAIL: $label" . ($detail !== '' ? " — $detail" : '') . "\n");
};
$player = "rslcopy-player-$suffix@example.test";
$parent = "rslcopy-parent-$suffix@example.test";
$contact = "rslcopy-contact-$suffix@example.test";
$contact2 = "rslcopy-contact2-$suffix@example.test";
// Set before the try, so the cleanup can always run.
$users = array();
$saved_settings = get_option(RSL_Payments::SETTINGS_OPTION, '__unset__');
$was_user = get_current_user_id();
$captured = array();
$capture = function ($return, $atts) use (&$captured) { $captured[] = $atts; return $return; };
$ok = function () { return true; }; // after the hold's false at 999: sent, and nothing leaves
$header_list = function ($atts) {
    $h = $atts ? $atts['headers'] : array();
    return array_values(array_filter(array_map('trim', is_array($h) ? $h : preg_split("/\r\n|\n/", (string) $h)), 'strlen'));
};
$has_copies = function (array $headers) {
    foreach ($headers as $h) {
        if (stripos(trim((string) $h), 'X-MURVC-Copies:') === 0) {
            return true;
        }
    }
    return false;
};
// Captured messages to one address: its To list is exactly that address.
$to_only = function ($address) use (&$captured) {
    $out = array();
    foreach ($captured as $atts) {
        $to = array_values(array_filter(array_map(function ($a) { return strtolower(trim((string) $a)); }, is_array($atts['to']) ? $atts['to'] : explode(',', (string) $atts['to'])), 'strlen'));
        if ($to === array(strtolower($address))) {
            $out[] = $atts;
        }
    }
    return $out;
};
try {
    // 1. The headers (no Club Manager copies needed).
    $method = new ReflectionMethod('RSL_Mail', 'club_headers');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    $headers = function ($to, $copies = true) use ($method) {
        return (array) $method->invoke(null, $to, $copies);
    };
    $check('the header is the one the Club Manager reads', RSL_Mail::COPIES_HEADER === 'X-MURVC-Copies: member');

    RSL_Payments::save_settings(array('contact_emails' => $contact));
    $h = $headers($player);
    $check('a player: the copies header, once', count(array_keys($h, RSL_Mail::COPIES_HEADER, true)) === 1, implode(' | ', $h));
    $check('...and the Reply-To the league contact as before', in_array('Reply-To: ' . $contact, $h, true), implode(' | ', $h));
    $check('a player in an array: the copies header', in_array(RSL_Mail::COPIES_HEADER, $headers(array($player)), true));
    $check('the league contact: no copies header', !$has_copies($headers($contact)), implode(' | ', $headers($contact)));
    $check('...in capitals or as Name <address>: still none', !$has_copies($headers(strtoupper($contact))) && !$has_copies($headers('League <' . $contact . '>')));
    $check('a player and a contact together: the header (not every recipient is a contact)', in_array(RSL_Mail::COPIES_HEADER, $headers(array($player, $contact)), true));
    $no = $headers($player, false);
    $check('a player with no copies asked for: no header, the rest unchanged', !$has_copies($no) && array_values(array_diff($h, array(RSL_Mail::COPIES_HEADER))) === $no, implode(' | ', $no));

    RSL_Payments::save_settings(array('contact_emails' => $contact . ', ' . $contact2));
    $check('two contacts: none for both, one each, or as a string with a comma', !$has_copies($headers(array($contact, $contact2))) && !$has_copies($headers($contact2))
        && !$has_copies($headers($contact . ', ' . $contact2)));

    RSL_Payments::save_settings(array('contact_emails' => ''));
    $admin_email = (string) get_option('admin_email');
    $check('no contacts saved: the site admin (the fallback) gets none, a player still does', is_email($admin_email) && !$has_copies($headers($admin_email))
        && in_array(RSL_Mail::COPIES_HEADER, $headers($player), true), $admin_email);
    RSL_Payments::save_settings(array('contact_emails' => $contact));

    $copies_class = class_exists('TeamOversight_Email_Copies') && method_exists('TeamOversight_Email_Copies', 'wants_copies');
    if ($copies_class) {
        $check('the Club Manager reads it: wants copies for a player, not for the contact', TeamOversight_Email_Copies::wants_copies($headers($player))
            && !TeamOversight_Email_Copies::wants_copies($headers($contact)) && !TeamOversight_Email_Copies::wants_copies($headers($player, false)));
    }

    // 2. The plain path asks for nothing.
    add_filter('pre_wp_mail', $capture, 5, 2);
    add_filter('pre_wp_mail', $ok, 1000);
    add_filter('rsl_mail_club_look', '__return_false');
    $captured = array();
    RSL_Mail::send_now($player, 'Plain ' . $suffix, "Hi Alex,\n\nPlain.\n");
    remove_filter('rsl_mail_club_look', '__return_false');
    $plain = $to_only($player);
    $check('the plain path: no copies header', count($captured) === 1 && $plain && !$has_copies($header_list($plain[0])));

    // 3. The whole way, with the Club Manager's copies.
    if (!$copies_class || !RSL_Mail::club_look_available()) {
        echo "SKIP: the copies themselves (needs the Club Manager 2.0.5 or later)\n";
    } else {
        $uid = wp_insert_user(array('user_login' => "rslcopy-player-$suffix", 'user_email' => $player, 'user_pass' => wp_generate_password(), 'display_name' => "Copytest Player $suffix", 'first_name' => 'Copytest', 'role' => 'subscriber'));
        if (is_wp_error($uid)) {
            throw new Exception("Couldn't make the test account: " . $uid->get_error_message());
        }
        $users[] = $uid;
        update_user_meta($uid, 'notify_email_1', $parent);
        $check('the account lists the extra address', in_array($parent, (array) TeamOversight_Email_Copies::addresses($uid), true));

        $captured = array();
        RSL_Mail::send_now($player, 'Copied ' . $suffix, "Hi Copytest,\n\nYour team plays at 7.\n\nYour league page:\nhttps://example.test/league/\n");
        $main = $to_only($player);
        $copy = $to_only($parent);
        $check('a league email to the player: the email, and one copy to the extra address alone', count($main) === 1 && count($copy) === 1 && count($captured) === 2,
            count($captured) . ' sent');
        $copy_headers = $copy ? $header_list($copy[0]) : array();
        $check('...the copy has the same subject, no copies header, no Cc or Bcc', $copy && $copy[0]['subject'] === 'Copied ' . $suffix && !$has_copies($copy_headers)
            && !array_filter($copy_headers, function ($x) { return stripos($x, 'Cc:') === 0 || stripos($x, 'Bcc:') === 0; }), implode(' | ', $copy_headers));
        $check('...nor does the player\'s own email carry the header', $main && !$has_copies($header_list($main[0])));

        $captured = array();
        wp_set_current_user($uid);
        $test = RSL_Admin_Emails::send_test('fx_game');
        wp_set_current_user($was_user);
        $check('Send me a test: to the signed-in account only, never copied', $test['type'] === 'success' && count($to_only($player)) >= 1 && !$to_only($parent),
            $test['message'] . ' / ' . count($captured) . ' sent');

        RSL_Payments::save_settings(array('contact_emails' => $player));
        $captured = array();
        RSL_Mail::send_now($player, 'As contact ' . $suffix, "A note for the league.\n");
        $check('mail to a league contact: never copied, even when the contact\'s account lists an extra address', count($to_only($player)) === 1 && !$to_only($parent));
        RSL_Payments::save_settings(array('contact_emails' => $contact));

        add_filter('rsl_mail_club_look', '__return_false');
        $captured = array();
        RSL_Mail::send_now($player, 'Plain copied ' . $suffix, "Hi Copytest,\n\nPlain.\n");
        remove_filter('rsl_mail_club_look', '__return_false');
        $check('the plain path: no copy', count($to_only($player)) === 1 && !$to_only($parent));
    }
} catch (Throwable $thrown) {
    $fails++;
    echo 'FAIL: threw ' . get_class($thrown) . ': ' . $thrown->getMessage() . "\n";
} finally {
    remove_filter('pre_wp_mail', $capture, 5);
    remove_filter('pre_wp_mail', $ok, 1000);
    remove_filter('rsl_mail_club_look', '__return_false');
    wp_set_current_user($was_user);
    if ($saved_settings === '__unset__') {
        delete_option(RSL_Payments::SETTINGS_OPTION);
    } else {
        update_option(RSL_Payments::SETTINGS_OPTION, $saved_settings);
    }
    rsl_dev_delete_users($users);
    rsl_dev_release_mail($hold);
}
echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
