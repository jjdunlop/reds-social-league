<?php
/**
 * Copies to a member's extra addresses (0.28.0, club request, 7 Dec 2026). The club look's
 * headers (RSL_Mail::club_headers(), reached through ReflectionMethod) carry
 * RSL_Mail::COPIES_HEADER for a player or captain and never for the league contacts (in any case,
 * as Name <address>, several of them, the site admin fallback), nor when send_now() is told no
 * copies; a player with a contact still asks. A failure reported for another address (a copy's)
 * never becomes the email's own error (note_failure()). The outbox keeps whether a row may be
 * copied (outbox.copies, schema 17): never for an email with another person's contact details
 * (club decision, 7 Dec 2026: the new player and new captain emails, both halves of the contact
 * swap, the placed player's email naming the captain), checked through the real senders;
 * copies_allowed() asks for copies only for one address that is still the given account's email.
 * With the Club Manager's copies (2.0.5, TeamOversight_Email_Copies) it also checks the whole way:
 * a league email queued to a throwaway account with an extra address and drained makes one copy
 * to that address alone, without the header; the emails with contact details, a row queued by
 * address alone and a row whose address is now another account's make none; send_logged() copies
 * only for its account's own address; a copy that fails after a good send leaves the row sent
 * with no error; the league contact's mail, the Emails screen's Send me a test and the plain path
 * make none.
 *
 *   wp eval-file dev/tests/test-mail-copies.php
 *
 * Nothing is really sent (the dev mail stop, and pre_wp_mail answered true after it). Other unsent
 * mail on the copy is set aside while it drains (stamped sent far in the future, then put back).
 * Cleans up.
 */

if (!defined('WP_CLI') || !WP_CLI || (wp_get_environment_type() === 'production' && !getenv('RSL_DEV'))) {
    exit("Local copy only: run with wp eval-file, with RSL_DEV=1 set (docker exec -e RSL_DEV=1 ...).\n");
}
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once dirname(__DIR__) . '/lib-mail-stop.php';
global $wpdb;

$suffix = time();
$hold = rsl_dev_hold_mail($suffix);
$fails = 0;
// No rsl_dev_park_mail(): every row this test queues is to an @example.test address and is drained
// here (parking would mark it failed); the release deletes them all.
$check = function ($label, $ok, $detail = '') use (&$fails) {
    if (!$ok) { $fails++; }
    echo ($ok ? "OK: $label\n" : "FAIL: $label" . ($detail !== '' ? " — $detail" : '') . "\n");
};
$table = RSL_Database::table('outbox');
$season = '2087-pre';
$player = "rslcopy-player-$suffix@example.test";
$parent = "rslcopy-parent-$suffix@example.test";
$cap_email = "rslcopy-captain-$suffix@example.test";
$parent2 = "rslcopy-parent2-$suffix@example.test";
$contact = "rslcopy-contact-$suffix@example.test";
$contact2 = "rslcopy-contact2-$suffix@example.test";
// Set before the try, so the cleanup can always run.
$users = array();
$teams = array();
$set_aside = '2999-01-01 00:00:00';
$others = array();
$saved_settings = get_option(RSL_Payments::SETTINGS_OPTION, '__unset__');
$was_user = get_current_user_id();
$captured = array();
$capture = function ($return, $atts) use (&$captured) { $captured[] = $atts; return $return; };
$ok = function () { return true; }; // after the hold's false at 999: sent, and nothing leaves
$stray = null;
$fail_copy = null;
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
$to_list = function ($to) {
    return array_values(array_filter(array_map(function ($a) { return strtolower(trim((string) $a)); }, is_array($to) ? $to : explode(',', (string) $to)), 'strlen'));
};
// Captured messages to one address: its To list is exactly that address.
$to_only = function ($address) use (&$captured, $to_list) {
    $out = array();
    foreach ($captured as $atts) {
        if ($to_list($atts['to']) === array(strtolower($address))) {
            $out[] = $atts;
        }
    }
    return $out;
};
// How many captured messages with this subject went to this address alone.
$sent_to = function ($address, $subject) use (&$captured, $to_list) {
    $n = 0;
    foreach ($captured as $atts) {
        if ($atts['subject'] === $subject && $to_list($atts['to']) === array(strtolower($address))) {
            $n++;
        }
    }
    return $n;
};
$row_by_key = function ($dedupe) use ($wpdb, $table) {
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE dedupe = %s", $dedupe));
};
$copies_of = function ($row) {
    return $row && isset($row->copies) ? (int) $row->copies : -1;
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

    // 2b. Only the email's own failure is its error (0.28.0): a copy to an extra address that fails
    // after it is never recorded, nor shows that address. Whichever path is on; no account yet.
    $stray = function ($return, $atts) use ($player, $parent, $suffix) {
        if (!in_array($atts['subject'], array('Stray ' . $suffix, 'Stray only ' . $suffix), true)) {
            return $return;
        }
        if ($atts['subject'] === 'Stray ' . $suffix) {
            // The email's own failure first (as Name <address>, in capitals), then a copy's after it.
            do_action('wp_mail_failed', new WP_Error('wp_mail_failed', 'Own address failed', array('to' => array('Copytest <' . strtoupper($player) . '>'), 'subject' => $atts['subject'])));
        }
        do_action('wp_mail_failed', new WP_Error('wp_mail_failed', 'Could not send to ' . $parent, array('to' => array($parent), 'subject' => $atts['subject'])));
        do_action('wp_mail_failed', new WP_Error('wp_mail_failed', 'Failed with no address given'));
        return false;
    };
    add_filter('pre_wp_mail', $stray, 1001, 2);
    $went = RSL_Mail::send_now($player, 'Stray ' . $suffix, "Hi Alex,\n\nStray.\n", false);
    $own = RSL_Mail::last_error();
    $went2 = RSL_Mail::send_now($player, 'Stray only ' . $suffix, "Hi Alex,\n\nStray.\n", false);
    $only = RSL_Mail::last_error();
    remove_filter('pre_wp_mail', $stray, 1001);
    $check('a failure for another address after the email\'s own: the own one is kept', !$went && $own === 'Own address failed', $own);
    // A failure naming no address is this email's (copies only go once it went), so its reason is kept.
    $check('...with only other failures reported: the reason that names no address, never the other address', !$went2 && $only === 'Failed with no address given' && strpos($only, $parent) === false, $only);
    remove_filter('pre_wp_mail', $capture, 5);
    remove_filter('pre_wp_mail', $ok, 1000);

    // 3. The outbox keeps whether a row may be copied (no Club Manager copies needed).
    $uid = wp_insert_user(array('user_login' => "rslcopy-player-$suffix", 'user_email' => $player, 'user_pass' => wp_generate_password(), 'display_name' => "Copytest Player $suffix", 'first_name' => 'Copytest', 'role' => 'subscriber'));
    if (is_wp_error($uid)) {
        throw new Exception("Couldn't make the test account: " . $uid->get_error_message());
    }
    $users[] = $uid;
    update_user_meta($uid, 'notify_email_1', $parent);
    $cap = wp_insert_user(array('user_login' => "rslcopy-captain-$suffix", 'user_email' => $cap_email, 'user_pass' => wp_generate_password(), 'display_name' => "Copytest Captain $suffix", 'first_name' => 'Captain', 'role' => 'subscriber'));
    if (is_wp_error($cap)) {
        throw new Exception("Couldn't make the test captain: " . $cap->get_error_message());
    }
    $users[] = $cap;
    update_user_meta($cap, 'notify_email_1', $parent2);

    $check('copies_allowed(): the account\'s own address', RSL_Mail::copies_allowed($player, $uid) && RSL_Mail::copies_allowed(array($player), $uid));
    $check('...never by address alone, for another account\'s address, or for several addresses', !RSL_Mail::copies_allowed($player, 0)
        && !RSL_Mail::copies_allowed($cap_email, $uid) && !RSL_Mail::copies_allowed(array($player, $cap_email), $uid) && !RSL_Mail::copies_allowed("rslcopy-nobody-$suffix@example.test", $uid));
    $check('the outbox has the copies column (schema 17)', RSL_Database::schema_current() && intval(RSL_Database::SCHEMA_VERSION) >= 17
        && (bool) $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM $table LIKE %s", 'copies')));

    $team = RSL_Teams::create($season, array('name' => "Copytest Team $suffix", 'division' => 'unranked', 'status' => 'active'));
    if (is_wp_error($team)) {
        throw new Exception('Could not make the test team: ' . $team->get_error_message());
    }
    $teams[] = (int) $team->id;
    $added = RSL_Teams::add_member($team->id, $cap, 'captain', false, array('admin' => true));
    $added2 = RSL_Teams::add_member($team->id, $uid, 'player', false, array('admin' => true));
    if (is_wp_error($added) || is_wp_error($added2)) {
        throw new Exception('Could not fill the test team.');
    }
    $team = RSL_Teams::get($team->id);
    $captain = RSL_Teams::captain($team->id);
    $optout = date('Y-m-d H:i:s', current_time('timestamp') + 3 * DAY_IN_SECONDS);

    RSL_Mail::letter($uid, 'Queued ' . $suffix, "Your team plays at 7.\n\nYour league page:\nhttps://example.test/league/", "test-copies:$suffix:letter");
    RSL_Mail::queue($player, 'By address ' . $suffix, "Hi Copytest,\n\nBy address.\n", "test-copies:$suffix:addr");
    RSL_Mail::letter($uid, 'Moved ' . $suffix, "Your address changed.", "test-copies:$suffix:moved");
    // As if the account's old address now belongs to someone else (here the captain, who has an extra address too).
    $wpdb->update($table, array('to_email' => $cap_email), array('dedupe' => "test-copies:$suffix:moved"));
    // The real senders with contact details: both halves of the contact swap, and placement's three.
    RSL_Free_Agents::mail_contact_swap($team, array($uid), 'admin-place:' . $team->id);
    $placement = function ($name, $args) {
        $m = new ReflectionMethod('RSL_Placement', $name);
        if (PHP_VERSION_ID < 80100) {
            $m->setAccessible(true);
        }
        return $m->invokeArgs(null, $args);
    };
    $placement('mail_placed', array($uid, $team, $captain, $optout, $season));
    $placement('mail_receiving_captain', array($team, $captain, array($uid), $optout, $season, 1));
    $placement('mail_new_captain', array($team, $captain, $season, true));
    $placement('mail_unplaced', array($uid, '', $season)); // no contact details: copied

    $letter_row = $row_by_key("test-copies:$suffix:letter");
    $addr_row = $row_by_key("test-copies:$suffix:addr");
    $check('a letter to an account asks for copies; one queued by address alone is kept with no account', $copies_of($letter_row) === 1
        && (int) $letter_row->user_id === $uid && $addr_row && (int) $addr_row->user_id === 0, wp_json_encode(array($copies_of($letter_row), $addr_row ? $addr_row->user_id : null)));
    $swap_player = $row_by_key('admin-place:' . $team->id . ':' . $uid);
    $swap_cap = $row_by_key('admin-place:' . $team->id . ':cap');
    $check('the contact swap: the player\'s email names the captain\'s address, and is never copied', $swap_player && strpos($swap_player->body, $cap_email) !== false
        && $copies_of($swap_player) === 0, $swap_player ? (string) $copies_of($swap_player) : 'no row');
    $check('...the captain\'s lists the player\'s address, and is never copied', $swap_cap && strpos($swap_cap->body, $player) !== false && $copies_of($swap_cap) === 0);
    $placed = $row_by_key('placed:' . $season . ':' . $uid . ':' . $team->id);
    $receiving = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE dedupe LIKE %s", $wpdb->esc_like('placed-team:' . $season . ':' . $team->id . ':') . '%'));
    $newcap = $row_by_key('newcap:' . $team->id);
    $unplaced = $row_by_key('unplaced:' . $season . ':' . $uid);
    $check('placement: the placed player\'s email with the captain\'s address, never copied', $placed && strpos($placed->body, $cap_email) !== false && $copies_of($placed) === 0);
    $check('...the receiving captain\'s and the new captain\'s, listing players\' addresses, never copied', $receiving && strpos($receiving->body, $player) !== false
        && $copies_of($receiving) === 0 && $newcap && strpos($newcap->body, $player) !== false && $copies_of($newcap) === 0);
    $check('...the not placed email has no contact details and asks for copies', $unplaced && strpos($unplaced->body, '@') === false && $copies_of($unplaced) === 1);

    // 4. The whole way, with the Club Manager's copies.
    if (!$copies_class || !RSL_Mail::club_look_available()) {
        echo "SKIP: the copies themselves (needs the Club Manager 2.0.5 or later)\n";
    } else {
        $check('the account lists the extra address', in_array($parent, (array) TeamOversight_Email_Copies::addresses($uid), true)
            && in_array($parent2, (array) TeamOversight_Email_Copies::addresses($cap), true));

        // Other unsent mail on this copy is set aside, so the drain sends only this test's rows.
        $ours = array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT id FROM $table WHERE sent_at IS NULL AND to_email LIKE %s", '%-' . $wpdb->esc_like((string) $suffix) . '@example.test')));
        $others = array_map('intval', $wpdb->get_col("SELECT id FROM $table WHERE sent_at IS NULL" . ($ours ? ' AND id NOT IN (' . implode(',', $ours) . ')' : '')));
        if ($others) {
            $wpdb->query($wpdb->prepare("UPDATE $table SET sent_at = %s WHERE id IN (" . implode(',', $others) . ")", $set_aside));
        }
        delete_option(RSL_Mail::BACKOFF_OPTION); // the release puts it back as it was

        add_filter('pre_wp_mail', $capture, 5, 2);
        add_filter('pre_wp_mail', $ok, 1000);
        $captured = array();
        RSL_Mail::drain(100);
        $unsent = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE sent_at IS NULL AND to_email LIKE %s", '%-' . $wpdb->esc_like((string) $suffix) . '@example.test'));
        $check('the drain sent every queued row', $unsent === 0, $unsent . ' left');
        $check('queued to the account and drained: the email, and one copy to the extra address', $sent_to($player, 'Queued ' . $suffix) === 1 && $sent_to($parent, 'Queued ' . $suffix) === 1);
        $copy = array_values(array_filter($to_only($parent), function ($a) use ($suffix) { return $a['subject'] === 'Queued ' . $suffix; }));
        $copy_headers = $copy ? $header_list($copy[0]) : array();
        $check('...the copy has no copies header and no Cc or Bcc', $copy && !$has_copies($copy_headers)
            && !array_filter($copy_headers, function ($x) { return stripos($x, 'Cc:') === 0 || stripos($x, 'Bcc:') === 0; }), implode(' | ', $copy_headers));
        $check('queued by address alone (an account\'s own address): no copy', $sent_to($player, 'By address ' . $suffix) === 1 && $sent_to($parent, 'By address ' . $suffix) === 0);
        $check('queued to an account whose address is now another account\'s: no copy to either', $sent_to($cap_email, 'Moved ' . $suffix) === 1
            && $sent_to($parent2, 'Moved ' . $suffix) === 0 && $sent_to($parent, 'Moved ' . $suffix) === 0);
        $on = 'You\'re on ' . $team->name;
        $new = 'New player for ' . $team->name;
        $check('emails with contact details, drained: the player gets both, no copy', $sent_to($player, $on) === 2 && $sent_to($parent, $on) === 0);
        $check('...the captain gets the new player emails and the new captain email, no copy', $sent_to($cap_email, $new) === 2 && $sent_to($parent2, $new) === 0
            && $sent_to($cap_email, 'You\'re captain of ' . $team->name) === 1 && $sent_to($parent2, 'You\'re captain of ' . $team->name) === 0);
        $unplaced_subject = 'Your place in the ' . RSL_Seasons::label($season) . ' Reds Social League';
        $check('...while the not placed email is copied', $sent_to($player, $unplaced_subject) === 1 && $sent_to($parent, $unplaced_subject) === 1);
        $check('...and nothing else reached an extra address', count($to_only($parent)) === 2 && count($to_only($parent2)) === 0, count($to_only($parent)) . ' / ' . count($to_only($parent2)));

        // send_logged(): copies only to the account's own address.
        $captured = array();
        RSL_Mail::send_logged($player, 'Logged ' . $suffix, "Hi Copytest,\n\nStraight away.\n", $uid, 'invite');
        RSL_Mail::send_logged($player, 'Logged by address ' . $suffix, "Straight away.\n", 0, 'cant_make');
        RSL_Mail::send_logged($player, 'Logged other account ' . $suffix, "Straight away.\n", $cap, 'invite');
        RSL_Mail::send_logged($player, 'Logged no copies ' . $suffix, "Straight away.\n", $uid, 'invite', false);
        $logged = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE subject = %s", 'Logged ' . $suffix));
        $logged_no = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE subject = %s", 'Logged no copies ' . $suffix));
        $check('send_logged() to the account\'s own address: one copy, and the row keeps it for a retry', $sent_to($player, 'Logged ' . $suffix) === 1
            && $sent_to($parent, 'Logged ' . $suffix) === 1 && $copies_of($logged) === 1);
        $check('...no account, another account, or no copies asked for: none', $sent_to($parent, 'Logged by address ' . $suffix) === 0
            && $sent_to($parent, 'Logged other account ' . $suffix) === 0 && $sent_to($parent2, 'Logged other account ' . $suffix) === 0
            && $sent_to($parent, 'Logged no copies ' . $suffix) === 0 && $copies_of($logged_no) === 0 && count($to_only($player)) === 4);

        // A copy that fails after the member's own email went: the row is sent, with no error.
        $fail_copy = function ($return, $atts) use ($parent, $to_list) {
            $to = $to_list($atts['to']);
            if (!in_array(strtolower($parent), $to, true)) {
                return $return;
            }
            do_action('wp_mail_failed', new WP_Error('wp_mail_failed', 'Could not send to ' . $parent, array('to' => $to, 'subject' => $atts['subject'])));
            return false;
        };
        add_filter('pre_wp_mail', $fail_copy, 1001, 2);
        $captured = array();
        RSL_Mail::letter($uid, 'Copy fails ' . $suffix, "Your team plays at 8.", "test-copies:$suffix:copy-fails");
        RSL_Mail::drain(100);
        remove_filter('pre_wp_mail', $fail_copy, 1001);
        $failing = $row_by_key("test-copies:$suffix:copy-fails");
        $check('a copy that fails after a good send: the copy was tried, the row is sent with no error', $sent_to($parent, 'Copy fails ' . $suffix) === 1
            && $failing && $failing->sent_at !== null && $failing->last_error === '' && RSL_Mail::last_error() === '', $failing ? (string) $failing->last_error : 'no row');

        // send_now() itself, as before.
        $captured = array();
        RSL_Mail::send_now($player, 'Copied ' . $suffix, "Hi Copytest,\n\nYour team plays at 7.\n\nYour league page:\nhttps://example.test/league/\n");
        $main = $to_only($player);
        $copy = $to_only($parent);
        $check('send_now() to the player: the email, and one copy to the extra address alone', count($main) === 1 && count($copy) === 1 && count($captured) === 2,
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
    echo 'FAIL: threw ' . get_class($thrown) . ': ' . $thrown->getMessage() . ' (line ' . $thrown->getLine() . ")\n";
} finally {
    remove_filter('pre_wp_mail', $capture, 5);
    remove_filter('pre_wp_mail', $ok, 1000);
    if ($stray) {
        remove_filter('pre_wp_mail', $stray, 1001);
    }
    if ($fail_copy) {
        remove_filter('pre_wp_mail', $fail_copy, 1001);
    }
    remove_filter('rsl_mail_club_look', '__return_false');
    wp_set_current_user($was_user);
    if ($saved_settings === '__unset__') {
        delete_option(RSL_Payments::SETTINGS_OPTION);
    } else {
        update_option(RSL_Payments::SETTINGS_OPTION, $saved_settings);
    }
    if ($others) {
        $wpdb->query($wpdb->prepare("UPDATE $table SET sent_at = NULL WHERE sent_at = %s AND id IN (" . implode(',', array_map('intval', $others)) . ")", $set_aside));
    }
    foreach ($teams as $tid) {
        $wpdb->delete(RSL_Database::table('team_members'), array('team_id' => $tid));
        $wpdb->delete(RSL_Database::table('teams'), array('id' => $tid));
    }
    rsl_dev_delete_users($users);
    rsl_dev_release_mail($hold);
}
echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
