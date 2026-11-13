<?php
/**
 * The wording registry (0.24.0, RSL_Mail_Texts): every email and line has a group, a label,
 * a when and built-in wording that passes problems() with its own lists, every line placeholder
 * an email takes has lines that fill it and every line is used in an email; save_email() /
 * save_line() (read back by render() and line(), wording identical to the built-in stored as '',
 * each refusal with nothing written, an unknown key), reset_email() / reset_line(), the
 * switches (only known keys, missing = on); every email in every preview shape from the sample
 * data (greeting, sign-off, nothing left unfilled, the captain's lines, saved wording shown,
 * typed wording previewed without being saved); every line's one-line preview (line_sample());
 * Social League > Emails (RSL_Admin_Emails::process(): an administrator and a Social League admin
 * save, a member and a stale nonce are refused with the same sentence, a refused save keeps what
 * was typed in the draft, Preview what I typed saves nothing, the switches keep only known keys,
 * reset, a line saved and previewed, typed text unslashed and stripped of tags, Send me a test to
 * the signed-in admin's own address only with [Test] and one email per preview, never queued,
 * and its failure sentence; the screen as rendered: the one line about the other emails, the
 * switches, every card with its placeholders, built-in wording and preview, the draft shown
 * once, nothing for a member); and a source check: no wp_mail( and no manage_options in the new
 * files.
 *
 *   wp eval-file dev/tests/test-mail-texts.php
 *
 * Throwaway @example.test accounts (mail held); puts the wording and switch options back exactly.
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
$check = function ($label, $ok, $detail = '') use (&$fails, $hold) {
    rsl_dev_park_mail($hold);
    if (!$ok) { $fails++; }
    echo ($ok ? "OK: $label\n" : "FAIL: $label" . ($detail !== '' ? " — $detail" : '') . "\n");
};
$saved = array(
    RSL_Mail_Texts::TEXT_OPTION => get_option(RSL_Mail_Texts::TEXT_OPTION, '__unset__'),
    RSL_Mail_Texts::SWITCH_OPTION => get_option(RSL_Mail_Texts::SWITCH_OPTION, '__unset__'),
);
// Set before the try, so the cleanup can always run.
$users = array();
$filters = array();

try {
delete_option(RSL_Mail_Texts::TEXT_OPTION);
delete_option(RSL_Mail_Texts::SWITCH_OPTION);

// --- 1. The registry ---------------------------------------------------------------------------
$emails = RSL_Mail_Texts::emails();
$lines = RSL_Mail_Texts::lines();
$bad = array();
foreach ($emails as $key => $e) {
    foreach (array('group', 'label', 'to', 'when', 'subject', 'body') as $field) {
        if (!isset($e[$field]) || trim((string) $e[$field]) === '') {
            $bad[] = "$key has no $field";
        }
    }
    if (!isset(RSL_Mail_Texts::email_groups()[$e['group']]) || ($e['switch'] !== '' && !isset(RSL_Mail_Texts::switches()[$e['switch']])) || empty($e['shapes'])) {
        $bad[] = "$key: group, switch or shapes";
    }
    $problems = array_merge(RSL_Mail_Texts::problems($e['subject'], $e['values'], $e['lines'], $e['label'], 'subject'),
        RSL_Mail_Texts::problems($e['body'], $e['values'], $e['lines'], $e['label'], 'body'));
    if ($problems) {
        $bad[] = "$key: " . implode(' ', $problems);
    }
    foreach ($e['lines'] as $placeholder) {
        if (empty(RSL_Mail_Texts::line_sources()[$placeholder])) {
            $bad[] = "$key: nothing fills {" . $placeholder . '}';
        }
    }
}
foreach ($lines as $key => $l) {
    foreach (array('group', 'label', 'when', 'text', 'fills') as $field) {
        if (!isset($l[$field]) || trim((string) $l[$field]) === '') {
            $bad[] = "line $key has no $field";
        }
    }
    if (!isset(RSL_Mail_Texts::line_groups()[$l['group']])) {
        $bad[] = "line $key: group";
    }
    if (RSL_Mail_Texts::problems($l['text'], $l['values'], array(), $l['label'], 'line')) {
        $bad[] = "line $key: " . implode(' ', RSL_Mail_Texts::problems($l['text'], $l['values'], array(), $l['label'], 'line'));
    }
    if (!RSL_Mail_Texts::used_in($key)) {
        $bad[] = "line $key isn't used in any email";
    }
}
foreach (array_merge(array_keys(RSL_Mail_Texts::placeholders())) as $name) {
    if (trim(RSL_Mail_Texts::placeholders()[$name]) === '') {
        $bad[] = "placeholder $name has no meaning";
    }
}
$check('the registry: every email and line complete, its built-in wording passing its own checks, every line placeholder filled, every line used', !$bad, implode('; ', $bad));
$check('the registry: 16 emails in four groups; three switches', count($emails) === 16 && count(RSL_Mail_Texts::email_groups()) === 4
    && array_keys(RSL_Mail_Texts::switches()) === array('fixtures', 'cant_make', 'ref_jobs'));
$check('the button label rule matches RSL_Mail\'s', RSL_Mail_Texts::LABEL_MAX === RSL_Mail::BUTTON_LABEL_MAX);

// --- 2. Saving, refusing, resetting ------------------------------------------------------------
$values = array('first_name' => 'Alex', 'team' => 'Block Party', 'round' => 'Round 3', 'short_date' => 'Sun 15 Nov', 'opponent' => 'Dig Deep', 'time' => '7pm',
    'date' => 'Sunday 15 November', 'court' => 'Court 2', 'venue' => 'Example Sports Centre', 'team_page' => 'https://example.test/t/', 'owing' => '$75');
$r = RSL_Mail_Texts::save_email('fx_game', 'Your game, {round}: {team} v {opponent}', "{team} v {opponent}, {time}.\r\n\r\n{money_line}   \n");
$out = RSL_Mail_Texts::render('fx_game', $values, array('money_line' => 'Block Party owes $75.'));
$check('save_email(): saved, and render() uses it (line endings and trailing spaces tidied)', $r === true && RSL_Mail_Texts::is_customised('fx_game')
    && $out['subject'] === 'Your game, Round 3: Block Party v Dig Deep' && $out['body'] === "Block Party v Dig Deep, 7pm.\n\nBlock Party owes \$75.", wp_json_encode($out));
$fx_sit = $emails['fx_sit'];
$r = RSL_Mail_Texts::save_email('fx_sit', $fx_sit['subject'], str_replace("\n", "\r\n", $fx_sit['body']) . "  \n");
$stored = get_option(RSL_Mail_Texts::TEXT_OPTION, array());
$check('wording the same as the built-in is stored as \'\' (so a later built-in reaches it)', $r === true && !isset($stored['emails']['fx_sit']) && !RSL_Mail_Texts::is_customised('fx_sit'));
$r = RSL_Mail_Texts::save_email('fx_sit', '', 'Only the message {team}.');
$w = RSL_Mail_Texts::wording('fx_sit');
$check('a blank subject is the built-in subject', $r === true && $w['subject'] === $fx_sit['subject'] && $w['body'] === 'Only the message {team}.');
$before = get_option(RSL_Mail_Texts::TEXT_OPTION, array());
$r = RSL_Mail_Texts::save_email('fx_game', 'Fine {round}', "Hello {opponnent}\n\nText {money_line}");
$problems = is_wp_error($r) ? $r->get_error_data()['problems'] : array();
$check('a refused save: the plain sentences, and nothing written', is_wp_error($r) && $r->get_error_code() === 'rsl_wording' && $r->get_error_message() === 'That wasn\'t saved.'
    && in_array('{opponnent} isn\'t something the One game email can fill in. The ones it can use are listed beside the message.', $problems, true)
    && in_array('{money_line} only works on a line of its own.', $problems, true) && get_option(RSL_Mail_Texts::TEXT_OPTION, array()) === $before, wp_json_encode($problems));
$r = RSL_Mail_Texts::save_email('fx_game', '{money_line}', '');
$check('a whole line in the subject is refused', is_wp_error($r) && in_array('{money_line} is a whole line, so it can\'t go in the subject.', $r->get_error_data()['problems'], true));
$r = RSL_Mail_Texts::save_email('fx_double', '{games}', '');
$check('several lines in the subject are refused', is_wp_error($r) && in_array('{games} runs over several lines, so it can\'t go in the subject.', $r->get_error_data()['problems'], true));
$r = RSL_Mail_Texts::save_email('no_such_email', 'x', 'y');
$check('an unknown email', is_wp_error($r) && $r->get_error_data()['problems'] === array('That email no longer exists. Reload the page.'));
$r = RSL_Mail_Texts::save_email('fx_game', str_repeat('a', 151), str_repeat('b', 4001));
$check('the lengths', is_wp_error($r) && in_array('The subject can be up to 150 characters.', $r->get_error_data()['problems'], true)
    && in_array('The message can be up to 4,000 characters.', $r->get_error_data()['problems'], true));
$r = RSL_Mail_Texts::save_line('money_owing', '{team} owes {owing}. Please pay soon.');
$check('save_line(): saved, and line() uses it', $r === true && RSL_Mail_Texts::line('money_owing', $values) === 'Block Party owes $75. Please pay soon.' && RSL_Mail_Texts::line_customised('money_owing'));
$r = RSL_Mail_Texts::save_line('money_owing', '{team} owes. {rego_line}');
$check('a whole line inside a line is refused', is_wp_error($r) && in_array('{rego_line} is a whole line, so it can\'t go in another line.', $r->get_error_data()['problems'], true)
    && RSL_Mail_Texts::line('money_owing', $values) === 'Block Party owes $75. Please pay soon.');
$r = RSL_Mail_Texts::save_line('money_owing', '{team} owes {owing} {opponent}');
$check('a placeholder the line can\'t fill is refused', is_wp_error($r) && in_array('{opponent} isn\'t something this line can fill in. The ones it can use are listed beside it.', $r->get_error_data()['problems'], true));
$r = RSL_Mail_Texts::save_line('money_owing', $lines['money_owing']['text']);
$check('a line saved as the built-in is stored as \'\'', $r === true && !RSL_Mail_Texts::line_customised('money_owing'));
RSL_Mail_Texts::save_line('opt_out', 'Turn it off: {email_settings}');
RSL_Mail_Texts::reset_line('opt_out');
RSL_Mail_Texts::reset_email('fx_game');
RSL_Mail_Texts::reset_email('fx_sit');
$check('reset: the built-in wording back', !RSL_Mail_Texts::is_customised('fx_game') && RSL_Mail_Texts::wording('fx_game')['subject'] === $emails['fx_game']['subject']
    && RSL_Mail_Texts::line_text('opt_out') === $lines['opt_out']['text'] && RSL_Mail_Texts::wording('fx_sit')['body'] === $fx_sit['body']);
$check('the switches: all on by default', RSL_Mail_Texts::enabled('fixtures') && RSL_Mail_Texts::enabled('cant_make') && RSL_Mail_Texts::enabled('ref_jobs'));
$sw = RSL_Mail_Texts::save_switches(array('fixtures' => '1', 'bogus' => '1'));
$check('save_switches(): only known keys, a box left out is off', $sw === array('fixtures' => 1, 'cant_make' => 0, 'ref_jobs' => 0)
    && get_option(RSL_Mail_Texts::SWITCH_OPTION) === $sw && RSL_Mail_Texts::enabled('fixtures') && !RSL_Mail_Texts::enabled('cant_make') && !RSL_Mail_Texts::enabled('ref_jobs'));
delete_option(RSL_Mail_Texts::SWITCH_OPTION);

// --- 3. Every email in every preview shape (made-up data) --------------------------------------
$bad = array();
foreach ($emails as $key => $e) {
    foreach (RSL_Mail_Texts::shapes($key) as $shape => $label) {
        $s = RSL_Mail_Texts::sample($key, $shape);
        if ($s['subject'] === '' || strpos($s['body'], "Hi Alex,\n\n") !== 0 || substr($s['body'], -strlen("— Reds Social League\n")) !== "— Reds Social League\n"
            || preg_match('/\{[a-z_]+\}/', $s['subject'] . $s['body']) || strpos($s['body'], "\n\n\n") !== false) {
            $bad[] = "$key/$shape";
        }
    }
}
$check('every email renders in every shape: a subject, the greeting and sign-off, nothing left unfilled', !$bad, implode(', ', $bad));
$cap = RSL_Mail_Texts::sample('fx_game', 'captain')['body'];
$player = RSL_Mail_Texts::sample('fx_game', 'player')['body'];
$check('the Captain shape has the teammates not cleared and the two-games line; the Player shape the rego line and the opt-out line',
    strpos($cap, 'Not cleared to play yet: Priya and Sam.') !== false && strpos($cap, 'Block Party asked for two games on ') !== false
    && strpos($player, 'You\'re not cleared to play yet.') !== false && strpos($player, 'Don\'t want this weekly email?') !== false && strpos($cap, 'Don\'t want this weekly email?') === false);
RSL_Mail_Texts::save_email('fx_game', 'Custom {team}', '');
$check('a sample shows the saved wording', RSL_Mail_Texts::sample('fx_game', 'player')['subject'] === 'Custom Block Party');
RSL_Mail_Texts::reset_email('fx_game');
$jobs = RSL_Mail_Texts::sample('ref_jobs_open', 'none')['body'];
$check('the Nothing open shape says so, and never that jobs are open', strpos($jobs, 'The jobs you can claim that night are all taken.') !== false && stripos($jobs, 'open') === false);

$typed = RSL_Mail_Texts::sample('fx_game', 'player', 'Alex', array('emails' => array('fx_game' => array('subject' => 'Typed {team}', 'body' => "Typed body for {team}.\n\n{money_line}"))));
$check('a preview of typed wording uses it, and saves nothing', $typed['subject'] === 'Typed Block Party' && strpos($typed['body'], "Hi Alex,\n\nTyped body for Block Party.") === 0
    && !RSL_Mail_Texts::is_customised('fx_game') && RSL_Mail_Texts::sample('fx_game', 'player')['subject'] !== 'Typed Block Party', $typed['subject']);
$typed = RSL_Mail_Texts::sample('fx_game', 'player', 'Alex', array('lines' => array('opt_out' => 'Typed opt-out: {email_settings}')));
$check('...and so does a typed line, inside the email', strpos($typed['body'], 'Typed opt-out: ' . RSL_Portal::url() . '#rsl-emails') !== false && !RSL_Mail_Texts::line_customised('opt_out'));

// --- 4a. Every line's one-line preview ----------------------------------------------------------
$bad = array();
foreach ($lines as $key => $l) {
    $s = RSL_Mail_Texts::line_sample($key);
    if (trim($s) === '' || preg_match('/\{[a-z_]+\}/', $s)) {
        $bad[] = "$key: $s";
    }
}
$check('every line reads as a sentence filled with sample values (an empty value shown in brackets), nothing left unfilled', !$bad, implode(' | ', $bad));
$cut = RSL_Mail_Texts::line_sample('cutoff_passed_player');
$check('a line the samples never choose still reads with real values (the cut-off passed: the late fee)', strpos($cut, 'Can\'t make it? Tell your captain now.') === 0
    && preg_match('/\$\d/', $cut), $cut);
$check('a typed line previews with the same values, saving nothing', RSL_Mail_Texts::line_sample('money_owing', 'Pay {owing}, {team}.') === 'Pay ' . RSL_Payments::money(2 * (float) RSL_Payments::settings()['game_fee']) . ', Block Party.'
    && !RSL_Mail_Texts::line_customised('money_owing'), RSL_Mail_Texts::line_sample('money_owing', 'Pay {owing}, {team}.'));

// --- 3. Social League > Emails: RSL_Admin_Emails::process() ------------------------------------
$mk = function ($tag, $role = 'subscriber', $first = '') use ($suffix, &$users) {
    $u = wp_insert_user(array('user_login' => "rslmt-$tag-$suffix", 'user_email' => "rslmt-$tag-$suffix@example.test", 'user_pass' => wp_generate_password(),
        'display_name' => "RSLMT $tag $suffix", 'role' => $role));
    if (is_wp_error($u)) {
        throw new Exception("Couldn't make the test account $tag: " . $u->get_error_message());
    }
    $users[] = $u;
    if ($first !== '') {
        update_user_meta($u, 'first_name', $first);
    }
    return $u;
};
$admin = $mk('admin', 'administrator', 'Adair');
$la = $mk('la', 'subscriber', 'Lumi');
(new WP_User($la))->add_role(RSL_Access::ROLE);
$member = $mk('member');
$notice = function () {
    $n = get_transient(RSL_Admin::NOTICE_PREFIX . get_current_user_id());
    delete_transient(RSL_Admin::NOTICE_PREFIX . get_current_user_id());
    return is_array($n) ? $n : array('type' => '', 'message' => '');
};
$draft = function () {
    return get_transient(RSL_Admin_Emails::DRAFT_PREFIX . get_current_user_id());
};
$post = function ($as, $fields, $nonce = null) {
    wp_set_current_user($as);
    delete_transient(RSL_Admin_Emails::DRAFT_PREFIX . $as);
    return RSL_Admin_Emails::process(array_merge(array('rsl_nonce' => $nonce === null ? wp_create_nonce(RSL_Admin_Emails::ACTION) : $nonce), $fields));
};
$base = admin_url('admin.php?page=' . RSL_Admin_Emails::PAGE);

$to = $post($admin, array('do' => 'save_email', 'key' => 'fx_game', 'subject' => 'Admin {team}', 'body' => $emails['fx_game']['body']));
$n = $notice();
$check('an administrator saves an email: the notice, back to its card', RSL_Mail_Texts::wording('fx_game')['subject'] === 'Admin {team}' && $n['type'] === 'success'
    && $n['message'] === 'The “One game” email is saved.' && $to === $base . '#email-fx_game', $to . ' | ' . $n['message']);
$post($la, array('do' => 'save_email', 'key' => 'fx_game', 'subject' => 'League admin {team}', 'body' => ''));
$n = $notice();
$check('a Social League admin saves too (the menu and every action are RSL_Access::CAP)', RSL_Access::can($la) && RSL_Mail_Texts::wording('fx_game')['subject'] === 'League admin {team}'
    && $n['type'] === 'success', $n['message']);
$before = get_option(RSL_Mail_Texts::TEXT_OPTION, array());
$to = $post($member, array('do' => 'save_email', 'key' => 'fx_game', 'subject' => 'Member {team}', 'body' => ''));
$n = $notice();
$check('a member is refused with the security sentence, and nothing changes', $n['type'] === 'error' && $n['message'] === 'Security check failed — please try again.'
    && get_option(RSL_Mail_Texts::TEXT_OPTION, array()) === $before && $to === $base, $n['message']);
$post($admin, array('do' => 'save_email', 'key' => 'fx_game', 'subject' => 'Stale {team}', 'body' => ''), 'not-a-nonce');
$n = $notice();
$check('a stale nonce is refused the same way', $n['message'] === 'Security check failed — please try again.' && get_option(RSL_Mail_Texts::TEXT_OPTION, array()) === $before);
$to = $post($admin, array('do' => 'save_email', 'key' => 'fx_game', 'subject' => 'Bad {opponnent}', 'body' => "Typed body\n\nmore {money_line} here"));
$n = $notice();
$d = $draft();
$check('a refused save: nothing written, the notice, and the draft keeps what was typed with the plain sentences',
    get_option(RSL_Mail_Texts::TEXT_OPTION, array()) === $before && $n['type'] === 'error' && $n['message'] === 'The “One game” email wasn\'t saved. The reason is in red on its card.'
    && is_array($d) && $d['kind'] === 'email' && $d['key'] === 'fx_game' && $d['subject'] === 'Bad {opponnent}' && $d['body'] === "Typed body\n\nmore {money_line} here" && empty($d['preview'])
    && in_array('{opponnent} isn\'t something the One game email can fill in. The ones it can use are listed beside the message.', $d['problems'], true)
    && in_array('{money_line} only works on a line of its own.', $d['problems'], true) && $to === $base . '#email-fx_game', wp_json_encode($d));
wp_set_current_user($admin);
$page = RSL_Admin_Emails::page_html();
$first_page = $page; // the screen's script is printed once a request, so this first view has it (checked in part 4)
$check('...the screen shows the sentences in red on that card and puts the typed text back in its boxes',
    strpos($page, '<strong>This wasn\'t saved:</strong>') !== false && strpos($page, esc_html('{opponnent} isn\'t something the One game email can fill in.')) !== false
    && strpos($page, 'name="subject" value="Bad {opponnent}"') !== false && $draft() === false);
$check('...once: the next view shows the saved wording again', strpos(RSL_Admin_Emails::page_html(), 'name="subject" value="Bad {opponnent}"') === false);
$post($admin, array('do' => 'preview', 'kind' => 'email', 'key' => 'fx_sit', 'subject' => 'Previewed {team}', 'body' => "Previewed body for {team}.\n\n{money_line}"));
$d = $draft();
$check('Preview what I typed saves nothing and keeps the text as a preview draft', !RSL_Mail_Texts::is_customised('fx_sit') && is_array($d) && !empty($d['preview']) && $d['problems'] === array()
    && get_option(RSL_Mail_Texts::TEXT_OPTION, array()) === $before);
$page = RSL_Admin_Emails::page_html();
$check('...the screen opens that card\'s preview of what was typed (not saved), with the sample data', strpos($page, 'Preview of what you typed (not saved)') !== false
    && strpos($page, esc_html('Previewed Block Party')) !== false && strpos($page, '<details class="rsl-em-preview" open>') !== false);
$post($admin, array('do' => 'preview', 'kind' => 'email', 'key' => 'fx_sit', 'subject' => '{games}', 'body' => ''));
$d = $draft();
$check('a preview with a problem shows the problem and no preview', is_array($d) && in_array('{games} isn\'t something the Sits out email can fill in. The ones it can use are listed beside the message.', $d['problems'], true));
$page = RSL_Admin_Emails::page_html();
$check('...this can\'t be previewed yet', strpos($page, '<strong>This can\'t be previewed yet:</strong>') !== false && strpos($page, 'Preview of what you typed (not saved)') === false);
$post($admin, array('do' => 'save_email', 'key' => 'fx_week_off', 'subject' => "Team\\'s week {team}", 'body' => "<script>alert(1)</script>Week off for {team}.\n\n<b>bold</b> {team_page}"));
$w = RSL_Mail_Texts::wording('fx_week_off');
$check('typed text is unslashed, then stripped of tags (plain text only)', $w['subject'] === 'Team\'s week {team}' && strpos($w['body'], '<') === false
    && strpos($w['body'], 'alert(1)') === false && strpos($w['body'], 'Week off for {team}.') === 0 && strpos($w['body'], 'bold {team_page}') !== false, wp_json_encode($w));
$to = $post($admin, array('do' => 'reset_email', 'key' => 'fx_week_off'));
$n = $notice();
$check('Reset to built-in', !RSL_Mail_Texts::is_customised('fx_week_off') && $n['message'] === 'The “Week off” email is back to the built-in wording.' && $to === $base . '#email-fx_week_off');
$post($admin, array('do' => 'save_email', 'key' => 'fx_late', 'subject' => $emails['fx_late']['subject'], 'body' => $emails['fx_late']['body']));
$n = $notice();
$check('saving the built-in wording unchanged stores nothing and says so', !RSL_Mail_Texts::is_customised('fx_late')
    && $n['message'] === 'The “Joined after the draw” email is the same as the built-in wording, so the built-in wording is used.', $n['message']);
$post($admin, array('do' => 'save_email', 'key' => 'no_such', 'subject' => 'x', 'body' => 'y'));
$n = $notice();
$check('an email that no longer exists', $n['type'] === 'error' && $n['message'] === 'That email no longer exists. Reload the page.');
// Lines.
$to = $post($admin, array('do' => 'save_line', 'key' => 'money_owing', 'text' => '{team} owes {owing}. Pay soon. {pay_how}'));
$n = $notice();
$check('a line saved through the screen', RSL_Mail_Texts::line_customised('money_owing') && $n['message'] === 'The line “Owes money, no draw to come” is saved.' && $to === $base . '#line-money_owing');
$post($admin, array('do' => 'save_line', 'key' => 'money_owing', 'text' => '{team} owes {owing}. {rego_line}'));
$d = $draft();
$check('a refused line keeps its text and sentence', is_array($d) && $d['kind'] === 'line' && $d['text'] === '{team} owes {owing}. {rego_line}'
    && in_array('{rego_line} is a whole line, so it can\'t go in another line.', $d['problems'], true) && RSL_Mail_Texts::line_text('money_owing') === '{team} owes {owing}. Pay soon. {pay_how}');
$post($admin, array('do' => 'preview', 'kind' => 'line', 'key' => 'opt_out', 'text' => 'Typed: {email_settings}'));
$page = RSL_Admin_Emails::page_html();
$check('a line\'s Preview what I typed: filled with the sample values, its group open, nothing saved', !RSL_Mail_Texts::line_customised('opt_out')
    && strpos($page, 'What you typed reads like this (not saved):</strong> ' . esc_html('Typed: ' . RSL_Portal::url() . '#rsl-emails')) !== false
    && strpos($page, '<details class="rsl-em-lines" id="lines-links" open>') !== false);
$post($admin, array('do' => 'reset_line', 'key' => 'money_owing'));
$check('a line reset', !RSL_Mail_Texts::line_customised('money_owing'));
// Switches.
$to = $post($admin, array('do' => 'switches', 'switch' => array('fixtures' => '1', 'ref_jobs' => '1', 'bogus' => '1')));
$n = $notice();
$check('the switches: only known keys, a box left out is off, the notice says each', get_option(RSL_Mail_Texts::SWITCH_OPTION) === array('fixtures' => 1, 'cant_make' => 0, 'ref_jobs' => 1)
    && $n['message'] === 'Switches saved. Weekly fixtures emails: on. Can\'t make it emails: off. Ref jobs emails: on.' && $to === $base . '#switches', $n['message']);
$page = RSL_Admin_Emails::page_html();
$check('...the screen shows each switch as saved, and the cards say whether they are on',
    strpos($page, 'name="switch[fixtures]" value="1" checked=\'checked\'') !== false && strpos($page, 'name="switch[cant_make]" value="1">') !== false
    && strpos($page, 'Part of Can&#039;t make it emails (off)') !== false && strpos($page, 'Part of Weekly fixtures emails (on)') !== false);
delete_option(RSL_Mail_Texts::SWITCH_OPTION);
// Send me a test.
$out_before = (int) $wpdb->get_var("SELECT COUNT(*) FROM " . RSL_Database::table('outbox'));
$captured = array();
$capture = function ($return, $atts) use (&$captured) { $captured[] = $atts; return $return; };
$ok = function () { return true; }; // after the hold's false at 999: "sent", and nothing leaves
add_filter('pre_wp_mail', $capture, 5, 2);
add_filter('pre_wp_mail', $ok, 1000);
add_filter('rsl_mail_club_look', '__return_false');
$filters = array(array('pre_wp_mail', $capture, 5), array('pre_wp_mail', $ok, 1000), array('rsl_mail_club_look', '__return_false', 10));
$admin_email = get_userdata($admin)->user_email;
$to = $post($admin, array('do' => 'test', 'key' => 'fx_game', 'subject' => RSL_Mail_Texts::wording('fx_game')['subject'], 'body' => RSL_Mail_Texts::wording('fx_game')['body'], 'to' => 'someone-else@example.test'));
$n = $notice();
$all_mine = true;
foreach ($captured as $atts) {
    $all_mine = $all_mine && (array) $atts['to'] === array($admin_email) && strpos((string) $atts['subject'], '[Test] ') === 0 && strpos((string) $atts['message'], "Hi Adair,\n\n") === 0;
}
$check('Send me a test: one email per preview, to the signed-in admin\'s own address only (a posted address ignored), [Test], their own first name; nothing queued',
    count($captured) === 2 && $all_mine && $n['type'] === 'success' && $n['message'] === 'Sent 2 test emails to ' . $admin_email . '.'
    && (int) $wpdb->get_var("SELECT COUNT(*) FROM " . RSL_Database::table('outbox')) === $out_before && $draft() === false && $to === $base . '#email-fx_game', $n['message']);
$check('...each names its preview (Player, Captain), from the saved wording', count($captured) === 2 && substr((string) $captured[0]['subject'], -strlen(' (Player)')) === ' (Player)'
    && substr((string) $captured[1]['subject'], -strlen(' (Captain)')) === ' (Captain)' && strpos((string) $captured[0]['subject'], '[Test] League admin Block Party') === 0);
$captured = array();
$post($admin, array('do' => 'test', 'key' => 'fx_off', 'subject' => 'Not saved yet {team}', 'body' => 'Typed but not saved'));
$n = $notice();
$d = $draft();
$check('a test while the boxes hold unsaved text: one email (one preview), the saved wording, and the typed text kept in the boxes',
    count($captured) === 1 && strpos((string) $captured[0]['subject'], '[Test] No league games on ') === 0
    && $n['message'] === 'Sent 1 test email to ' . $admin_email . '. The test used the saved wording, not what is in the boxes now (that isn\'t saved yet).'
    && is_array($d) && $d['subject'] === 'Not saved yet {team}' && $d['problems'] === array() && empty($d['preview']), $n['message']);
delete_transient(RSL_Admin_Emails::DRAFT_PREFIX . $admin);
remove_filter('pre_wp_mail', $ok, 1000);
$post($admin, array('do' => 'test', 'key' => 'ref_jobs_open'));
$n = $notice();
$check('a test that can\'t be sent says why', $n['type'] === 'error' && strpos($n['message'], 'The test emails couldn\'t be sent: ') === 0, $n['message']);
RSL_Mail_Texts::save_switches(array('fixtures' => '1', 'ref_jobs' => '1'));
add_filter('pre_wp_mail', $ok, 1000);
$post($admin, array('do' => 'test', 'key' => 'cm_back_on'));
$n = $notice();
$check('a test of an email that is switched off says nobody else gets it', $n['message'] === 'Sent 2 test emails to ' . $admin_email . '. This email is switched off, so nobody else gets it.', $n['message']);
delete_option(RSL_Mail_Texts::SWITCH_OPTION);
foreach ($filters as $f) {
    remove_filter($f[0], $f[1], $f[2]);
}
$filters = array();

// --- 4. The screen ---------------------------------------------------------------------------
wp_set_current_user($admin);
$page = RSL_Admin_Emails::page_html();
$missing = array();
foreach ($emails as $key => $e) {
    if (strpos($page, 'id="email-' . $key . '"') === false) { $missing[] = "email $key"; }
}
foreach ($lines as $key => $l) {
    if (strpos($page, 'id="line-' . $key . '"') === false) { $missing[] = "line $key"; }
}
$check('the screen: a card for every email and every line', !$missing, implode(', ', $missing));
// The screen's own fixed sentences are written into its HTML as they are (apostrophes unescaped).
$check('the one line about the league\'s other emails', strpos($page, 'The league\'s other emails (free agents, placement, invites, approvals and the league contacts\' can\'t-make-it notice) aren\'t editable here yet.') !== false);
$check('the switches, each with its sentence, and what switching does', strpos($page, 'id="switches"') !== false
    && strpos($page, esc_html(RSL_Mail_Texts::switches()['fixtures']['words'])) !== false
    && strpos($page, 'Switching one off stops it from then on. Switching it back on doesn\'t send what was missed: it starts with the next change or the next night published.') !== false);
$a = strpos($page, 'id="email-fx_game"');
$fxg = substr($page, $a, strpos($page, 'id="email-fx_double"') - $a);
$check('a card: who and when, its placeholders with their meanings, a whole line linked to its lines, the built-in wording, the buttons',
    strpos($fxg, esc_html($emails['fx_game']['to'])) !== false && strpos($fxg, esc_html($emails['fx_game']['when'])) !== false
    && strpos($fxg, 'Placeholders this email can use') !== false && strpos($fxg, '<code>{opponent}</code></dt><dd>' . esc_html(RSL_Mail_Texts::placeholders()['opponent'])) !== false
    && strpos($fxg, '<code>{money_line}</code></dt><dd>A whole line, on a line of its own: <a href="#line-money_owing">') !== false
    && strpos($fxg, '<pre>' . esc_html($emails['fx_game']['body']) . '</pre>') !== false && strpos($fxg, 'Use the built-in wording') !== false
    && strpos($fxg, 'value="save_email"') !== false && strpos($fxg, 'value="preview"') !== false && strpos($fxg, 'value="test"') !== false && strpos($fxg, 'value="reset_email"') !== false
    && strpos($fxg, 'maxlength="150"') !== false && strpos($fxg, 'customised') !== false);
$check('...and its previews, one per shape (Player, Captain), from the sample data', strpos($fxg, '<h4>Player</h4>') !== false && strpos($fxg, '<h4>Captain</h4>') !== false
    && strpos($fxg, esc_html(RSL_Mail_Texts::sample('fx_game', 'captain')['subject'])) !== false);
$check('the forms post to admin-post with the action and a nonce', substr_count($page, 'name="action" value="' . RSL_Admin_Emails::ACTION . '"') === count($emails) + count($lines) + 1
    && strpos($page, 'name="rsl_nonce" value="' . wp_create_nonce(RSL_Admin_Emails::ACTION) . '"') !== false);
$check('the script sets value and open only (no innerHTML), printed once a request', strpos($first_page, 'innerHTML') === false && strpos($page, 'innerHTML') === false
    && substr_count($first_page, 'el.value = fill[n]') === 1 && strpos($page, 'el.value = fill[n]') === false);
wp_set_current_user($member);
$check('a member gets nothing', RSL_Admin_Emails::page_html() === '');
RSL_Mail_Texts::reset_email('fx_game');

// --- 5. Source check -------------------------------------------------------------------------------
$src = '';
foreach (array('class-rsl-mail-texts.php', 'class-rsl-fixture-mail.php', 'class-rsl-admin-emails.php') as $f) {
    $src .= (string) file_get_contents(RSL_PLUGIN_DIR . 'includes/' . $f);
}
$check('no wp_mail( and no manage_options in the new files', strpos($src, 'wp_mail(') === false && strpos($src, 'manage_options') === false);
$css = RSL_Admin_Emails::styles();
$check('the Emails screen\'s stylesheet has no apostrophe (a single-quoted PHP string)', strpos($css, '\'') === false && strpos($css, '.rsl-em-card') !== false);
$menu_src = (string) file_get_contents(RSL_PLUGIN_DIR . 'includes/class-rsl-admin-emails.php');
$check('the menu: Social League > Emails at admin_menu 28 (after Team Balances, before League admins), capability RSL_Access::CAP',
    strpos($menu_src, "add_submenu_page(RSL_Admin::PAGE, 'Emails', 'Emails', RSL_Access::CAP, self::PAGE") !== false && strpos($menu_src, "add_action('admin_menu', array(\$this, 'menu'), 28)") !== false);
// 0.26.0: wording saved for the old owing limit is never used, and the upgrade drops it once.
update_option(RSL_Mail_Texts::TEXT_OPTION, array(
    'emails' => array('fx_owing' => array('subject' => '', 'body' => "{team} owed more than {max_owing}.\n\n{owing_line}"), 'fx_game' => array('subject' => 'Kept: {round}', 'body' => '')),
    'lines' => array('money_over' => '{team} owes {owing}, so pay at least {pay_needed}. {pay_how}', 'owing_paid' => 'It is within the limit now.', 'pay_online' => 'Pay on the team page, kept.'),
), false);
$check('saved wording holding a value 0.26.0 removed is not used: the built-in text is',
    RSL_Mail_Texts::wording('fx_owing')['body'] === RSL_Mail_Texts::emails()['fx_owing']['body'] && RSL_Mail_Texts::line_text('money_over') === RSL_Mail_Texts::lines()['money_over']['text']
    && RSL_Mail_Texts::stale('a {pay_needed} b') && !RSL_Mail_Texts::stale('{team} owes {owing}') && RSL_Mail_Texts::wording('fx_game')['subject'] === 'Kept: {round}');
$sample_owing = RSL_Mail_Texts::sample('fx_owing', 'player', 'Alex');
$check('...so no owing email can print a brace or the old limit', strpos($sample_owing['body'], '{') === false && stripos($sample_owing['body'], 'max_owing') === false);
$dropped = RSL_Mail_Texts::forget_owing_wording();
$left = get_option(RSL_Mail_Texts::TEXT_OPTION, array());
$check('the upgrade drops the wording saved for the owing email and lines, and keeps every other saved text', $dropped === 3 && !isset($left['emails']['fx_owing'])
    && !isset($left['lines']['money_over']) && !isset($left['lines']['owing_paid']) && $left['emails']['fx_game']['subject'] === 'Kept: {round}'
    && $left['lines']['pay_online'] === 'Pay on the team page, kept.' && RSL_Mail_Texts::forget_owing_wording() === 0);
$check('...and it is a once-only step of the schema 16 upgrade', strpos((string) file_get_contents(RSL_PLUGIN_DIR . 'includes/class-rsl-database.php'), "!get_option('rsl_owing_wording_16')") !== false);
delete_option(RSL_Mail_Texts::TEXT_OPTION);

} catch (Throwable $t) {
    $fails++;
    echo 'FAIL: threw ' . get_class($t) . ': ' . $t->getMessage() . ' (line ' . $t->getLine() . ")\n";
} finally {
    wp_set_current_user(0);
    foreach ($filters as $f) {
        remove_filter($f[0], $f[1], $f[2]);
    }
    foreach ($saved as $opt => $value) {
        if ($value === '__unset__') { delete_option($opt); } else { update_option($opt, $value, false); }
    }
    rsl_dev_delete_users($users);
    rsl_dev_release_mail($hold);
}
echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
