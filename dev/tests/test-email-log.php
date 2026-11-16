<?php
/**
 * The sent emails log (0.27.0): RSL_Mail::kind_of() for every dedupe key start the plugin
 * writes, log_filters(), status_of(), log() (newest first; status, kind, Other, one person, one
 * night, the search in the address, the subject, the text and an account's name, LIKE characters
 * taken literally, paging), log_row(), night_count(); send_logged() (sent, failed with its
 * reason, several addresses, nothing to send to) and the captain's application email through
 * RSL_Teams' own code; a source check that every email sent straight away is kept (no
 * RSL_Mail::send_now() in includes/ but the mail class and the Emails screen's test send) and
 * that the Fixtures screen links to the night's emails; Social League → Sent emails
 * (RSL_Admin_Email_Log): who sees it (an administrator, a Social League admin; a member gets
 * nothing), the list (names linked, escaping, the narrowed lines), one email (sent, failed, gone),
 * and process() (refusals, Send waiting emails now, Retry failed, the outage pause).
 *
 *   wp eval-file dev/tests/test-email-log.php
 *
 * Every row it makes is to a throwaway @example.test address; other unsent mail on the copy is set
 * aside while the buttons run (stamped sent far in the future, then put back), so nothing of the
 * copy's own is sent or retried. Cleans up.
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
// No rsl_dev_park_mail() here: every row this test makes is to an @example.test address, and a
// row waiting to send is part of what it checks (parking would mark it failed).
$check = function ($label, $ok, $detail = '') use (&$fails) {
    if (!$ok) { $fails++; }
    echo ($ok ? "OK: $label\n" : "FAIL: $label" . ($detail !== '' ? " — $detail" : '') . "\n");
};
$table = RSL_Database::table('outbox');
$season = '2086-pre';
$night = 2000000000 + ($suffix % 100000); // no such night
$token = "Logtest $suffix";
// Set before the try, so the cleanup can always run.
$users = array();
$teams = array();
$set_aside = '2999-01-01 00:00:00';
$others = array();
$capture = null;
$sent_mail = array();
$addr = function ($tag) use ($suffix) {
    return "rsllog-$tag-$suffix@example.test";
};
$mk = function ($tag, $role, $name) use ($suffix, &$users, $addr) {
    $u = wp_insert_user(array('user_login' => "rsllog-$tag-$suffix", 'user_email' => $addr($tag), 'user_pass' => wp_generate_password(), 'display_name' => $name, 'role' => $role));
    if (is_wp_error($u)) {
        throw new Exception("Couldn't make the test account $tag: " . $u->get_error_message());
    }
    $users[] = $u;
    return $u;
};
// One outbox row as the plugin would leave it.
$add = function ($dedupe, $subject, $body, $to, $uid, $status, $error = '') use ($wpdb, $table) {
    $now = current_time('mysql');
    $wpdb->insert($table, array(
        'user_id' => (int) $uid, 'to_email' => $to, 'subject' => $subject, 'body' => $body, 'dedupe' => $dedupe, 'created_at' => $now,
        'sent_at' => $status === 'sent' ? $now : null,
        'attempts' => $status === 'sent' ? 1 : ($status === 'failed' ? RSL_Mail::MAX_ATTEMPTS : 0),
        'last_error' => $error,
    ));
    return (int) $wpdb->insert_id;
};
$ids_of = function ($log) {
    return array_map(function ($r) { return (int) $r->id; }, $log['rows']);
};
$notice = function () {
    $n = get_transient(RSL_Admin::NOTICE_PREFIX . get_current_user_id());
    delete_transient(RSL_Admin::NOTICE_PREFIX . get_current_user_id());
    return is_array($n) ? $n : array('type' => '', 'message' => '');
};
$was_user = get_current_user_id();

try {
    // --- Kinds, filters, statuses (pure) ------------------------------------------------------------
    $keys = array(
        'fixtures' => array('fx:12:34:1:56', 'fx:12:34:2:56'),
        'jobs' => array('jobs:12:56'),
        'applications' => array('sent:approval:0f8fad5b-d9cb-469f-a165-70867728950e'),
        'joining' => array('inv:5', 'inv-ok:5:cap', 'rollinv:7', 'req:3', 'req-ok:3:9', 'req-no:3:9', 'req-exp:3:9', 'admin-place:4:cap', 'removed:4:9:2026-11-16', 'sent:invite:0f8fad5b'),
        'free_agents' => array('fa-joined:2027-pre:9:2026-11-16', 'optout:2027-pre:9:cap', 'optout:2027-pre:9:admin0', 'deadline:2027-pre:0', 'placed:2027-pre:9:4', 'placed-team:2027-pre:4:3:abc', 'newcap:4', 'unplaced:2027-pre:9'),
        'cant_make' => array('sent:cant_make:0f8fad5b'),
        'other' => array('once:0f8fad5b', 'test:1:a', 'sent:something:1', 'fxx:1', 'inv-okay:1', ''),
    );
    $wrong = array();
    foreach ($keys as $kind => $list) {
        foreach ($list as $k) {
            if (RSL_Mail::kind_of($k) !== $kind) { $wrong[] = "$k => " . RSL_Mail::kind_of($k); }
        }
    }
    $check('kind_of() names the kind of every key start the plugin writes, and Other for the rest', !$wrong, implode('; ', $wrong));
    $long = 'placed-team:2027-pre:4:3:' . str_repeat('k', 120);
    $cut = substr($long, 0, 80) . ':' . md5($long); // as queue() keeps a long key
    $check('...a long key cut by queue() keeps its kind', RSL_Mail::kind_of($cut) === 'free_agents');
    $kinds = RSL_Mail::kinds();
    $check('kinds(): every kind with its label, Other last', array_keys($kinds) === array('fixtures', 'jobs', 'applications', 'joining', 'free_agents', 'cant_make', 'other')
        && $kinds['other'] === 'Other' && $kinds['fixtures'] === 'Fixtures');
    $f = RSL_Mail::log_filters(array('status' => 'bogus', 'kind' => 'nope', 'q' => "  two   words\t ", 'user' => '-5', 'night' => 'x', 'page' => '0'));
    $check('log_filters(): an unknown status and kind dropped, the search tidied, bad numbers 0, page 1',
        $f === array('status' => '', 'kind' => '', 'q' => 'two words', 'user' => 0, 'night' => 0, 'page' => 1), wp_json_encode($f));
    $f = RSL_Mail::log_filters(array('status' => 'failed', 'kind' => 'other', 'q' => array('x'), 'user' => '12', 'night' => '34', 'page' => '3'));
    $check('...known values kept, an array for the search dropped', $f === array('status' => 'failed', 'kind' => 'other', 'q' => '', 'user' => 12, 'night' => 34, 'page' => 3), wp_json_encode($f));
    $check('...the search cut to ' . RSL_Mail::SEARCH_MAX . ' characters', mb_strlen(RSL_Mail::log_filters(array('q' => str_repeat('é', 150)))['q'], 'UTF-8') === RSL_Mail::SEARCH_MAX);
    $check('status_of(): sent, waiting, failed', RSL_Mail::status_of((object) array('sent_at' => '2026-11-16 10:00:00', 'attempts' => 3)) === 'sent'
        && RSL_Mail::status_of((object) array('sent_at' => null, 'attempts' => 2)) === 'waiting'
        && RSL_Mail::status_of((object) array('sent_at' => null, 'attempts' => RSL_Mail::MAX_ATTEMPTS)) === 'failed');
    $check('sent mail is kept 90 days (a whole season)', RSL_Mail::KEEP_DAYS === 90);

    // --- Accounts and rows ----------------------------------------------------------------------------
    $admin = $mk('admin', 'administrator', "Logtest Admin $suffix");
    $la = $mk('la', 'subscriber', "Logtest League $suffix");
    get_userdata($la)->add_role(RSL_Access::ROLE);
    $member = $mk('member', 'subscriber', "Logtest Member $suffix");
    $u1 = $mk('one', 'subscriber', "Logtest Player $suffix");
    $u2 = $mk('two', 'subscriber', "Zebedee Q$suffix");

    $r1 = $add("fx:$night:777:1:$u1", "$token fixtures", "Hi Pat,\n\nYour game.\n", $addr('one'), $u1, 'sent');
    $r2 = $add("jobs:$night:$u2", "$token ref jobs", "Hi there,\n\nJobs open.\n", $addr('two'), $u2, 'waiting');
    $r3 = $add('sent:approval:' . wp_generate_uuid4(), "$token approval", "Approved.\n", $addr('one'), $u1, 'failed', 'SMTP down');
    $r4 = $add("logtest-other:$suffix", "$token other <b>bold</b>", "Other.\n", $addr('one'), $u1, 'sent');
    $r5 = $add("inv:9$suffix", "$token invite", "Join Dig Deep $suffix today.\n", $addr('member'), $member, 'sent');
    $mine = array($r1, $r2, $r3, $r4, $r5);
    $check('the rows are made', count(array_filter($mine)) === 5);

    // --- log() ------------------------------------------------------------------------------------------
    $log = RSL_Mail::log(array('q' => $token));
    $check('log(): the five rows, newest first', $log['total'] === 5 && $ids_of($log) === array($r5, $r4, $r3, $r2, $r1), wp_json_encode($ids_of($log)));
    $check('...no body in the list rows', !property_exists($log['rows'][0], 'body'));
    $by = function ($args) use ($token, $ids_of) {
        $l = RSL_Mail::log(array_merge(array('q' => $token), $args));
        $ids = $ids_of($l);
        sort($ids);
        return $ids;
    };
    $sorted = function ($ids) { sort($ids); return $ids; };
    $check('...status: sent', $by(array('status' => 'sent')) === $sorted(array($r1, $r4, $r5)));
    $check('...status: waiting', $by(array('status' => 'waiting')) === array($r2));
    $check('...status: failed', $by(array('status' => 'failed')) === array($r3));
    $check('...kind: each one', $by(array('kind' => 'fixtures')) === array($r1) && $by(array('kind' => 'jobs')) === array($r2)
        && $by(array('kind' => 'applications')) === array($r3) && $by(array('kind' => 'joining')) === array($r5) && $by(array('kind' => 'free_agents')) === array());
    $check('...kind: Other is every key with no known start', $by(array('kind' => 'other')) === array($r4));
    $check('...kind and status together', $by(array('kind' => 'jobs', 'status' => 'sent')) === array() && $by(array('kind' => 'jobs', 'status' => 'waiting')) === array($r2));
    $one = RSL_Mail::log(array('user' => $u1));
    $check('...one person: their emails only', $sorted($ids_of($one)) === $sorted(array($r1, $r3, $r4)), wp_json_encode($ids_of($one)));
    $check('...one night: its fixtures and ref jobs emails', $sorted($ids_of(RSL_Mail::log(array('night' => $night)))) === $sorted(array($r1, $r2)));
    $check('...search in the text', $ids_of(RSL_Mail::log(array('q' => "Dig Deep $suffix"))) === array($r5));
    $check('...search in the address', $sorted($ids_of(RSL_Mail::log(array('q' => "rsllog-one-$suffix")))) === $sorted(array($r1, $r3, $r4)));
    $check('...search by an account\'s name, though it is in no email', $ids_of(RSL_Mail::log(array('q' => "Zebedee Q$suffix"))) === array($r2));
    $check('...LIKE characters are taken literally', RSL_Mail::log(array('q' => "Logtest_$suffix"))['total'] === 0 && RSL_Mail::log(array('q' => "Logtest%$suffix"))['total'] === 0);
    $p1 = RSL_Mail::log(array('q' => $token), 2);
    $p3 = RSL_Mail::log(array('q' => $token, 'page' => 3), 2);
    $p9 = RSL_Mail::log(array('q' => $token, 'page' => 9), 2);
    $check('...paging: 2 a page is 3 pages, the last holding the oldest, a page past the end is the last', $p1['pages'] === 3 && $ids_of($p1) === array($r5, $r4)
        && $ids_of($p3) === array($r1) && $p9['page'] === 3 && $ids_of($p9) === array($r1));
    // Queued first but sent last: it goes to the top, by the time the screen shows.
    $r1_was = $wpdb->get_row($wpdb->prepare("SELECT created_at, sent_at FROM $table WHERE id = %d", $r1));
    $wpdb->update($table, array('created_at' => date('Y-m-d H:i:s', current_time('timestamp') - 7200), 'sent_at' => date('Y-m-d H:i:s', current_time('timestamp') + 60)), array('id' => $r1));
    $check('...ordered by when each went (queued earliest but sent last is first)', $ids_of(RSL_Mail::log(array('q' => $token))) === array($r1, $r5, $r4, $r3, $r2));
    $wpdb->update($table, array('created_at' => $r1_was->created_at, 'sent_at' => $r1_was->sent_at), array('id' => $r1));
    $row = RSL_Mail::log_row($r5);
    $check('log_row(): the whole row, the body too', $row && (int) $row->id === $r5 && $row->body === "Join Dig Deep $suffix today.\n");
    $check('...none for 0 or an id with no row', RSL_Mail::log_row(0) === null && RSL_Mail::log_row(-3) === null);
    $check('night_count(): the night\'s two rows', RSL_Mail::night_count($night) === 2 && RSL_Mail::night_count(0) === 0);

    // --- send_logged() ----------------------------------------------------------------------------------
    $capture = function ($return, $atts) use (&$sent_mail) { $sent_mail[] = $atts; return true; };
    add_filter('pre_wp_mail', $capture, 1000, 2); // after the hold's stop: the email "goes"
    $ok = RSL_Mail::send_logged($addr('one'), "$token logged", "Hi Pat,\n\nStraight away.\n", $u1, 'invite');
    remove_filter('pre_wp_mail', $capture, 1000);
    $got = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE subject = %s", "$token logged"));
    $check('send_logged(): sent, and kept as a sent row for the account', $ok && count($sent_mail) === 1 && $got && $got->sent_at !== null && (int) $got->attempts === 1
        && (int) $got->user_id === $u1 && $got->to_email === $addr('one') && $got->body === "Hi Pat,\n\nStraight away.\n" && $got->last_error === '');
    $check('...its key starts sent:invite: (Invites, joining and leaving)', $got && strpos($got->dedupe, 'sent:invite:') === 0 && RSL_Mail::kind_of($got->dedupe) === 'joining');
    $ok = RSL_Mail::send_logged($addr('two'), "$token logged fail", "Body.\n", $u2, 'cant_make'); // the hold's stop: it fails
    $got = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE subject = %s", "$token logged fail"));
    $check('...a failed one is kept as failed with its reason, so Retry failed can send it', !$ok && $got && $got->sent_at === null
        && (int) $got->attempts === RSL_Mail::MAX_ATTEMPTS && $got->last_error !== '' && RSL_Mail::status_of($got) === 'failed', $got ? $got->last_error : 'no row');
    $two = array($addr('a'), 'Someone <' . $addr('b') . '>');
    add_filter('pre_wp_mail', $capture, 1000, 2);
    RSL_Mail::send_logged($two, "$token logged two", "Body.\n", 0, 'cant_make');
    remove_filter('pre_wp_mail', $capture, 1000);
    $got = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE subject = %s", "$token logged two"));
    $check('...several addresses: one row, the bare addresses joined, no account', $got && $got->to_email === $addr('a') . ', ' . $addr('b') && (int) $got->user_id === 0
        && RSL_Mail::kind_of($got->dedupe) === 'cant_make');
    $before = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table");
    RSL_Mail::send_logged(array(), "$token nobody", "Body.\n", 0, 'invite');
    $check('...nobody to send to: no row', (int) $wpdb->get_var("SELECT COUNT(*) FROM $table") === $before);

    // The captain's application email, through RSL_Teams' own code (notify_captain(), private).
    $team = RSL_Teams::create($season, array('name' => "Logtest Team $suffix", 'status' => 'pending', 'applied_by' => $u1));
    if (is_wp_error($team)) {
        throw new Exception('Could not make the test team: ' . $team->get_error_message());
    }
    $teams[] = (int) $team->id;
    $notify = new ReflectionMethod('RSL_Teams', 'notify_captain');
    $notify->setAccessible(true);
    add_filter('pre_wp_mail', $capture, 1000, 2);
    $ok = $notify->invoke(null, $team->id, 'approved', 0);
    remove_filter('pre_wp_mail', $capture, 1000);
    $got = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE user_id = %d AND dedupe LIKE %s ORDER BY id DESC LIMIT 1", $u1, 'sent:approval:%'));
    $check('a captain\'s application approved: emailed and kept (Team applications)', $ok && $got && $got->sent_at !== null && $got->to_email === $addr('one')
        && strpos($got->subject, "Logtest Team $suffix") !== false && strpos($got->body, 'is approved') !== false);

    // Every email sent straight away goes through send_logged(), and the Fixtures screen links to the log.
    $direct = array();
    foreach (glob(RSL_PLUGIN_DIR . 'includes/*.php') as $file) {
        $base = basename($file);
        if ($base === 'class-rsl-mail.php' || $base === 'class-rsl-admin-emails.php') {
            continue; // the mail class itself, and Send me a test (to the admin's own address)
        }
        if (strpos(file_get_contents($file), 'RSL_Mail::send_now(') !== false) {
            $direct[] = $base;
        }
    }
    $check('no league email is sent straight away without being kept (send_now() only in the mail class and the Emails screen\'s test)', !$direct, implode(', ', $direct));
    $fx_src = file_get_contents(RSL_PLUGIN_DIR . 'includes/class-rsl-admin-fixtures.php');
    $check('the Fixtures screen links each night to its emails', strpos($fx_src, 'RSL_Mail::night_count($night->id)') !== false
        && strpos($fx_src, "RSL_Admin_Email_Log::url(array('night' => intval(\$night->id)))") !== false);
    $check('the screen\'s slug starts rsl- (sortable tables)', strpos(RSL_Admin_Email_Log::PAGE, 'rsl-') === 0);

    // --- The screen --------------------------------------------------------------------------------------
    wp_set_current_user($member);
    $check('a member gets nothing', RSL_Admin_Email_Log::page_html(array('q' => $token)) === '' && RSL_Admin_Email_Log::page_html(array('email' => $r5)) === '');
    wp_set_current_user($la);
    $html = RSL_Admin_Email_Log::page_html(array('q' => $token));
    $check('a Social League admin sees the list', strpos($html, '<h1>Sent emails</h1>') !== false && strpos($html, "$token fixtures") !== false);
    wp_set_current_user($admin);
    $html = RSL_Admin_Email_Log::page_html(array('q' => $token));
    $check('an administrator sees it: counts, both buttons, the filters', strpos($html, 'waiting · ') !== false && strpos($html, 'Send waiting emails now') !== false
        && strpos($html, 'Retry failed') !== false && strpos($html, 'name="q" value="' . esc_attr($token) . '"') !== false && strpos($html, '<option value="cant_make"') !== false);
    $check('...every row of the search, with its kind and status', strpos($html, "$token ref jobs") !== false && strpos($html, '>Ref jobs<') !== false
        && strpos($html, 'Waiting') !== false && strpos($html, 'SMTP down') !== false && strpos($html, '>Team applications<') !== false);
    $check('...a person\'s name links to their emails', strpos($html, esc_url(RSL_Admin_Email_Log::url(array('user' => $u1)))) !== false && strpos($html, "Logtest Player $suffix") !== false);
    $check('...what is stored is escaped', strpos($html, "$token other &lt;b&gt;bold&lt;/b&gt;") !== false && strpos($html, '<b>bold') === false);
    $check('...Show every email to clear the filters', strpos($html, 'Show every email') !== false);
    $html = RSL_Admin_Email_Log::page_html(array('user' => $u1));
    $check('one person: the line naming them, a way back to everyone', strpos($html, "Only the emails to Logtest Player $suffix") !== false && strpos($html, '>everyone</a>') !== false
        && strpos($html, "$token invite") === false && strpos($html, "$token fixtures") !== false);
    $html = RSL_Admin_Email_Log::page_html(array('night' => $night));
    $check('one night: the line (a night since removed), its emails only', strpos($html, 'a night that has since been removed') !== false
        && strpos($html, "$token fixtures") !== false && strpos($html, "$token ref jobs") !== false && strpos($html, "$token approval") === false);
    $html = RSL_Admin_Email_Log::page_html(array('q' => "nothing-matches-$suffix"));
    $check('nothing matching says so', strpos($html, 'No emails match.') !== false);
    $html = RSL_Admin_Email_Log::page_html(array('email' => $r5, 'q' => $token));
    $check('one sent email: who, kind, sent, as they got it, the way back keeps the search', strpos($html, "$token invite") !== false && strpos($html, 'Invites, joining and leaving') !== false
        && strpos($html, '<th scope="row">Sent</th>') !== false && strpos($html, 'As they got it') !== false
        && strpos($html, esc_url(RSL_Admin_Email_Log::url(array('q' => $token)))) !== false && strpos($html, 'Back to the list') !== false);
    if (RSL_Mail::club_look_available() && method_exists('TeamOversight_Email', 'preview_frame')) {
        $check('...in the club look (a preview frame) with the plain text under it', strpos($html, '<iframe') !== false && strpos($html, 'Plain text') !== false
            && strpos($html, 'Dig Deep ' . $suffix) !== false);
    } else {
        $check('...as plain text without the club look', strpos($html, 'Join Dig Deep ' . $suffix) !== false);
    }
    $html = RSL_Admin_Email_Log::page_html(array('email' => $r3));
    $check('one failed email: failed after 3 tries with its reason, as it will look', strpos($html, 'Failed</span> after 3 tries: SMTP down') !== false && strpos($html, 'As it will look') !== false);
    $check('an email that is gone says so', strpos(RSL_Admin_Email_Log::page_html(array('email' => 2147483000)), 'isn\'t here any more') !== false);

    // --- The buttons --------------------------------------------------------------------------------------
    $stale = RSL_Admin_Email_Log::process(array('rsl_nonce' => 'stale', 'do' => 'send'));
    $n = $notice();
    $check('a stale nonce is refused', $n['type'] === 'error' && strpos($n['message'], 'Security check failed') === 0 && $stale === RSL_Admin_Email_Log::url());
    wp_set_current_user($member);
    RSL_Admin_Email_Log::process(array('rsl_nonce' => wp_create_nonce(RSL_Admin_Email_Log::ACTION), 'do' => 'send'));
    $n = $notice();
    $check('a member is refused', $n['type'] === 'error' && strpos($n['message'], 'Security check failed') === 0);
    wp_set_current_user($admin);
    // Other unsent mail on this copy is set aside, so only this test's rows are sent or retried.
    $ours = $wpdb->get_col($wpdb->prepare("SELECT id FROM $table WHERE to_email LIKE %s", '%-' . $wpdb->esc_like((string) $suffix) . '@example.test'));
    $others = array_map('intval', $wpdb->get_col("SELECT id FROM $table WHERE sent_at IS NULL" . ($ours ? ' AND id NOT IN (' . implode(',', array_map('intval', $ours)) . ')' : '')));
    if ($others) {
        $wpdb->query($wpdb->prepare("UPDATE $table SET sent_at = %s WHERE id IN (" . implode(',', $others) . ")", $set_aside));
    }
    delete_option(RSL_Mail::BACKOFF_OPTION); // the hold puts it back as it was
    $sent_mail = array();
    add_filter('pre_wp_mail', $capture, 1000, 2);
    RSL_Admin_Email_Log::process(array('rsl_nonce' => wp_create_nonce(RSL_Admin_Email_Log::ACTION), 'do' => 'send'));
    $n = $notice();
    $check('Send waiting emails now sends the waiting one', $n['type'] === 'success' && $n['message'] === 'Sent 1 email.' && $wpdb->get_var($wpdb->prepare("SELECT sent_at FROM $table WHERE id = %d", $r2)) !== null, $n['message']);
    $failed_ours = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE sent_at IS NULL AND attempts >= " . RSL_Mail::MAX_ATTEMPTS);
    RSL_Admin_Email_Log::process(array('rsl_nonce' => wp_create_nonce(RSL_Admin_Email_Log::ACTION), 'do' => 'retry'));
    remove_filter('pre_wp_mail', $capture, 1000);
    $n = $notice();
    $check('Retry failed tries the failed ones again and sends them', $failed_ours >= 2 && $n['type'] === 'success'
        && $n['message'] === 'Trying ' . $failed_ours . ' failed emails again. Sent ' . $failed_ours . ' emails.' && $wpdb->get_var($wpdb->prepare("SELECT sent_at FROM $table WHERE id = %d", $r3)) !== null, $n['message']);
    RSL_Admin_Email_Log::process(array('rsl_nonce' => wp_create_nonce(RSL_Admin_Email_Log::ACTION), 'do' => 'retry'));
    $n = $notice();
    $check('...with none failed it says so', $n['message'] === 'There are no failed emails to retry.');
    update_option(RSL_Mail::BACKOFF_OPTION, array('until' => time() + 600, 'n' => 1), false);
    $add('test-log-wait:' . $suffix, "$token paused", "Body.\n", $addr('one'), $u1, 'waiting');
    RSL_Admin_Email_Log::process(array('rsl_nonce' => wp_create_nonce(RSL_Admin_Email_Log::ACTION), 'do' => 'send'));
    $n = $notice();
    $html = RSL_Admin_Email_Log::page_html(array());
    $check('during an outage wait: nothing sent, and the screen says sending is paused', $n['type'] === 'error' && strpos($n['message'], 'Nothing was sent: sending is paused until') === 0
        && strpos($html, 'Sending is paused until') !== false, $n['message']);
    RSL_Admin_Email_Log::process(array('rsl_nonce' => wp_create_nonce(RSL_Admin_Email_Log::ACTION), 'do' => 'other'));
    $n = $notice();
    $check('an unknown button does nothing', $n['type'] === 'error' && $n['message'] === 'Nothing was done. Please try again.');
} catch (Throwable $t) {
    $check('the test ran to the end', false, get_class($t) . ': ' . $t->getMessage() . ' (line ' . $t->getLine() . ')');
} finally {
    if ($capture) {
        remove_filter('pre_wp_mail', $capture, 1000);
    }
    wp_set_current_user($was_user);
    foreach ($teams as $tid) {
        $wpdb->delete(RSL_Database::table('teams'), array('id' => $tid));
    }
    if ($others) {
        $wpdb->query($wpdb->prepare("UPDATE $table SET sent_at = NULL WHERE sent_at = %s AND id IN (" . implode(',', array_map('intval', $others)) . ")", $set_aside));
    }
    $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE subject LIKE %s", $wpdb->esc_like($token) . '%'));
    $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE dedupe LIKE %s OR dedupe LIKE %s", 'fx:' . $night . ':%', 'jobs:' . $night . ':%'));
    rsl_dev_delete_users($users);
    rsl_dev_release_mail($hold);
}
echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
