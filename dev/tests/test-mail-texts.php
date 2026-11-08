<?php
/**
 * The wording registry (0.24.0, RSL_Mail_Texts): every email and line has a group, a label,
 * a when and built-in wording that passes problems() with its own lists, every line placeholder
 * an email takes has lines that fill it and every line is used in an email; save_email() /
 * save_line() (read back by render() and line(), wording identical to the built-in stored as '',
 * each refusal with nothing written, an unknown key), reset_email() / reset_line(), the
 * switches (only known keys, missing = on); every email in every preview shape from the sample
 * data (greeting, sign-off, nothing left unfilled, the captain's lines, saved wording shown);
 * and a source check: no wp_mail( and no manage_options in the new files.
 *
 *   wp eval-file dev/tests/test-mail-texts.php
 *
 * Writes only the wording and switch options, and puts them back exactly.
 */

if (!defined('WP_CLI') || !WP_CLI || (wp_get_environment_type() === 'production' && !getenv('RSL_DEV'))) {
    exit("Local copy only: run with wp eval-file, with RSL_DEV=1 set (docker exec -e RSL_DEV=1 ...).\n");
}

$fails = 0;
$check = function ($label, $ok, $detail = '') use (&$fails) {
    if (!$ok) { $fails++; }
    echo ($ok ? "OK: $label\n" : "FAIL: $label" . ($detail !== '' ? " — $detail" : '') . "\n");
};
$saved = array(
    RSL_Mail_Texts::TEXT_OPTION => get_option(RSL_Mail_Texts::TEXT_OPTION, '__unset__'),
    RSL_Mail_Texts::SWITCH_OPTION => get_option(RSL_Mail_Texts::SWITCH_OPTION, '__unset__'),
);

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

// --- 5. Source check -------------------------------------------------------------------------------
$src = '';
foreach (array('class-rsl-mail-texts.php', 'class-rsl-fixture-mail.php') as $f) {
    $src .= (string) file_get_contents(RSL_PLUGIN_DIR . 'includes/' . $f);
}
$check('no wp_mail( and no manage_options in the new files', strpos($src, 'wp_mail(') === false && strpos($src, 'manage_options') === false);

} catch (Throwable $t) {
    $fails++;
    echo 'FAIL: threw ' . get_class($t) . ': ' . $t->getMessage() . ' (line ' . $t->getLine() . ")\n";
} finally {
    foreach ($saved as $opt => $value) {
        if ($value === '__unset__') { delete_option($opt); } else { update_option($opt, $value, false); }
    }
}
echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
