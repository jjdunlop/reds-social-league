<?php
/**
 * The fixtures emails (0.24.0, RSL_Fixture_Mail and the wording registry RSL_Mail_Texts).
 *
 * Pure (no database; also standalone): fingerprint(), base_kind() (every rule in order),
 * decide() (every row of the spec's table, the flag rows' order), wording_for() (every row, the
 * opt-out on each weekly kind, owing, cm_out and the captain never stopped, an opted-out reader
 * never told about an email they never got), cutoff_choice(), money_choice(), owing_choice(),
 * next_draw() (published ahead and out of order, byes and finals skipped, a draw
 * date passed, a night before today), now_choice(), delay_for(), wait_words(), join_words() /
 * or_words(), RSL_Rego::offer_kind(), RSL_Mail_Texts::fill() (empty lines, an empty team page
 * with its label, braces in a value, a line value never re-scanned, newlines) and problems()
 * (each sentence), every built-in text passing problems() with its own lists, and no built-in
 * text saying "this week".
 *
 * Database: a season of nights from two days ahead, one throwaway venue with four courts,
 * twelve throwaway teams and @example.test accounts with a club profile, refs and supervisors.
 * Publish (the asks, the event with the hold lifted, nothing at once, a second Publish), the
 * first run (one row per current member, keys, priorities, what the bodies say, the button,
 * the fixtures line, privacy, no home or away, a second run queues nothing), every kind (sits
 * out with the counts, week off, owing, joined after the draw, no division games, two games,
 * finals), clearance and the rego line, money, the opt-out and the league page's Emails card (a
 * registered player's weekly tick, an unregistered supervisor's ref jobs tick above the register
 * form, a save changing only what the form showed), the Fixtures screen's line (before the run,
 * after it, after changes), a late joiner and a team approved
 * after Publish, unpublish inside the window, remakes (v2 to the teams that changed, before the
 * change, an unsent row withdrawn, A to B to A), can't make it (both teams, the told line over a
 * split run, handled, withdrawn before and after, a double-header both ways, both teams pulling
 * out, both opponents of a double-header, the league giving the other team another game), the
 * league contacts' notice, the team page's confirm and the flash, check_publish()'s new refusal,
 * a night taken down (the sweep, the hour, being changed, back up unchanged and changed), a bye
 * after the emails, a night removed and a renumbering, ref jobs (who gets which lines, nothing
 * open, a republish, a season that isn't current and the catch-up), the switches, the hold and
 * its release, the catch-up and pruning, the time budget (also under WP-cron), baseline(), and
 * a night that has started (nothing, and called off). Review fixes: the take-back window held
 * against a sooner run, the unpublish withdrawing at once (a ref jobs email withdrawn goes again),
 * a waiting ref jobs email switched off, baseline() never settling a night still to be emailed,
 * called off withdrawing an unsent row, a started night with no state promising nothing, the team
 * name rule and an address as a first name, the game lines' builds, the plural no-late-fee line,
 * Left out for owing with nothing owed, and another game promised only before the start. The
 * sign-up season is pinned to the copy's own, so the rego checks read the same on every copy.
 *
 *   wp eval-file dev/tests/test-fixture-mail.php
 *   php dev/tests/test-fixture-mail.php        (standalone: the pure part only)
 *
 * Throwaway @example.test users, teams, venues, nights and options only; cleans up.
 */

if (!defined('ABSPATH')) {
    // Standalone: plain PHP from the command line, no WordPress; the pure part only.
    if (PHP_SAPI !== 'cli') {
        exit;
    }
    define('ABSPATH', __DIR__ . '/');
    require_once __DIR__ . '/../../includes/class-rsl-mail-texts.php';
    require_once __DIR__ . '/../../includes/class-rsl-fixture-mail.php';
    require_once __DIR__ . '/../../includes/class-rsl-rego.php';
    $standalone = true;
} elseif (!defined('WP_CLI') || !WP_CLI || (wp_get_environment_type() === 'production' && !getenv('RSL_DEV'))) {
    exit("Local copy only: run with wp eval-file, with RSL_DEV=1 set (docker exec -e RSL_DEV=1 ...), or standalone with php.\n");
} else {
    $standalone = false;
}

$fails = 0;
$hold = null;
if (!$standalone) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    require_once dirname(__DIR__) . '/lib-profile.php';
    require_once dirname(__DIR__) . '/lib-mail-stop.php';
    $suffix = time();
    $hold = rsl_dev_hold_mail($suffix);
}
$check = function ($label, $ok, $detail = '') use (&$fails, $hold) {
    if ($hold) {
        rsl_dev_park_mail($hold);
    }
    if (!$ok) { $fails++; }
    echo ($ok ? "OK: $label\n" : "FAIL: $label" . ($detail !== '' ? " — $detail" : '') . "\n");
};

// =====================================================================================
// Pure
// =====================================================================================
$FM = 'RSL_Fixture_Mail';
$g = function ($start, $court, $opp, $off = '', $name = '') {
    return array('start' => $start, 'court_id' => $court, 'court' => 'Court ' . $court, 'venue_id' => 1, 'venue' => 'Hall',
        'opp' => $opp, 'opp_name' => $name !== '' ? $name : 'Team ' . $opp, 'off' => $off);
};
$with = function ($game, $off) { $game['off'] = $off; return $game; };
$g1 = $g('19:00', 1, 7);
$g2 = $g('20:00', 2, 8);

// 1. fingerprint()
$fp = RSL_Fixture_Mail::fingerprint('regular', array($g1, $g2), 'double');
$check('fingerprint: the order of the games doesn\'t matter', $fp === RSL_Fixture_Mail::fingerprint('regular', array($g2, $g1), 'double'));
$renamed = $g1;
$renamed['opp_name'] = 'Renamed';
$renamed['court'] = 'Renamed court';
$check('fingerprint: an opponent\'s id, not its name (a rename sends nothing)', $fp === RSL_Fixture_Mail::fingerprint('regular', array($renamed, $g2), 'double')
    && $fp !== RSL_Fixture_Mail::fingerprint('regular', array($g('19:00', 1, 9), $g2), 'double'));
$check('fingerprint: an off flag changes it', $fp !== RSL_Fixture_Mail::fingerprint('regular', array($with($g1, 'theirs'), $g2), 'double'));
$check('fingerprint: with no game, the kind changes it; with games, the kind isn\'t in it',
    RSL_Fixture_Mail::fingerprint('regular', array(), 'sit') !== RSL_Fixture_Mail::fingerprint('regular', array(), 'week_off')
    && RSL_Fixture_Mail::fingerprint('regular', array($g1), 'game') === RSL_Fixture_Mail::fingerprint('regular', array($g1), 'game_off'));
$check('fingerprint: the night type changes it', $fp !== RSL_Fixture_Mail::fingerprint('finals', array($g1, $g2), 'double'));
$check('fingerprint: money and labels aren\'t inputs (three arguments: type, games, base)', (new ReflectionMethod('RSL_Fixture_Mail', 'fingerprint'))->getNumberOfParameters() === 3);

// 2. base_kind()
$bk = function ($games, $f = array()) { return RSL_Fixture_Mail::base_kind($games, $f); };
$all = array('finals' => true, 'cant' => true, 'week_off' => true, 'unpaid' => true, 'late' => 'draw', 'no_games' => true);
$check('base_kind: one game, two games', $bk(array($g1)) === 'game' && $bk(array($g1, $g2)) === 'double');
$check('base_kind: every game off its own can\'t-make-it is pulled_out', $bk(array($with($g1, 'mine'), $with($g2, 'mine'))) === 'pulled_out');
$check('base_kind: a double-header with one game off the other team\'s is game_off, never double', $bk(array($with($g1, 'theirs'), $g2)) === 'game_off'
    && $bk(array($with($g1, 'theirs'))) === 'game_off');
$check('base_kind: a finals night with no game is none, even with an unpaid record, a week off or a can\'t-make-it', $bk(array(), $all) === 'none');
$check('base_kind: no game and a live can\'t-make-it is out (never sit), ahead of a week off', $bk(array(), array_merge($all, array('finals' => false))) === 'out');
$check('base_kind: a week off beats owing; owing beats late; late beats no games', $bk(array(), array('week_off' => true, 'unpaid' => true, 'late' => 'night')) === 'week_off'
    && $bk(array(), array('unpaid' => true, 'late' => 'draw', 'no_games' => true)) === 'owing' && $bk(array(), array('late' => 'draw', 'no_games' => true)) === 'late');
$check('base_kind: no games in the division, else sits out', $bk(array(), array('no_games' => true)) === 'no_games' && $bk(array(), array()) === 'sit');
$check('base_kind: games win over every no-game reason', $bk(array($g1), $all) === 'game');

// 3. decide()
$snap = function ($games, $base = null) use ($bk) {
    $base = $base !== null ? $base : $bk($games);
    return array('games' => $games, 'base' => $base, 'fp' => RSL_Fixture_Mail::fingerprint('regular', $games, $base));
};
$prev = function ($s, $told = 'v') { return array('v' => 1, 'fp' => $s['fp'], 'base' => $s['base'], 'told' => $told, 'games' => $s['games']); };
$d = function ($p, $n) { $r = RSL_Fixture_Mail::decide($p, $n); return $r === null ? 'null' : $r['kind'] . ($r['lead'] !== '' ? '/' . $r['lead'] : '') . ($r['back'] !== '' ? '/' . $r['back'] : ''); };
$on1 = $snap(array($g1));
$check('decide: nothing before, base none: nothing; anything else: first', $d(null, $snap(array(), 'none')) === 'null' && $d(null, $on1) === 'first' && $d(null, $snap(array(), 'sit')) === 'first');
$check('decide: told, same fingerprint: nothing', $d($prev($on1), $on1) === 'null');
$r = RSL_Fixture_Mail::decide($prev($on1), $snap(array($with($g1, 'theirs'))));
$check('decide: a flag to theirs is game_off, naming that game', $r['kind'] === 'game_off' && $r['moved'] === array(RSL_Fixture_Mail::game_key($g1)));
$check('decide: a flag to mine is pulled_out', $d($prev($on1), $snap(array($with($g1, 'mine')))) === 'pulled_out');
$check('decide: theirs back to nothing is back_on them; mine back is back_on us', $d($prev($snap(array($with($g1, 'theirs')))), $on1) === 'back_on/them'
    && $d($prev($snap(array($with($g1, 'mine')))), $on1) === 'back_on/us');
$check('decide: flags moving both ways (one off, another back on) is changed',
    $d($prev($snap(array($g1, $with($g2, 'theirs')))), $snap(array($with($g1, 'theirs'), $g2))) === 'changed/changed');
$check('decide: mine to theirs (the first of two teams out taking it back), with another game back on, is game_off',
    $d($prev($snap(array($with($g1, 'mine'), $with($g2, 'mine')))), $snap(array($with($g1, 'theirs'), $g2))) === 'game_off');
$check('decide: theirs to mine (the second team out) is pulled_out', $d($prev($snap(array($with($g1, 'theirs')))), $snap(array($with($g1, 'mine')))) === 'pulled_out');
$check('decide: other games, or no game where there was one, is changed', $d($prev($on1), $snap(array($g2))) === 'changed/changed'
    && $d($prev($on1), $snap(array(), 'sit')) === 'changed/changed' && $d($prev($snap(array(), 'sit')), $snap(array(), 'week_off')) === 'changed/changed');
$check('decide: told being changed, same fingerprint: back_same; different: changed', $d($prev($on1, 'redoing'), $on1) === 'back_same'
    && $d($prev($on1, 'redoing'), $snap(array($g2))) === 'changed/changed');
$check('decide: told off, base none: nothing; else changed with the back lead', $d($prev($on1, 'off'), $snap(array(), 'none')) === 'null'
    && $d($prev($on1, 'off'), $on1) === 'changed/back');

// 4. wording_for()
$w = function ($kind, $base, $had, $opted, $team) { return RSL_Fixture_Mail::wording_for($kind, $base, $had, $opted, $team); };
$firsts = array('game' => 'fx_game', 'double' => 'fx_double', 'sit' => 'fx_sit', 'week_off' => 'fx_week_off', 'owing' => 'fx_owing', 'late' => 'fx_late',
    'no_games' => 'fx_no_games', 'game_off' => 'cm_game_off', 'pulled_out' => 'cm_pulled_out', 'out' => 'cm_out', 'none' => '');
$ok = true;
foreach ($firsts as $base => $key) {
    $ok = $ok && $w('first', $base, false, false, false) === $key;
}
$check('wording_for: a first email is its base kind\'s email; none for none', $ok);
$ok = true;
foreach (array('game', 'double', 'sit', 'week_off', 'late', 'no_games') as $base) {
    $ok = $ok && $w('first', $base, false, true, true) === '';
}
$check('wording_for: the opt-out stops every weekly first email', $ok);
$check('wording_for: owing, out and the can\'t-make-it firsts are never stopped', $w('first', 'owing', false, true, true) === 'fx_owing'
    && $w('first', 'out', false, true, true) === 'cm_out' && $w('first', 'game_off', false, true, true) === 'cm_game_off' && $w('first', 'pulled_out', false, true, true) === 'cm_pulled_out');
$check('wording_for: changed to a reader with an earlier email, and to an opted-out reader whose team was emailed', $w('changed', 'game', true, false, true) === 'fx_changed'
    && $w('changed', 'game', false, true, true) === 'fx_changed');
$check('wording_for: changed to anyone else is the first email (stopped for an opted-out reader of a team never emailed)', $w('changed', 'game', false, false, true) === 'fx_game'
    && $w('changed', 'game', false, true, false) === '' && $w('changed', 'owing', false, true, false) === 'fx_owing');
$check('wording_for: back up unchanged only to readers emailed before; never to an opted-out reader without an earlier email', $w('back_same', 'game', true, false, true) === 'fx_back_same'
    && $w('back_same', 'game', false, false, true) === 'fx_game' && $w('back_same', 'game', false, true, true) === '');
$check('wording_for: back on to a reader emailed before, or opted out on a team emailed; a newcomer gets the first email', $w('back_on', 'game', true, false, true) === 'cm_back_on'
    && $w('back_on', 'game', false, true, true) === 'cm_back_on' && $w('back_on', 'game', false, false, true) === 'fx_game');
$check('wording_for: game off and can\'t play to anyone', $w('game_off', 'game_off', false, true, false) === 'cm_game_off' && $w('pulled_out', 'pulled_out', false, false, false) === 'cm_pulled_out');
$check('wording_for: being changed only to a reader emailed before, never to an opted-out reader', $w('redoing', 'game', true, false, true) === 'fx_redoing'
    && $w('redoing', 'game', false, true, true) === '' && $w('redoing', 'game', false, false, true) === '');
$check('wording_for: off to a reader emailed before, or opted out on a team emailed; nobody else', $w('off', 'game', true, false, true) === 'fx_off'
    && $w('off', 'game', false, true, true) === 'fx_off' && $w('off', 'game', false, true, false) === '' && $w('off', 'game', false, false, true) === '');
$check('switch_for: a version\'s switch follows from its kind', RSL_Fixture_Mail::switch_for('first', 'game') === 'fixtures' && RSL_Fixture_Mail::switch_for('first', 'out') === 'cant_make'
    && RSL_Fixture_Mail::switch_for('changed', 'pulled_out') === 'fixtures' && RSL_Fixture_Mail::switch_for('back_on', 'game') === 'cant_make'
    && RSL_Fixture_Mail::switch_for('off', 'game') === 'fixtures');

// 5. The lines' choices and the other pure helpers.
$check('cutoff_choice: before, after, finals, the captain, no game on', RSL_Fixture_Mail::cutoff_choice(100, 200, 'regular', false, true) === 'cutoff_player'
    && RSL_Fixture_Mail::cutoff_choice(100, 200, 'regular', true, true) === 'cutoff_captain' && RSL_Fixture_Mail::cutoff_choice(300, 200, 'regular', false, true) === 'cutoff_passed_player'
    && RSL_Fixture_Mail::cutoff_choice(300, 200, 'regular', true, true) === 'cutoff_passed_captain' && RSL_Fixture_Mail::cutoff_choice(300, 200, 'finals', true, true) === 'cutoff_finals_captain'
    && RSL_Fixture_Mail::cutoff_choice(100, 200, 'finals', false, true) === 'cutoff_finals_player' && RSL_Fixture_Mail::cutoff_choice(100, 200, 'regular', true, false) === ''
    && RSL_Fixture_Mail::cutoff_choice(100, null, 'regular', false, true) === 'cutoff_player');
$check('money_choice (0.26.0): nothing at 0 or in credit; any debt with a draw to come is pay before the draw; with none, plain owing', RSL_Fixture_Mail::money_choice(0, true) === ''
    && RSL_Fixture_Mail::money_choice(40, true) === '' && RSL_Fixture_Mail::money_choice(-5, true) === 'money_over'
    && RSL_Fixture_Mail::money_choice(-150, true) === 'money_over' && RSL_Fixture_Mail::money_choice(-150, false) === 'money_owing');
$check('owing_choice (0.26.0): still owes (any amount), owes nothing, last, nothing', RSL_Fixture_Mail::owing_choice(150, true) === 'owing_pay' && RSL_Fixture_Mail::owing_choice(5, true) === 'owing_pay'
    && RSL_Fixture_Mail::owing_choice(0, true) === 'owing_paid' && RSL_Fixture_Mail::owing_choice(40, false) === 'owing_last' && RSL_Fixture_Mail::owing_choice(0, false) === '');
$tolerance_words = array();
foreach (RSL_Mail_Texts::emails() as $k => $e) { if (preg_match('/max_owing|pay_needed|limit|tolerance/i', $e['subject'] . ' ' . $e['body'])) { $tolerance_words[] = $k; } }
foreach (RSL_Mail_Texts::lines() as $k => $l) { if (preg_match('/max_owing|pay_needed|limit|tolerance/i', $l['text'])) { $tolerance_words[] = $k; } }
$check('no email can name the tolerance or a limit: pay_needed() and the {max_owing} / {pay_needed} values are gone, and no built-in text has the words',
    !method_exists('RSL_Fixture_Mail', 'pay_needed') && !isset(RSL_Mail_Texts::placeholders()['max_owing']) && !isset(RSL_Mail_Texts::placeholders()['pay_needed'])
    && !$tolerance_words, implode(', ', $tolerance_words));
$today0 = '2030-06-10';
$day = function ($n) use ($today0) { return date('Y-m-d', strtotime($today0 . ' ' . ($n < 0 ? '' : '+') . $n . ' days')); };
$nt = function ($id, $date, $type = 'regular', $published = false) { return (object) array('id' => $id, 'night_date' => $date, 'type' => $type, 'published_at' => $published ? '2030-01-01 00:00:00' : null); };
$nights = array($nt(1, $day(-5)), $nt(2, $day(2), 'regular', true), $nt(3, $day(9)), $nt(4, $day(16), 'bye'), $nt(5, $day(23)), $nt(6, $day(30), 'finals'));
$nd = RSL_Fixture_Mail::next_draw($nights, 2, $today0);
$check('next_draw: the earliest regular night still to be drawn, with its draw date', $nd && $nd['night_id'] === 3 && $nd['date'] === $day(9) && $nd['draw_date'] === $day(3), json_encode($nd));
$nights2 = $nights;
$nights2[2] = $nt(3, $day(9), 'regular', true);
$nd = RSL_Fixture_Mail::next_draw($nights2, 2, $today0);
$check('next_draw: published ahead, the bye skipped', $nd && $nd['night_id'] === 5);
$nights3 = $nights;
$nights3[4] = $nt(5, $day(23), 'regular', true);
$nd = RSL_Fixture_Mail::next_draw($nights3, 5, $today0);
$check('next_draw: Round 5 published before Round 4 points at Round 4, never later', $nd && $nd['night_id'] === 3);
$check('next_draw: none after the last regular night (finals never count); a night before today never next',
    RSL_Fixture_Mail::next_draw(array($nt(1, $day(-5)), $nt(2, $day(2), 'regular', true), $nt(6, $day(30), 'finals')), 2, $today0) === null);
$nd = RSL_Fixture_Mail::next_draw(array($nt(2, $day(2), 'regular', true), $nt(3, $day(3))), 2, $today0);
$check('next_draw: a draw date already passed is \'\'', $nd && $nd['night_id'] === 3 && $nd['draw_date'] === '');
$ok = true;
foreach (array('pulled_out' => 'say_pulled', 'double' => 'say_games', 'game' => 'say_game', 'out' => 'say_out', 'week_off' => 'say_week_off', 'owing' => 'say_owing',
    'late' => 'say_late', 'no_games' => 'say_no_games', 'sit' => 'say_sit', 'none' => 'say_none') as $base => $line) {
    $ok = $ok && RSL_Fixture_Mail::now_choice($base, $base === 'double' ? array($g1, $g2) : array($g1)) === $line;
}
$check('now_choice: each base kind\'s line; game off with one game or more', $ok && RSL_Fixture_Mail::now_choice('game_off', array($g1)) === 'say_game_off'
    && RSL_Fixture_Mail::now_choice('game_off', array($g1, $g2)) === 'say_games');
$check('delay_for: 5 minutes, 1 within 6 hours of the start (local clock), the others', RSL_Fixture_Mail::delay_for('cant_make', 100000 + 7 * 3600, 100000) === 300
    && RSL_Fixture_Mail::delay_for('cant_make', 100000 + 5 * 3600, 100000) === 60 && RSL_Fixture_Mail::delay_for('cant_make', null, 100000) === 300
    && RSL_Fixture_Mail::delay_for('published', 0, 0) === 900 && RSL_Fixture_Mail::delay_for('join', 0, 0) === 120 && RSL_Fixture_Mail::delay_for('games', 0, 0) === 300);
$check('wait_words: 60 a minute, 300 5 minutes, 301 6 minutes, 900 15 minutes', RSL_Fixture_Mail::wait_words(60) === 'a minute' && RSL_Fixture_Mail::wait_words(300) === '5 minutes'
    && RSL_Fixture_Mail::wait_words(301) === '6 minutes' && RSL_Fixture_Mail::wait_words(900) === '15 minutes' && RSL_Fixture_Mail::wait_words(0) === 'a minute');
$check('join_words / or_words', RSL_Fixture_Mail::join_words(array('A')) === 'A' && RSL_Fixture_Mail::join_words(array('A', 'B')) === 'A and B'
    && RSL_Fixture_Mail::join_words(array('A', 'B', 'C')) === 'A, B and C' && RSL_Fixture_Mail::or_words(array('A', 'B')) === 'A or B' && RSL_Fixture_Mail::join_words(array()) === '');

// 6. RSL_Rego::offer_kind()
$check('offer_kind: both, season, year, none (a season rego only while on sale)', RSL_Rego::offer_kind(true, true, true) === 'both' && RSL_Rego::offer_kind(true, true, false) === 'year'
    && RSL_Rego::offer_kind(true, false, true) === 'season' && RSL_Rego::offer_kind(true, false, false) === 'none' && RSL_Rego::offer_kind(false, true, true) === 'year'
    && RSL_Rego::offer_kind(false, false, true) === 'none');

// 7. fill() and problems()
$check('fill: an empty line placeholder takes its line with it', RSL_Mail_Texts::fill("A\n\n{money_line}\n\nB", array(), array('money_line' => '')) === "A\n\nB");
$check('fill: an empty {team_page} takes its line and the Your team page: label above it', RSL_Mail_Texts::fill("A\n\nYour team page:\n{team_page}\n\nB", array('team_page' => ''), array()) === "A\n\nB");
$check('fill: a filled {team_page} stays under its label', RSL_Mail_Texts::fill("A\n\nYour team page:\n{team_page}", array('team_page' => 'https://x.test/t/'), array()) === "A\n\nYour team page:\nhttps://x.test/t/");
$check('fill: a value with braces is never filled again', RSL_Mail_Texts::fill('{team} plays {opponent}', array('team' => '{opponent}', 'opponent' => 'Dig Deep')) === '{opponent} plays Dig Deep');
$check('fill: a line\'s value is never re-scanned', RSL_Mail_Texts::fill("{money_line}", array('team' => 'T'), array('money_line' => '{team} owes')) === '{team} owes');
$check('fill: three or more newlines become two; line endings normalised; trimmed', RSL_Mail_Texts::fill("\r\nA\r\n\r\n\r\n\r\nB\n\n", array(), array()) === "A\n\nB");
$check('fill: a line placeholder written inside a line never shows', RSL_Mail_Texts::fill('x {money_line} y', array(), array('money_line' => 'Owes')) === 'x  y');
$check('fill_subject: values only, whitespace to single spaces', RSL_Mail_Texts::fill_subject("{round},  {team}\n", array('round' => 'Round 3', 'team' => 'T')) === 'Round 3, T');
$this_week = array();
$says_week = function ($text) { return (bool) preg_match('/\b(this|next) week\b/i', $text); }; // "this weekly email" is fine
foreach (RSL_Mail_Texts::emails() as $k => $e) {
    if ($says_week($e['subject'] . ' ' . $e['body'])) {
        $this_week[] = $k;
    }
}
foreach (RSL_Mail_Texts::lines() as $k => $l) {
    if ($says_week($l['text'])) {
        $this_week[] = $k;
    }
}
$check('no built-in text says this week or next week', !$this_week, implode(', ', $this_week));
$fx_game = RSL_Mail_Texts::emails()['fx_game'];
$fx_double = RSL_Mail_Texts::emails()['fx_double'];
$pr = function ($text, $e, $where) { return RSL_Mail_Texts::problems($text, $e['values'], $e['lines'], $e['label'], $where); };
$check('problems: an unknown placeholder, in a plain sentence', $pr("{opponnent} at {time}", $fx_game, 'body')
    === array('{opponnent} isn\'t something the One game email can fill in. The ones it can use are listed beside the message.'));
$check('problems: capitals and spaces are unknown too', count($pr('{Team} and { team }', $fx_game, 'body')) === 2);
$check('problems: a whole line in the subject', in_array('{money_line} is a whole line, so it can\'t go in the subject.', $pr('{money_line} x', $fx_game, 'subject'), true));
$check('problems: several lines in the subject', in_array('{games} runs over several lines, so it can\'t go in the subject.', $pr('{games}', $fx_double, 'subject'), true));
$check('problems: a whole line only works on a line of its own', $pr("Text {money_line}", $fx_game, 'body') === array('{money_line} only works on a line of its own.')
    && $pr("Text\n{money_line}\nMore", $fx_game, 'body') === array());
$check('problems: a whole line inside a line', in_array('{rego_line} is a whole line, so it can\'t go in another line.',
    RSL_Mail_Texts::problems('x {rego_line}', array('team'), array(), 'Owes money', 'line'), true));
$check('problems: a line placeholder this email doesn\'t take is unknown', $pr("{told_line}", $fx_game, 'body')
    === array('{told_line} isn\'t something the One game email can fill in. The ones it can use are listed beside the message.'));
$check('problems: the lengths', $pr(str_repeat('a', 151), $fx_game, 'subject') === array('The subject can be up to 150 characters.')
    && $pr(str_repeat('a', 4001), $fx_game, 'body') === array('The message can be up to 4,000 characters.')
    && RSL_Mail_Texts::problems(str_repeat('a', 601), array(), array(), 'X', 'line') === array('A line can be up to 600 characters.')
    && $pr(str_repeat('a', 150), $fx_game, 'subject') === array());
$check('problems: blank is never refused (it means the built-in wording)', $pr('', $fx_game, 'subject') === array() && $pr("  \n ", $fx_game, 'body') === array());
$bad = array();
$known = array_keys(RSL_Mail_Texts::placeholders());
$fills = array();
foreach (RSL_Mail_Texts::lines() as $k => $l) {
    $fills[$l['fills']] = true;
    if (RSL_Mail_Texts::problems($l['text'], $l['values'], array(), $l['label'], 'line')) {
        $bad[] = 'line ' . $k;
    }
    foreach ($l['values'] as $v) {
        if (!in_array($v, $known, true)) {
            $bad[] = 'line ' . $k . ' value ' . $v;
        }
    }
}
foreach (RSL_Mail_Texts::emails() as $k => $e) {
    if ($pr($e['subject'], $e, 'subject') || $pr($e['body'], $e, 'body')) {
        $bad[] = 'email ' . $k . ': ' . implode(' ', array_merge($pr($e['subject'], $e, 'subject'), $pr($e['body'], $e, 'body')));
    }
    foreach ($e['lines'] as $line_placeholder) {
        if (empty($fills[$line_placeholder])) {
            $bad[] = 'email ' . $k . ' has no line for ' . $line_placeholder;
        }
    }
    foreach ($e['values'] as $v) {
        if (!in_array($v, $known, true)) {
            $bad[] = 'email ' . $k . ' value ' . $v;
        }
    }
}
$check('every built-in email and line passes problems() with its own lists; every placeholder is described; every line placeholder has lines', !$bad, implode('; ', $bad));
$src = RSL_Mail_Texts::line_sources();
$check('the game lines: every value they build leads to them ({still_on}, {also_off}, {was}), and each is listed where it is really used',
    in_array('game_line', $src['still_on'], true) && in_array('game_line_off', $src['also_off'], true) && in_array('game_line', $src['was'], true)
    && in_array('was_no_game', $src['was'], true) && RSL_Mail_Texts::builds('money_owing') === array('money_line')
    && in_array('cm_game_off', RSL_Mail_Texts::used_in('game_line'), true) && in_array('cm_game_off', RSL_Mail_Texts::used_in('game_line_off'), true)
    && in_array('fx_changed', RSL_Mail_Texts::used_in('game_line_pulled'), true) && !in_array('fx_double', RSL_Mail_Texts::used_in('game_line_off'), true)
    && in_array('fx_double', RSL_Mail_Texts::used_in('game_line'), true), json_encode(array(RSL_Mail_Texts::used_in('game_line'), RSL_Mail_Texts::used_in('game_line_off'))));

if ($standalone) {
    echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
    return;
}

// =====================================================================================
// WordPress
// =====================================================================================
global $wpdb;
$season = '2098-mid1';
$outbox = RSL_Database::table('outbox');
$today = current_time('Y-m-d');
$saved = array();
foreach (array(RSL_Seasons::CURRENT_OPTION, RSL_Seasons::SIGNUP_OPTION, RSL_Payments::SETTINGS_OPTION, RSL_Payments::PRODUCT_OPTION, RSL_Rego::PRODUCT_OPTION,
    RSL_Rego::SEASON_PRODUCT_OPTION, RSL_Mail_Texts::SWITCH_OPTION, RSL_Mail_Texts::TEXT_OPTION) as $opt) {
    $saved[$opt] = get_option($opt, '__unset__');
}
// The sign-up season pinned to the copy's own (taken before the test's season is made current), so
// the test's season is never open for sign-up because the copy has no pin: the rego line's checks
// then read the same on every copy.
$signup_pin = RSL_Seasons::signup();
$signup_pin = $signup_pin === $season ? '2097-post' : $signup_pin;
$users = array();
$night_ids = array();
$extra_nights = array();
$filters = array(); // array(hook, callable, priority) taken off by the cleanup
$add_filter = function ($hook, $fn, $priority = 10, $args = 1) use (&$filters) {
    add_filter($hook, $fn, $priority, $args);
    $filters[] = array($hook, $fn, $priority);
};
$server_time = isset($_SERVER['REQUEST_TIME_FLOAT']) ? $_SERVER['REQUEST_TIME_FLOAT'] : null;

try {

// --- Setup -----------------------------------------------------------------------------------
RSL_Seasons::set_signup($signup_pin);
update_option(RSL_Seasons::CURRENT_OPTION, $season);
RSL_Payments::save_settings(array('game_fee' => 75, 'tolerance' => 75, 'free_cancel_hours' => 0)); // the scenario was built on a tolerance of one game fee
update_option(RSL_Payments::PRODUCT_OPTION, 0);                 // no online top-up: "pay the league directly"
update_option(RSL_Rego::PRODUCT_OPTION, 999999990);              // made-up products: their prices fall back to $40 and $15
update_option(RSL_Rego::SEASON_PRODUCT_OPTION, 999999991);
delete_option(RSL_Mail_Texts::SWITCH_OPTION);
delete_option(RSL_Mail_Texts::TEXT_OPTION);

$hall = RSL_Courts::create_venue("FxMail Hall $suffix", 'ranked');
$court = array();
foreach (array(1, 2, 3, 4) as $i) {
    $court[$i] = intval(RSL_Courts::create_court($hall->id, 'Court ' . $i, '19:00', '22:00')->id);
}
RSL_Courts::save_settings($season, array('start' => date('Y-m-d', strtotime($today . ' +1 day')), 'end' => date('Y-m-d', strtotime($today . ' +44 days')),
    'weekday' => intval(date('w', strtotime($today . ' +2 days'))), 'minutes' => array('ranked' => 60, 'unranked' => 60)));
RSL_Courts::generate_nights($season);
$n = RSL_Courts::nights($season);
foreach ($n as $x) { $night_ids[] = intval($x->id); }
$check('setup: seven nights from two days ahead', count($n) === 7 && $n[0]->night_date === date('Y-m-d', strtotime($today . ' +2 days')));
RSL_Courts::set_night_type($n[4]->id, 'finals');

$mk = function ($tag, $first, $role = 'subscriber') use ($suffix, &$users) {
    $u = wp_insert_user(array('user_login' => "rslfx-$tag-$suffix", 'user_email' => "rslfx-$tag-$suffix@example.test", 'user_pass' => wp_generate_password(),
        'display_name' => "$first Fxm$tag", 'role' => $role));
    if (is_wp_error($u)) {
        throw new Exception("Couldn't make the test account $tag: " . $u->get_error_message());
    }
    $users[] = $u;
    update_user_meta($u, 'first_name', $first);
    rsl_dev_profile($u);
    return $u;
};
$admin = $mk('admin', 'Adair', 'administrator');
$T = array();
$names = array('A' => 'Aces', 'B' => 'Blockers', 'C' => 'Cobras', 'D' => 'Diggers', 'E' => 'Eagles', 'F' => 'Falcons', 'G' => 'Geckos', 'H' => 'Hornets',
    'I' => 'Ibises', 'J' => 'Jays', 'L' => 'Larks', 'U' => 'Umbrellas');
$firsts_by = array('A' => 'Quillon', 'B' => 'Brisa', 'C' => 'Corvel', 'D' => 'Dunya', 'E' => 'Esker', 'F' => 'Fiora', 'G' => 'Galen', 'H' => 'Hesper',
    'I' => 'Ilsabet', 'J' => 'Jorund', 'L' => 'Lumio', 'U' => 'Ulricka', 'K' => 'Kestrin');
foreach ($names as $k => $name) {
    $t = RSL_Teams::create($season, array('name' => "$name $suffix", 'division' => $k === 'U' ? 'unranked' : 'ranked', 'level' => 'solid'));
    if (is_wp_error($t)) {
        throw new Exception('create: ' . $t->get_error_message());
    }
    $T[$k] = $t;
}
// A team's name and a first name go into other teams' and the captain's emails, whose club look links
// every web address and makes a line starting with # or > a heading or a note box: never allowed.
$bad_names = array();
foreach (array("Smash https://bit.ly/x $suffix", "Visit www.example.com $suffix", "## Big $suffix", "> Note $suffix") as $bad) {
    $r = RSL_Teams::create($season, array('name' => $bad, 'division' => 'ranked', 'level' => 'solid'));
    if (!is_wp_error($r) || $r->get_error_code() !== 'rsl_name') {
        $bad_names[] = $bad;
    }
}
$renamed = RSL_Teams::update($T['A']->id, array('name' => "Aces http://x.example $suffix"));
$check('a team name with a web address, or starting with # or >, is refused (create and rename) with a sentence; an ordinary one is fine',
    !$bad_names && is_wp_error($renamed) && $renamed->get_error_message() === 'A team name can\'t hold a web address.'
    && RSL_Teams::name_problem('## Big') === 'A team name can\'t start with # or >.' && RSL_Teams::name_problem('Block Party') === ''
    && RSL_Teams::get($T['A']->id)->name === $names['A'] . ' ' . $suffix, implode(', ', $bad_names));
$cap = array();
foreach ($T as $k => $t) {
    $cap[$k] = $mk('cap' . strtolower($k), $firsts_by[$k]);
    RSL_Teams::add_member($t->id, $cap[$k], 'captain');
}
$url_name = $mk('urlname', 'Placeholder');
update_user_meta($url_name, 'first_name', 'https://evil.example/pay');
$check('a first name that is a web address is never used (the greeting and the captain\'s list fall back)', RSL_Free_Agents::first_name($url_name) === 'Player'
    && RSL_Free_Agents::first_name($url_name, '') === '');
$p = array();
foreach (array('A1' => 'Marlowe', 'A2' => 'Nerysa', 'A3' => 'Orrinel', 'A4' => 'Pellam', 'B1' => 'Ravika', 'E1' => 'Sunniva', 'H1' => 'Tamsyn', 'J1' => 'Vesnaya') as $k => $first) {
    $p[$k] = $mk('p' . strtolower($k), $first);
    RSL_Teams::add_member($T[$k[0]]->id, $p[$k]);
}
RSL_Teams::remove_member($T['A']->id, $p['A3']); // left the team: never emailed
// Kites applies (pending) and is approved after night 1 is published.
$T['K'] = RSL_Teams::create($season, array('name' => "Kites $suffix", 'division' => 'ranked', 'level' => 'solid', 'status' => 'pending'));
$cap['K'] = $mk('capk', $firsts_by['K']);
RSL_Teams::add_member($T['K']->id, $cap['K'], 'captain', true);
// Teams were in the league well before any fixtures were made (games are made an hour back below).
$wpdb->query($wpdb->prepare("UPDATE " . RSL_Database::table('teams') . " SET created_at = %s WHERE season = %s", date('Y-m-d H:i:s', current_time('timestamp') - 2 * HOUR_IN_SECONDS), $season));
// Cleared: Aces' captain and its first player (a yearly rego from today).
RSL_Rego::grant($cap['A'], array('source' => 'admin'));
RSL_Rego::grant($p['A1'], array('source' => 'admin'));
// Officials.
$ref = $mk('ref', 'Wrenna');
$sup = $mk('sup', 'Xanthea');
$both = $mk('both', 'Yorrick');
$applied = $mk('applied', 'Zeldane');
$ref_off = $mk('refoff', 'Arlowe');
foreach (array($ref, $both, $ref_off) as $u) { RSL_Officials::set_ref($u, 'approved', $admin); }
foreach (array($sup, $both) as $u) { RSL_Officials::set_supervisor($u, true, $admin); }
RSL_Officials::apply_ref($applied);
RSL_Players::set_mail_prefs($ref_off, array('jobs' => false));

// Helpers.
$game = function ($night, $home, $away, $ci, $start) use (&$court) {
    $r = RSL_Fixtures::add_game($night->id, array('home' => $home->id, 'away' => $away->id, 'court_id' => $court[$ci], 'start' => $start));
    if (is_wp_error($r)) {
        throw new Exception('add_game: ' . $r->get_error_message());
    }
    return $r;
};
$backdate = function ($night_id) use ($wpdb) {
    $wpdb->query($wpdb->prepare("UPDATE " . RSL_Database::table('games') . " SET created_at = %s WHERE night_id = %d",
        date('Y-m-d H:i:s', current_time('timestamp') - HOUR_IN_SECONDS), $night_id));
};
$ask_set = function ($night_id, $fields) {
    $a = get_option(RSL_Fixture_Mail::ASK_OPTION, array());
    $a = is_array($a) ? $a : array();
    $a[intval($night_id)] = array_merge(isset($a[intval($night_id)]) ? $a[intval($night_id)] : array(), $fields);
    update_option(RSL_Fixture_Mail::ASK_OPTION, $a, false);
};
$go = function ($night_id) use ($ask_set) {
    $ask_set($night_id, array('due' => time() - 1, 'not_before' => time() - 1));
    RSL_Fixture_Mail::run($night_id, true);
};
$rows = function ($prefix) use ($wpdb, $outbox) {
    return $wpdb->get_results($wpdb->prepare("SELECT * FROM $outbox WHERE dedupe LIKE %s ORDER BY id", $wpdb->esc_like($prefix) . '%'));
};
$mail = function ($night, $team, $v, $uid) use ($wpdb, $outbox) {
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM $outbox WHERE dedupe = %s", 'fx:' . intval($night) . ':' . intval($team) . ':' . intval($v) . ':' . intval($uid)));
};
$body = function ($night, $team, $v, $uid) use ($mail) {
    $r = $mail($night, $team, $v, $uid);
    return $r ? (string) $r->body : '';
};
$sent = function ($prefix) use ($wpdb, $outbox) {
    $wpdb->query($wpdb->prepare("UPDATE $outbox SET sent_at = %s WHERE sent_at IS NULL AND dedupe LIKE %s", current_time('mysql'), $wpdb->esc_like($prefix) . '%'));
};
$count = function ($prefix) use ($rows) { return count($rows($prefix)); };
$long = function ($night) { return date_i18n('l j F', strtotime($night->night_date)); };
$short = function ($night) { return date_i18n('D j M', strtotime($night->night_date)); };
$state_v = function ($night_id, $team_id) {
    $s = RSL_Fixture_Mail::state($night_id);
    return $s && isset($s['teams'][intval($team_id)]) ? intval($s['teams'][intval($team_id)]['v']) : 0;
};
$fired = array();
$listen = function ($night_id, $what) use (&$fired) { $fired[] = array(intval($night_id), $what); };
$add_filter('rsl_night_changed', $listen, 5, 2);
$outs = 0;
$add_filter('rsl_fixtures_out', function () use (&$outs) { $outs++; }, 10, 1);
$lift = function () { delete_option(RSL_Fixture_Mail::HOLD_OPTION); };
$rehold = function () { RSL_Fixture_Mail::hold(time() + DAY_IN_SECONDS); };
$catch_up_only = function ($ids) {
    $f = function ($asks) use ($ids) { return array_intersect_key((array) $asks, array_flip(array_map('intval', (array) $ids))); };
    add_filter('rsl_fixture_mail_catch_up', $f);
    try {
        RSL_Fixture_Mail::catch_up();
    } finally {
        remove_filter('rsl_fixture_mail_catch_up', $f);
    }
};
$hall_name = "FxMail Hall $suffix";
$nm = function ($k) use ($T) { return $T[$k]->name; };

// --- 8. Publish ------------------------------------------------------------------------------
$N0 = $n[0];
RSL_Requests::request($T['I']->id, $N0->id, 'off', $cap['I']);      // Ibises: a week off
RSL_Requests::request($T['A']->id, $N0->id, 'double', $cap['A']);   // Aces asked for two games
$game($N0, $T['A'], $T['B'], 1, '19:00');
$game($N0, $T['C'], $T['D'], 2, '19:00');
$game($N0, $T['E'], $T['F'], 1, '20:00');
$game($N0, $T['E'], $T['G'], 1, '21:00');
$backdate($N0->id);
RSL_Requests::record_unpaid($T['J']->id, $N0->id);                 // Jays: left out for owing
RSL_Payments::adjust($T['J']->id, -200, 'Test charge', $admin);
RSL_Payments::adjust($T['H']->id, 100, 'Test credit', $admin);       // Hornets in credit: no money line
RSL_Players::set_mail_prefs($p['A4'], array('weekly' => false));    // opted out
RSL_Players::set_mail_prefs($cap['A'], array('weekly' => false));   // a captain who opted out still gets theirs
RSL_Players::set_mail_prefs($p['J1'], array('weekly' => false));    // ...and fx_owing still reaches this one
$fired = array();
$before = $count('fx:' . $N0->id . ':');
RSL_Fixtures::publish_night($N0->id);
$a0 = RSL_Fixture_Mail::ask($N0->id);
$check('Publish fires published once', $fired === array(array(intval($N0->id), 'published')), json_encode($fired));
$check('Publish: nothing queued at once; the asks due and not_before 15 minutes on', $count('fx:' . $N0->id . ':') === $before && $a0
    && abs($a0['due'] - (time() + 900)) <= 5 && abs($a0['not_before'] - (time() + 900)) <= 5 && $a0['season'] === $season && $a0['date'] === $N0->night_date, json_encode($a0));
$fired = array();
RSL_Fixtures::publish_night($N0->id);
$check('Publish on a published night fires nothing and changes nothing', $fired === array() && RSL_Fixture_Mail::ask($N0->id) === $a0);
$notice = RSL_Fixture_Mail::publish_notice($N0, true, false);
$check('the Publish notice: when the emails are made, and that unpublishing before then emails nobody; the refs too',
    strpos($notice, 'Players\' emails are made from ' . wp_date('g:ia', $a0['due']) . ' (15 minutes from now)') === 0
    && strpos($notice, 'Unpublish before then and nobody is emailed.') !== false && strpos($notice, 'Refs and court supervisors get their email at the same time.') !== false, $notice);
// The night as the screen reads it after the publish ($N0 was read before it, unpublished).
$N0_now = RSL_Courts::get_night($N0->id);
$check('the Fixtures screen\'s line before the run', RSL_Fixture_Mail::status_line($N0_now) === 'Players\' emails are made from ' . wp_date('g:ia', $a0['due']) . '.', RSL_Fixture_Mail::status_line($N0_now));
// With the hold's marker lifted for a moment: one event for the night.
$lift();
RSL_Fixtures::publish_night($N0->id, false);
RSL_Fixtures::publish_night($N0->id);
$event = wp_next_scheduled(RSL_Fixture_Mail::HOOK, array(intval($N0->id)));
wp_clear_scheduled_hook(RSL_Fixture_Mail::HOOK, array(intval($N0->id)));
$rehold();
$check('...with the hold lifted, one event for the night, at the due', $event && abs($event - RSL_Fixture_Mail::ask($N0->id)['due']) <= 1);
// Kites is approved while night 1 is published, before its first run.
$touched = RSL_Fixture_Mail::ask($N0->id)['touched'];
$ask_set($N0->id, array('touched' => 1));
RSL_Teams::approve($T['K']->id);
$T['K'] = RSL_Teams::get($T['K']->id);
$a = RSL_Fixture_Mail::ask($N0->id);
$check('approving a team asks for a run on the published night, emailed or not (the state has nothing yet)', $T['K']->status === 'active' && $a['touched'] >= time() - 5
    && $a['due'] > 0 && RSL_Fixture_Mail::state($N0->id) === null);

// --- 9. The first run ------------------------------------------------------------------------
$outs = 0;
$go($N0->id);
$A = intval($T['A']->id);
$check('the run: one row per current member (none for someone who left, none for an opted-out player\'s weekly email), keys fx:night:team:1:user',
    $count("fx:{$N0->id}:$A:") === 3 && $mail($N0->id, $A, 1, $cap['A']) && $mail($N0->id, $A, 1, $p['A1']) && $mail($N0->id, $A, 1, $p['A2'])
    && !$mail($N0->id, $A, 1, $p['A3']) && !$mail($N0->id, $A, 1, $p['A4']), (string) $count("fx:{$N0->id}:$A:"));
$check('rsl_fixtures_out fired for the run', $outs === 1);
$check('captains normal priority, players bulk', intval($mail($N0->id, $A, 1, $cap['A'])->priority) === RSL_Mail::PRIORITY_NORMAL
    && intval($mail($N0->id, $A, 1, $p['A1'])->priority) === RSL_Mail::PRIORITY_BULK);
$pa1 = $mail($N0->id, $A, 1, $p['A1']);
$check('one game: the subject and the game (team, opponent, time, court, venue, date)',
    $pa1->subject === 'Round 1, ' . $short($N0) . ': ' . $nm('A') . ' v ' . $nm('B') . ' at 7pm'
    && strpos($pa1->body, "Hi Marlowe,\n\n" . $nm('A') . ' plays ' . $nm('B') . ' at 7pm on ' . $long($N0) . ', on Court 1 at ' . $hall_name . '.') === 0
    && substr($pa1->body, -strlen("— Reds Social League\n")) === "— Reds Social League\n", $pa1->subject . ' | ' . $pa1->body);
$e = RSL_Mail::club_email($pa1->subject, $pa1->body);
$check('the team page is the button, labelled Your team page', $e['button'] && $e['button']['url'] === RSL_Public::team_url($T['A']) && $e['button']['label'] === 'Your team page',
    json_encode($e['button']));
$check('the cut-off line, with its time', strpos($pa1->body, 'Can\'t make it? Tell your captain. Captains tell the league on the team page, free until ') !== false
    && strpos($pa1->body, ', $150 a game.') !== false);
$fixtures_url = RSL_Public_Fixtures::fixtures_url($N0);
$check('the fixtures line inline, while the season is the current one', $fixtures_url === '' || strpos($pa1->body, 'Every Round 1 game: ' . $fixtures_url) !== false);
$check('a player\'s weekly email has the opt-out line; the captain\'s doesn\'t',
    strpos($pa1->body, 'Don\'t want this weekly email? Turn it off on your league page: ' . RSL_Portal::url() . '#rsl-emails') !== false
    && strpos($body($N0->id, $A, 1, $cap['A']), 'Don\'t want this weekly email?') === false);
$check('money owing (one game fee, inside the tolerance): still told to pay it before the next draw, and how; the tolerance is never named',
    strpos($pa1->body, $nm('A') . ' owes $75. Pay it before the Round 2 fixtures, which come out on ' . date_i18n('l j F', strtotime($n[1]->night_date . ' -6 days'))
        . ': a team that owes money when fixtures are made is left out of them. Online payment isn\'t set up yet, so pay the league directly.') !== false
    && stripos($pa1->body, 'tolerance') === false && stripos($pa1->body, 'or less') === false, $pa1->body);
// Privacy: no body names anyone on another team, or holds an email address; no home or away.
$people = array();
foreach (RSL_Teams::members_for_season($season) as $tid => $list) {
    foreach ($list as $m) {
        $people[intval($tid)][] = get_user_meta($m->user_id, 'first_name', true);
        $people[intval($tid)][] = $m->display_name;
    }
}
$leaks = array();
foreach ($rows('fx:' . $N0->id . ':') as $r) {
    $parts = explode(':', $r->dedupe);
    foreach ($people as $tid => $list) {
        if ($tid === intval($parts[2])) {
            continue;
        }
        foreach ($list as $who) {
            if ($who !== '' && strpos($r->body, $who) !== false) {
                $leaks[] = $r->dedupe . ' names ' . $who;
            }
        }
    }
    if (strpos($r->body, '@') !== false) {
        $leaks[] = $r->dedupe . ' has an email address';
    }
    if (preg_match('/\b(home|away)\b/i', $r->subject . ' ' . $r->body)) {
        $leaks[] = $r->dedupe . ' says home or away';
    }
}
$check('no body names a member of another team or holds an email address; none says home or away', !$leaks, implode('; ', array_slice($leaks, 0, 5)));
$n_rows = $count('fx:' . $N0->id . ':');
$go($N0->id);
$check('a second run queues nothing', $count('fx:' . $N0->id . ':') === $n_rows);
$who = array();
foreach ($rows('fx:' . $N0->id . ':') as $r) {
    $who[explode(':', $r->dedupe)[4]] = true;
}
$line = RSL_Fixture_Mail::status_line(RSL_Courts::get_night($N0->id));
$check('the Fixtures screen\'s line after the run: how many emails to how many people, how many have gone, no change yet',
    $line === 'Emails about this night: ' . $count('fx:' . $N0->id . ':') . ' to ' . count($who) . ' people, 0 sent so far.', $line);
$check('the asks due is cleared after the run', RSL_Fixture_Mail::ask($N0->id)['due'] === 0);

// --- 12. Every kind ---------------------------------------------------------------------------
$H = intval($T['H']->id);
$hb = $body($N0->id, $H, 1, $p['H1']);
$check('sits out: the night, the counts (only the teams in the draw), no money line in credit, never this week',
    strpos($hb, $nm('H') . ' has no game in Round 1 on ' . $long($N0) . ': it sits out that night.') !== false
    && strpos($hb, '9 Ranked teams are in the draw for that night and 7 of them have a game.') !== false
    && strpos($hb, ' owes ') === false && !preg_match('/\bthis week\b/i', $hb), $hb);
$ib = $body($N0->id, $T['I']->id, 1, $cap['I']);
$check('week off: names no one, no game fee', strpos($ib, $nm('I') . ' has the week off: no game in Round 1 on ' . $long($N0) . ', and no game fee.') !== false
    && stripos($ib, 'as your captain asked') === false, $ib);
$N1 = $n[1];
$draw1 = date_i18n('l j F', strtotime($N1->night_date . ' -6 days'));
$jb = $body($N0->id, $T['J']->id, 1, $p['J1']);
$check('left out for owing (reaching a player who turned the weekly email off): what it owes now, what to pay before the next draw',
    strpos($jb, $nm('J') . ' isn\'t in the Round 1 fixtures for ' . $long($N0) . '. When they were made, the team owed money, and a team that owes is left out.') !== false
    && strpos($jb, 'It owes $200 now. To be in the next draw, pay it before the Round 2 fixtures, which come out on ' . $draw1 . '.') !== false
    && strpos($jb, '$75') === false && strpos($jb, '$125') === false
    && intval($mail($N0->id, $T['J']->id, 1, $p['J1'])->priority) === RSL_Mail::PRIORITY_NORMAL, $jb);
$kb = $body($N0->id, $T['K']->id, 1, $cap['K']);
$check('joined after the draw (approved after the games were made): no game, the next draw', strpos($kb, $nm('K') . ' joined the league after the Round 1 fixtures were made, so it has no game on ' . $long($N0) . '.') !== false
    && strpos($kb, 'It goes into the next draw: the Round 2 fixtures, which come out on ' . $draw1 . '.') !== false, $kb);
$ub = $body($N0->id, $T['U']->id, 1, $cap['U']);
$check('no games in the division', strpos($ub, 'There are no Unranked games in Round 1 on ' . $long($N0) . ', so ' . $nm('U') . ' has no game and no game fee that night.') !== false, $ub);
$eb = $body($N0->id, $T['E']->id, 1, $p['E1']);
$check('two games: one line each, the fees for both, and owing with a draw still to come',
    strpos($eb, $nm('E') . ' has 2 games on ' . $long($N0) . ":\n8pm on Court 1 at $hall_name v " . $nm('F') . "\n9pm on Court 1 at $hall_name v " . $nm('G')) !== false
    && strpos($eb, 'Each game is a game fee, so that\'s $150 for the night.') !== false
    && strpos($eb, $nm('E') . ' owes $150. Pay it before the Round 2 fixtures, which come out on ' . $draw1 . ': a team that owes money when fixtures are made is left out of them.') !== false
    && $mail($N0->id, $T['E']->id, 1, $p['E1'])->subject === 'Round 1, ' . $short($N0) . ': ' . $nm('E') . ' has 2 games', $eb);
$capa = $body($N0->id, $A, 1, $cap['A']);
$check('the captain\'s copy (opted out, still sent): teammates not cleared by first name only, and asked for two games, got one',
    strpos($capa, 'Not cleared to play yet: Nerysa and Pellam. Each of them can see how to get cleared on their own league page.') !== false
    && strpos($capa, 'Fxm') === false && strpos($capa, $nm('A') . ' asked for two games on ' . $long($N0) . '. The draw gave it one.') !== false
    && strpos($capa, 'Can\'t make it? Tell the league on your team page. It\'s free until') !== false, $capa);

// --- 13. Clearance ----------------------------------------------------------------------------
$pa2 = $body($N0->id, $A, 1, $p['A2']);
$check('a player not cleared gets the rego line (the yearly rego: the season isn\'t open for sign-up); a cleared one doesn\'t',
    strpos($pa2, 'You\'re not cleared to play yet. Unless you\'re a full or life club member, pay your social rego ($40 for 12 months) before you play. Pay on your league page: ' . RSL_Portal::url()) !== false
    && strpos($pa1->body, 'not cleared') === false, $pa2);
$offer = RSL_Rego::offer_for($season);
$open = function ($keys) use ($season) { return array_merge((array) $keys, array($season)); };
$add_filter('rsl_open_for_signup_candidates', $open);
$offer_open = RSL_Rego::offer_for($season);
remove_filter('rsl_open_for_signup_candidates', $open);
update_option(RSL_Rego::SEASON_PRODUCT_OPTION, 0);
$offer_year = RSL_Rego::offer_for($season);
update_option(RSL_Rego::PRODUCT_OPTION, 0);
$offer_none = RSL_Rego::offer_for($season);
update_option(RSL_Rego::PRODUCT_OPTION, 999999990);
update_option(RSL_Rego::SEASON_PRODUCT_OPTION, 999999991);
$check('offer_for: the season only while it is open for sign-up; the yearly rego; nothing on sale', $offer === array('kind' => 'year', 'words' => '$40 for 12 months')
    && $offer_open === array('kind' => 'both', 'words' => '$15 for ' . RSL_Seasons::short_label($season) . ' or $40 for 12 months')
    && $offer_year['kind'] === 'year' && $offer_none === array('kind' => 'none', 'words' => ''), json_encode(array($offer, $offer_open, $offer_none)));
$c = RSL_Fixture_Mail::sample_context('fx_game', 'player');
$c['rego'] = 'rego_none';
$check('rego_none: nothing on sale, ask the league', strpos(RSL_Fixture_Mail::compose('fx_game', $c)['body'], 'you need a social rego before you play. Ask the league how to pay it.') !== false);

// --- 14. Money (the lines' other cases, from a sample context) --------------------------------
$c = RSL_Fixture_Mail::sample_context('fx_game', 'player');
$fee = RSL_Payments::settings()['game_fee'];
$c['money']['next']['draw_date'] = '';
$m1 = RSL_Fixture_Mail::compose('fx_game', $c)['body'];
$c['money']['online'] = true;
$c['money']['next'] = null;
$m2 = RSL_Fixture_Mail::compose('fx_game', $c)['body'];
$c['money']['balance'] = 20;
$m3 = RSL_Fixture_Mail::compose('fx_game', $c)['body'];
$check('money: owing with the next draw\'s date passed (no date); no draw to come; online; in credit nothing',
    strpos($m1, 'Block Party owes ' . RSL_Payments::money(2 * $fee) . '. Pay it before the Round 4 fixtures: a team that owes money when fixtures are made is left out of them. ') !== false
    && strpos($m2, 'Block Party owes ' . RSL_Payments::money(2 * $fee) . '. Anyone on the team can pay on the team page.') !== false && strpos($m2, 'left out') === false
    && strpos($m3, ' owes ') === false, $m1 . ' || ' . $m2);
$c = RSL_Fixture_Mail::sample_context('fx_owing', 'player');
$c['money']['balance'] = -10;
$o1 = RSL_Fixture_Mail::compose('fx_owing', $c)['body'];
$c['money']['next'] = null;
$o2 = RSL_Fixture_Mail::compose('fx_owing', $c)['body'];
$check('owing: a small debt is still a debt to the player (never a limit); no more regular rounds', strpos($o1, 'It owes $10 now. To be in the next draw, pay it before the Round 4 fixtures') !== false
    && stripos($o1, 'limit') === false && stripos($o1, 'tolerance') === false && strpos($o2, 'It owes $10 now. There are no more regular rounds this season.') !== false, $o1 . ' || ' . $o2);
$c = RSL_Fixture_Mail::sample_context('fx_game', 'captain');
$c['cutoff']['until'] = current_time('timestamp') - 60;
$cp = RSL_Fixture_Mail::compose('fx_game', $c)['body'];
$c['night']['type'] = 'finals';
$cf = RSL_Fixture_Mail::compose('fx_game', $c)['body'];
$check('cut-off: passed (the captain); finals', strpos($cp, 'Tell the league on your team page now. The free cut-off has passed') !== false
    && strpos($cf, 'Can\'t make it? Tell the league straight away. The team page\'s Can\'t make it button doesn\'t work for finals.') !== false);
$c = RSL_Fixture_Mail::sample_context('fx_owing', 'player');
$c['money']['balance'] = 0;
$o3 = RSL_Fixture_Mail::compose('fx_owing', $c)['body'];
$check('left out for owing, owing nothing now: no line on how to pay', strpos($o3, 'pay the league directly') === false && strpos($o3, 'can pay on the team page') === false
    && strpos($o3, 'It owes nothing now, so it\'s in line for the next draw') !== false, $o3);
$c = RSL_Fixture_Mail::sample_context('cm_game_off', 'one');
$g_off = RSL_Fixture_Mail::compose('cm_game_off', $c)['body'];
$c['started'] = true;
$g_started = RSL_Fixture_Mail::compose('cm_game_off', $c)['body'];
$check('game off: another game is promised only before the night starts (after that only can\'t-make-it emails go)',
    strpos($g_off, 'in the fixtures before the night starts, you\'ll get an email about it.') !== false && strpos($g_started, 'another game') === false, $g_started);
$c = RSL_Fixture_Mail::sample_context('cm_pulled_out', 'player');
$c['games'][] = array_merge($c['games'][0], array('start' => '20:00', 'court_id' => 4, 'court' => 'Court 4', 'opp' => 3, 'opp_name' => 'Set Point'));
$c['version']['late_fee'] = 0;
$c['version']['told'] = array();
$both_out = RSL_Fixture_Mail::compose('cm_pulled_out', $c)['body'];
$check('a late pull-out of two games both already off: the other teams (plural) were out first', strpos($both_out, 'The other teams had already pulled out, so there\'s no late fee.') !== false, $both_out);

// --- 22. A late joiner ------------------------------------------------------------------------
$p['A5'] = $mk('pa5', 'Brennick');
$ask_set($N0->id, array('due' => 0));
RSL_Teams::add_member($T['A']->id, $p['A5']);
$check('add_member() after the first emails asks for a run (2 minutes on)', abs(RSL_Fixture_Mail::ask($N0->id)['due'] - (time() + 120)) <= 5);
$n_rows = $count('fx:' . $N0->id . ':');
$go($N0->id);
$check('...which queues the team\'s version 1 for the newcomer only', $count('fx:' . $N0->id . ':') === $n_rows + 1 && $mail($N0->id, $A, 1, $p['A5']));
$sent('fx:' . $N0->id . ':');

// --- 23. Ref jobs (night 1: the current season) -----------------------------------------------
$jobs = function ($night, $uid) use ($wpdb, $outbox) { return $wpdb->get_row($wpdb->prepare("SELECT * FROM $outbox WHERE dedupe = %s", 'jobs:' . intval($night) . ':' . intval($uid))); };
$os = RSL_Officials::settings();
$jr = $jobs($N0->id, $ref);
$js = $jobs($N0->id, $sup);
$jb2 = $jobs($N0->id, $both);
$check('ref jobs: an approved ref gets the open games by venue and the pay, never told jobs are open in the subject', $jr && $jr->subject === 'Ref jobs for Round 1, ' . $short($N0)
    && strpos($jr->body, 'The Round 1 fixtures for ' . $long($N0) . ' are out.') !== false
    && strpos($jr->body, 'Games without a ref: 4. A game pays ' . RSL_Officials::money($os['ref_rate']) . ', and you can take up to ' . $os['max_games'] . " a night.\n$hall_name: 4 games, starting between 7pm and 9pm") !== false
    && strpos($jr->body, 'Court supervisor wanted') === false && intval($jr->priority) === RSL_Mail::PRIORITY_BULK, $jr ? $jr->body : 'none');
$e = $jr ? RSL_Mail::club_email($jr->subject, $jr->body) : null;
$check('...the button is Go to Ref Jobs, and the opt-out line', $e && $e['button']['label'] === 'Go to Ref Jobs' && strpos($jr->body, 'Don\'t want these emails? Turn them off on your league page:') !== false);
$check('a supervisor: the venues with no supervisor; someone who is both: both lines', $js && strpos($js->body, "Court supervisor wanted at $hall_name. It pays " . RSL_Officials::money($os['supervisor_rate']) . ' a night.') !== false
    && strpos($js->body, 'Games without a ref') === false && $jb2 && strpos($jb2->body, 'Games without a ref: 4.') !== false && strpos($jb2->body, 'Court supervisor wanted') !== false);
$check('an applied ref and an approved ref who turned it off: nothing', !$jobs($N0->id, $applied) && !$jobs($N0->id, $ref_off));
$check('the state: ref jobs done', RSL_Fixture_Mail::state($N0->id)['jobs'] === 'done');

// --- 10. Unpublish inside the window; 11. remakes (night 3) -----------------------------------
$N2 = $n[2];
$game($N2, $T['A'], $T['B'], 1, '19:00');
$game($N2, $T['C'], $T['D'], 2, '19:00');
$game($N2, $T['E'], $T['F'], 1, '20:00');
$game($N2, $T['G'], $T['H'], 2, '20:00');
$backdate($N2->id);
RSL_Fixtures::publish_night($N2->id);
$fired = array();
RSL_Fixtures::publish_night($N2->id, false, true); // "Called off? Unpublish" on a night not started yet
$check('"Called off? Unpublish" on a night not started fires unpublished, never called off; nothing is closed', $fired === array(array(intval($N2->id), 'unpublished'))
    && !RSL_Fixture_Mail::ask($N2->id)['closed'] && RSL_Fixture_Mail::ask($N2->id)['due'] === 0, json_encode($fired));
$check('the unpublish notice when nobody had been emailed', RSL_Fixture_Mail::publish_notice($N2, false, false) === 'Nobody had been emailed yet, so nobody is.');
RSL_Fixture_Mail::run($N2->id, true);
$check('unpublished inside the 15 minutes: a forced run sends nothing', $count('fx:' . $N2->id . ':') === 0 && RSL_Fixture_Mail::state($N2->id) === null);
RSL_Fixtures::publish_night($N2->id);
$add_filter('rsl_membership_source_available', '__return_false');
$go($N2->id);
remove_filter('rsl_membership_source_available', '__return_false');
$v1_only = true;
foreach ($rows('fx:' . $N2->id . ':') as $r) {
    $v1_only = $v1_only && explode(':', $r->dedupe)[3] === '1';
}
$check('published again: version 1 only', $v1_only && $count('fx:' . $N2->id . ':') > 10);
$cap2 = $body($N2->id, $A, 1, $cap['A']);
$check('memberships can\'t be checked: no rego line, nobody named in the captain\'s list', strpos($body($N2->id, $A, 1, $p['A2']), 'not cleared') === false
    && strpos($cap2, 'Not cleared to play yet') === false, $cap2);
$jobs_rows = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $outbox WHERE dedupe LIKE %s", 'jobs:' . $N2->id . ':%'));
// Every ref jobs email sent but the ref's (still unsent when the night is taken down).
$sent('jobs:' . $N2->id . ':');
$wpdb->update($outbox, array('sent_at' => null), array('dedupe' => 'jobs:' . $N2->id . ':' . $ref));
$jobs_ref_id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $outbox WHERE dedupe = %s", 'jobs:' . $N2->id . ':' . $ref));
// Every row sent but one player's (still unsent when the night changes).
$B = intval($T['B']->id);
$sent('fx:' . $N2->id . ':');
$wpdb->update($outbox, array('sent_at' => null), array('dedupe' => 'fx:' . $N2->id . ':' . $B . ':1:' . $p['B1']));
$remake = function ($night, $pairs) use ($game, $backdate) {
    RSL_Fixtures::publish_night($night->id, false);
    foreach (RSL_Fixtures::games_for_night($night->id) as $old) {
        RSL_Fixtures::delete_game($old->id);
    }
    foreach ($pairs as $pr) {
        $game($night, $pr[0], $pr[1], $pr[2], $pr[3]);
    }
    $backdate($night->id);
    RSL_Fixtures::publish_night($night->id);
};
$remake($N2, array(array($T['A'], $T['C'], 1, '19:00'), array($T['B'], $T['D'], 2, '19:00'), array($T['E'], $T['F'], 1, '20:00'), array($T['G'], $T['H'], 2, '20:00')));
$notice = RSL_Fixture_Mail::publish_notice($N2, true, false);
$check('the Publish notice after emails went: changes are emailed from the due', strpos($notice, 'teams whose games changed since their last email are told what changed') !== false, $notice);
$go($N2->id);
$C = intval($T['C']->id);
$D = intval($T['D']->id);
$E = intval($T['E']->id);
$check('a remake: version 2 for the four teams whose opponents changed, nobody else', $state_v($N2->id, $A) === 2 && $state_v($N2->id, $B) === 2 && $state_v($N2->id, $C) === 2
    && $state_v($N2->id, $D) === 2 && $state_v($N2->id, $E) === 1 && $count('fx:' . $N2->id . ':' . $E . ':2:') === 0);
$ch = $mail($N2->id, $A, 2, $p['A1']);
$check('changed: subject, since we emailed you, the game now, before the change', $ch && $ch->subject === 'Round 3, ' . $short($N2) . ': a change for ' . $nm('A')
    && strpos($ch->body, 'Round 3 on ' . $long($N2) . ' has changed since we emailed you.') !== false
    && strpos($ch->body, $nm('A') . ' plays ' . $nm('C') . ' at 7pm on ' . $long($N2) . ', on Court 1 at ' . $hall_name . '.') !== false
    && strpos($ch->body, 'Before the change: 7pm on Court 1 at ' . $hall_name . ' v ' . $nm('B') . '.') !== false
    && intval($ch->priority) === RSL_Mail::PRIORITY_URGENT, $ch ? $ch->body : 'none');
$check('a reader whose version 1 was still unsent: that row withdrawn, the first email of version 2 instead',
    !$mail($N2->id, $B, 1, $p['B1']) && $mail($N2->id, $B, 2, $p['B1']) && $mail($N2->id, $B, 2, $p['B1'])->subject === 'Round 3, ' . $short($N2) . ': ' . $nm('B') . ' v ' . $nm('D') . ' at 7pm');
$changed_opted = $mail($N2->id, $A, 2, $p['A4']);
$check('an opted-out player on a team that was emailed gets the change, worded for someone who wasn\'t sent the first email (15)',
    $changed_opted && strpos($changed_opted->body, 'Round 3 on ' . $long($N2) . ' has changed. You turned off the weekly email, but changes to your team\'s night still come.') !== false
    && strpos($changed_opted->body, 'since we emailed you') === false, $changed_opted ? $changed_opted->body : 'none');
$jr_again = $wpdb->get_row($wpdb->prepare("SELECT * FROM $outbox WHERE dedupe = %s", 'jobs:' . $N2->id . ':' . $ref));
$check('a republish never sends the ref jobs email again to someone it went to; one taken out unsent at the Unpublish is queued again',
    (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $outbox WHERE dedupe LIKE %s", 'jobs:' . $N2->id . ':%')) === (int) $jobs_rows
    && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $outbox WHERE dedupe LIKE %s AND sent_at IS NOT NULL", 'jobs:' . $N2->id . ':%')) === (int) $jobs_rows - 1
    && $jr_again && $jr_again->sent_at === null && (int) $jr_again->id > $jobs_ref_id && RSL_Fixture_Mail::ask($N2->id)['jobs_redo'] === false);
$sent('fx:' . $N2->id . ':');
$remake($N2, array(array($T['A'], $T['B'], 1, '19:00'), array($T['C'], $T['D'], 2, '19:00'), array($T['E'], $T['F'], 1, '20:00'), array($T['G'], $T['H'], 2, '20:00')));
$go($N2->id);
$check('A to B to A is version 3', $state_v($N2->id, $A) === 3 && $mail($N2->id, $A, 3, $p['A1'])
    && strpos($mail($N2->id, $A, 3, $p['A1'])->body, 'Before the change: 7pm on Court 1 at ' . $hall_name . ' v ' . $nm('C') . '.') !== false);
$sent('fx:' . $N2->id . ':');
$who = array();
foreach ($rows('fx:' . $N2->id . ':') as $r) {
    $who[explode(':', $r->dedupe)[4]] = true;
}
$line = RSL_Fixture_Mail::status_line(RSL_Courts::get_night($N2->id));
$check('the Fixtures screen\'s line after changes: the emails and the people counted apart (more emails than people), every row sent, and when the last change was emailed',
    strpos($line, 'Emails about this night: ' . $count('fx:' . $N2->id . ':') . ' to ' . count($who) . ' people, ' . $count('fx:' . $N2->id . ':') . ' sent so far, last change emailed ') === 0
    && $count('fx:' . $N2->id . ':') > count($who) && substr($line, -1) === '.', $line);

// --- 16. Can't make it (night 2) --------------------------------------------------------------
$game($N1, $T['A'], $T['B'], 1, '19:00');
$game($N1, $T['C'], $T['D'], 2, '19:00');
$game($N1, $T['E'], $T['F'], 1, '20:00');
$game($N1, $T['E'], $T['G'], 1, '21:00');
$game($N1, $T['H'], $T['J'], 3, '19:00');
$game($N1, $T['I'], $T['K'], 3, '20:00');
$backdate($N1->id);
RSL_Fixtures::publish_night($N1->id);
$go($N1->id);
$sent('fx:' . $N1->id . ':');
$captured = array();
$capture = function ($return, $atts) use (&$captured) { $captured[] = $atts; return $return; };
$add_filter('pre_wp_mail', $capture, 5, 2);
$add_filter('rsl_mail_club_look', '__return_false');
$notice_for = function ($team_name) use (&$captured) {
    foreach (array_reverse($captured) as $atts) {
        if (strpos((string) $atts['subject'], $team_name . ' can\'t make') !== false) {
            return (string) $atts['message'];
        }
    }
    return '';
};
// The team page's confirm, before the press.
wp_set_current_user($cap['A']);
$page = RSL_Public_Fixtures::team_section(RSL_Teams::get($A));
$check('the team page\'s confirm: who is emailed unless the captain takes it back, and the night by its date (never this week)',
    strpos($page, 'is emailed that the game is off unless you press We can make it after all within 5 minutes.') !== false
    && strpos($page, 'make it on ' . $short($N1) . '?') !== false && stripos($page, 'this week? They') === false);
wp_set_current_user(0);
RSL_Payments::save_settings(array('free_cancel_hours' => 336)); // from here every press is late
// (a) Aces pulls out of its game against Blockers.
$req_a = RSL_Requests::request($A, $N1->id, 'cant_make', $cap['A']);
$a1 = RSL_Fixture_Mail::ask($N1->id);
$na = $notice_for($nm('A'));
$check('a can\'t-make-it fires the action and asks for a run 5 minutes on, the take-back window held to then', !is_wp_error($req_a) && abs($a1['due'] - (time() + 300)) <= 5
    && $a1['cant_until'] === $a1['due']);
// Something else asks for a sooner run inside the window (a join, a resume, the catch-up): the run decides nothing until the window ends.
$lift();
$ask_set($N1->id, array('due' => time() - 1));
RSL_Fixture_Mail::run($N1->id);
$rehold();
$a_held = RSL_Fixture_Mail::ask($N1->id);
$check('a run inside the take-back window decides nothing and waits for its end', $state_v($N1->id, $B) === 1 && $count('fx:' . $N1->id . ':' . $B . ':2:') === 0
    && $a_held['due'] === $a1['cant_until'], json_encode($a_held));
wp_clear_scheduled_hook(RSL_Fixture_Mail::HOOK, array(intval($N1->id)));
$check('the league contacts\' notice: who is emailed unless the team takes it back within the real wait; never both teams, never has been emailed',
    strpos($na, 'Unless ' . $nm('A') . ' takes it back within 5 minutes, its players are emailed that it can\'t play, and ' . $nm('B') . ' is emailed that the game is off. Mark it handled on Social League > Fixtures once it\'s sorted:') !== false
    // The notice's late-fee words, (they pay both teams' fees), are about money and older than 0.24.0.
    && stripos(str_replace('both teams\' fees', '', $na), 'both teams') === false && stripos($na, 'has been emailed') === false, $na);
// A run cut short by its time budget: the captain first, the rest by later runs, every reader reading the same told line.
$add_filter('rsl_fixture_mail_seconds', '__return_zero');
$go($N1->id);
$a_after = RSL_Fixture_Mail::ask($N1->id);
$check('a run out of time stops after one team, with the next run 30 s on', $count('fx:' . $N1->id . ':' . $A . ':2:') + $count('fx:' . $N1->id . ':' . $B . ':2:') === 1
    && abs($a_after['due'] - (time() + 30)) <= 5, json_encode($a_after));
for ($i = 0; $i < 12; $i++) {
    RSL_Fixture_Mail::run($N1->id, true);
}
remove_filter('rsl_fixture_mail_seconds', '__return_zero');
RSL_Fixture_Mail::run($N1->id, true);
$dupes = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) - COUNT(DISTINCT dedupe) FROM $outbox WHERE dedupe LIKE %s", 'fx:' . $N1->id . ':%'));
$capa_out = $mail($N1->id, $A, 2, $cap['A']);
$pa1_out = $mail($N1->id, $A, 2, $p['A1']);
$capb_off = $mail($N1->id, $B, 2, $cap['B']);
$check('the next runs finish it: no row twice', $dupes === 0 && $capa_out && $pa1_out && $capb_off && $mail($N1->id, $B, 2, $p['B1']));
$check('the other team: game off, urgent, not charged, another game would be emailed', $capb_off->subject === 'Round 2, ' . $short($N1) . ': your game against ' . $nm('A') . ' is off'
    && strpos($capb_off->body, $nm('A') . ' can\'t make Round 2, so ' . $nm('B') . '\'s 7pm game against them on ' . $long($N1) . ' is off. ' . $nm('B') . ' isn\'t charged for it.') !== false
    && strpos($capb_off->body, 'If the league puts another game for ' . $nm('B') . ' in the fixtures before the night starts, you\'ll get an email about it.') !== false
    && intval($capb_off->priority) === RSL_Mail::PRIORITY_URGENT, $capb_off->body);
$check('the team that pulled out: can\'t play, the late fee, who is told (the same line for a player queued by a later run), the captain\'s take-back',
    $capa_out->subject === 'Round 2, ' . $short($N1) . ': ' . $nm('A') . ' can\'t play'
    && strpos($capa_out->body, $nm('A') . ' can\'t make Round 2 on ' . $long($N1) . ', so it won\'t play ' . $nm('B') . ' at 7pm.') !== false
    && strpos($capa_out->body, $nm('A') . ' pulled out after the free cut-off, so it pays both teams\' game fees: $150, on the team balance.') !== false
    && strpos($capa_out->body, 'We\'re emailing ' . $nm('B') . ' to say so.') !== false && strpos($pa1_out->body, 'We\'re emailing ' . $nm('B') . ' to say so.') !== false
    && strpos($capa_out->body, 'press We can make it after all on the team page') !== false && strpos($pa1_out->body, 'We can make it after all') === false, $capa_out->body);
$sent('fx:' . $N1->id . ':');
// (b) handled before the run; (c) pressed and withdrawn before the run.
$req_c = RSL_Requests::request($C, $N1->id, 'cant_make', $cap['C']);
RSL_Requests::mark_handled($req_c->id, $admin);
$req_h = RSL_Requests::request($T['H']->id, $N1->id, 'cant_make', $cap['H']);
RSL_Requests::cancel($req_h->id, $cap['H']);
$go($N1->id);
$capc = $body($N1->id, $C, 2, $cap['C']);
$check('handled before the run: the can\'t-play email has no take-back line', strpos($capc, $nm('C') . ' can\'t make Round 2') !== false && strpos($capc, 'We can make it after all') === false
    && $mail($N1->id, $D, 2, $cap['D']), $capc);
$check('pressed and withdrawn before the run: nothing to either team', $state_v($N1->id, $T['H']->id) === 1 && $state_v($N1->id, $T['J']->id) === 1);
$sent('fx:' . $N1->id . ':');
// (d) Aces withdraws after the run: back on, to both.
RSL_Requests::cancel($req_a->id, $cap['A']);
$go($N1->id);
$back_a = $body($N1->id, $A, 3, $p['A1']);
$back_b = $body($N1->id, $B, 3, $p['B1']);
$check('withdrawn after the run: back on to both; the late fee off and the fees back for the team that withdrew',
    strpos($back_a, $nm('A') . ' can make Round 2 after all.') !== false && strpos($back_a, 'The $150 late fee is off the team balance, and the usual game fees are back on: $75.') !== false
    && strpos($back_b, $nm('A') . ' can make Round 2 after all, so your game against them is back on.') !== false && strpos($back_b, 'Game fees back on the team balance: $75.') !== false
    && $mail($N1->id, $B, 3, $p['B1'])->subject === 'Round 2, ' . $short($N1) . ': your game against ' . $nm('A') . ' is back on', $back_a . ' || ' . $back_b);
$sent('fx:' . $N1->id . ':');
// (e) Eagles (a double-header) pulls out, then takes it back.
$captured = array();
$req_e = RSL_Requests::request($E, $N1->id, 'cant_make', $cap['E']);
$check('the notice names both opponents of a double-header', strpos($notice_for($nm('E')), 'and ' . $nm('F') . ' and ' . $nm('G') . ' are emailed that the game is off') !== false, $notice_for($nm('E')));
$go($N1->id);
$ee = $body($N1->id, $E, 2, $p['E1']);
$check('a double-header pulled out of: both games, both told, the late fee for both', strpos($ee, 'so it won\'t play ' . $nm('F') . ' at 8pm or ' . $nm('G') . ' at 9pm.') !== false
    && strpos($ee, 'We\'re emailing ' . $nm('F') . ' and ' . $nm('G') . ' to say so.') !== false && strpos($ee, ': $300, on the team balance.') !== false
    && $mail($N1->id, $T['F']->id, 2, $cap['F']) && $mail($N1->id, $T['G']->id, 2, $cap['G']), $ee);
$sent('fx:' . $N1->id . ':');
RSL_Requests::cancel($req_e->id, $cap['E']);
$go($N1->id);
$check('...taken back: the double-header\'s fees back are two games\' ($150)', strpos($body($N1->id, $E, 3, $p['E1']), 'the usual game fees are back on: $150.') !== false, $body($N1->id, $E, 3, $p['E1']));
$sent('fx:' . $N1->id . ':');
// (f) both opponents of the double-header pull out inside one wait: one email, with the other game in also off.
RSL_Requests::request($T['F']->id, $N1->id, 'cant_make', $cap['F']);
RSL_Requests::request($T['G']->id, $N1->id, 'cant_make', $cap['G']);
$go($N1->id);
$e4 = $body($N1->id, $E, 4, $p['E1']);
$check('both opponents out in one wait: one game-off email, the other game in also off', $count('fx:' . $N1->id . ':' . $E . ':4:') > 0 && $count('fx:' . $N1->id . ':' . $E . ':5:') === 0
    && strpos($e4, $nm('F') . ' can\'t make Round 2, so ' . $nm('E') . '\'s 8pm game against them') !== false
    && strpos($e4, 'Also off: 9pm on Court 1 at ' . $hall_name . ' v ' . $nm('G') . ' (off: ' . $nm('G') . ' can\'t make it).') !== false, $e4);
$sent('fx:' . $N1->id . ':');
// (g) both teams pull out of one game; then the first takes it back.
$req_i = RSL_Requests::request($T['I']->id, $N1->id, 'cant_make', $cap['I']);
$go($N1->id);
$sent('fx:' . $N1->id . ':');
$captured = array();
RSL_Requests::request($T['K']->id, $N1->id, 'cant_make', $cap['K']);
$nk = $notice_for($nm('K'));
$check('the notice never names an opponent that had already pulled out', strpos($nk, 'its players are emailed that it can\'t play. Mark it handled') !== false
    && strpos($nk, $nm('I') . ' is emailed') === false, $nk);
$go($N1->id);
$check('both teams pull out: the second hears there\'s no late fee; the first hears nothing more', strpos($body($N1->id, $T['K']->id, 3, $cap['K']), 'The other team had already pulled out, so there\'s no late fee.') !== false
    && $state_v($N1->id, $T['I']->id) === 2 && $state_v($N1->id, $T['K']->id) === 3);
$sent('fx:' . $N1->id . ':');
RSL_Requests::cancel($req_i->id, $cap['I']);
$go($N1->id);
$check('...then the first takes it back: it hears its game is off (still not charged); the second hears nothing', $state_v($N1->id, $T['I']->id) === 3
    && strpos($body($N1->id, $T['I']->id, 3, $cap['I']), $nm('K') . ' can\'t make Round 2') !== false && $state_v($N1->id, $T['K']->id) === 3);
$sent('fx:' . $N1->id . ':');

// --- 18. check_publish() and the league giving the other team another game --------------------
RSL_Fixtures::publish_night($N1->id, false);
foreach (RSL_Fixtures::games_for_night($N1->id) as $x) {
    if (intval($x->home_team_id) === $C || intval($x->away_team_id) === $C) {
        RSL_Fixtures::delete_game($x->id);
    }
}
$wpdb->update(RSL_Database::table('requests'), array('requested_at' => date('Y-m-d H:i:s', current_time('timestamp') - 600)), array('id' => $req_c->id));
$drawn = $game($N1, $T['C'], $T['L'], 2, '20:00');
$refused = RSL_Fixtures::check_publish($N1->id);
$check('check_publish(): refused for a game drawn after a live can\'t-make-it', is_wp_error($refused) && $refused->get_error_code() === 'rsl_cant_make'
    && strpos($refused->get_error_message(), $nm('C') . ' told the league it can\'t make this night but has a game drawn since.') === 0, is_wp_error($refused) ? $refused->get_error_message() : 'allowed');
RSL_Fixtures::delete_game($drawn->id);
$game($N1, $T['D'], $T['L'], 2, '20:00');
$check('...allowed for games drawn before (Falcons, Geckos and Kites still out of theirs)', RSL_Fixtures::check_publish($N1->id) === true);
RSL_Fixtures::publish_night($N1->id);
// 17: a press in the 15 minutes after Publish: the wait is to then, never "5 minutes".
$captured = array();
$req_b = RSL_Requests::request($B, $N1->id, 'cant_make', $cap['B']);
$nb = $notice_for($nm('B'));
$check('pressed in the 15 minutes after Publish: the wait in words is to the end of them', (strpos($nb, 'within 15 minutes') !== false || strpos($nb, 'within 14 minutes') !== false)
    && strpos($nb, 'within 5 minutes') === false, $nb);
RSL_Requests::cancel($req_b->id, $cap['B']);
$go($N1->id);
$cout = $body($N1->id, $C, 3, $cap['C']);
$check('the team whose game was removed after it pulled out: a change saying it told the league, never that it sits out',
    strpos($cout, $nm('C') . ' has no game on ' . $long($N1) . ': it told the league it can\'t make that night.') !== false && strpos($cout, 'sits out') === false, $cout);
$check('...and the other team (given a standby opponent) and the standby team hear what changed', strpos($body($N1->id, $D, 3, $cap['D']), $nm('D') . ' plays ' . $nm('L') . ' at 8pm') !== false
    && $mail($N1->id, $T['L']->id, 2, $cap['L']));
$sent('fx:' . $N1->id . ':');
// The portal's flash after a press.
wp_set_current_user($cap['A']);
RSL_Portal::process(array('rsl_nonce' => wp_create_nonce('rsl_front'), 'rsl_front' => 1, 'do' => 'cant_make', 'team_id' => $A, 'night_id' => $N1->id, 'back' => RSL_Public::team_url($T['A'])));
$flash = get_transient(RSL_Portal::FLASH_PREFIX . $cap['A']);
$check('the flash: thanks, who is emailed unless they take it back, then the fee; never be in touch',
    is_array($flash) && strpos($flash['message'], 'Thanks for letting us know. Unless you press We can make it after all within 5 minutes, your players are emailed that the team can\'t play, and ' . $nm('B') . ' is emailed that the game is off.') === 0
    && strpos($flash['message'], 'It\'s past the free cut-off, so a late fee of $150') !== false && strpos($flash['message'], 'be in touch') === false, is_array($flash) ? $flash['message'] : '');
$req_a2 = RSL_Requests::for_night($N1->id, 'cant_make')[$A];
RSL_Requests::cancel($req_a2->id, $cap['A']);
wp_set_current_user(0);
RSL_Payments::save_settings(array('free_cancel_hours' => 0));

// --- 20. A night taken down after the emails went (night 4); 19. then made a bye --------------
$N3 = $n[3];
$game($N3, $T['A'], $T['B'], 1, '19:00');
$game($N3, $T['C'], $T['D'], 1, '20:00');
$backdate($N3->id);
RSL_Fixtures::publish_night($N3->id);
$add_filter('rsl_fixture_mail_seconds', '__return_zero');
$go($N3->id);
RSL_Fixture_Mail::run($N3->id, true);
remove_filter('rsl_fixture_mail_seconds', '__return_zero');
$first_rows = $rows('fx:' . $N3->id . ':');
$wpdb->update($outbox, array('sent_at' => current_time('mysql')), array('id' => $first_rows[0]->id));
$check('a run cut short leaves the night\'s other emails unmade', count($first_rows) === 2, (string) count($first_rows));
RSL_Fixtures::publish_night($N3->id, false);
$a3 = RSL_Fixture_Mail::ask($N3->id);
$check('unpublished after an email went: pulled since now, a run at once, and the unsent row taken out of the queue there and then (no send run can send it first)',
    abs($a3['pulled_since'] - time()) <= 5 && $a3['due'] > 0 && $a3['due'] <= time() && count($rows('fx:' . $N3->id . ':')) === 1 && $a3['swept_rows'] === 1, json_encode($a3));
$check('the unpublish notice: how many went, the rest taken out, the hour, and how to call it off', strpos(RSL_Fixture_Mail::publish_notice($N3, false, false), '1 email about this night has gone out. The rest are taken out of the queue; a few may go before that happens. If the night isn\'t published again by ') === 0);
RSL_Fixture_Mail::run($N3->id, true);
$left = $rows('fx:' . $N3->id . ':');
$a3 = RSL_Fixture_Mail::ask($N3->id);
$check('the sweep withdraws every unsent row of the night, never one that went, once', count($left) === 1 && $left[0]->id === $first_rows[0]->id && $a3['swept'] === $a3['pulled_since']
    && abs($a3['due'] - ($a3['pulled_since'] + 3600)) <= 1);
$check('the Fixtures screen says when they\'re told it\'s being changed', strpos(RSL_Fixture_Mail::status_line(RSL_Courts::get_night($N3->id)), 'Players emailed about this night are told from ') === 0);
RSL_Fixture_Mail::run($N3->id, true);
$check('a run before the hour sends nothing', count($rows('fx:' . $N3->id . ':')) === 1);
RSL_Fixtures::publish_night($N3->id);
$check('the Publish notice after a sweep: the swept players get the first email then', strpos(RSL_Fixture_Mail::publish_notice($N3, true, false), 'Players who hadn\'t been sent the first email before Unpublish get it then.') !== false);
$go($N3->id);
$v2 = 0;
foreach ($rows('fx:' . $N3->id . ':') as $r) { $v2 += explode(':', $r->dedupe)[3] === '1' ? 0 : 1; }
$check('published again unchanged within the hour: the swept readers get version 1, nobody gets a second email', $v2 === 0
    && $count('fx:' . $N3->id . ':' . $A . ':1:') === count(RSL_Teams::members($A)) - 1
    && $state_v($N3->id, $A) === 1);
$sent('fx:' . $N3->id . ':');
RSL_Fixtures::publish_night($N3->id, false);
RSL_Fixture_Mail::run($N3->id, true);
$ask_set($N3->id, array('pulled_since' => time() - 3660, 'swept' => time() - 3660, 'due' => time() - 1));
RSL_Fixture_Mail::run($N3->id, true);
$red = $mail($N3->id, $A, 2, $p['A1']);
$check('still down after an hour: being changed, to the readers already emailed (urgent), promising nothing', $red && $red->subject === 'Round 4, ' . $short($N3) . ': the fixtures are being changed'
    && strpos($red->body, 'The league has taken the Round 4 fixtures for ' . $long($N3) . ' off the website, so what we emailed you about ' . $nm('A') . '\'s night may change.') !== false
    && intval($red->priority) === RSL_Mail::PRIORITY_URGENT && stripos($red->body, 'email you') === false, $red ? $red->body : 'none');
$check('...never to an opted-out player who wasn\'t sent the first email', !$mail($N3->id, $A, 2, $p['A4']));
$redoing_rows = $count('fx:' . $N3->id . ':');
RSL_Fixture_Mail::run($N3->id, true);
$check('a later run while still down doesn\'t withdraw the being-changed rows', $count('fx:' . $N3->id . ':') === $redoing_rows);
$sent('fx:' . $N3->id . ':');
RSL_Fixtures::publish_night($N3->id);
$go($N3->id);
$bs = $mail($N3->id, $A, 3, $p['A1']);
$check('published again unchanged: no change, with the game', $bs && $bs->subject === 'Round 4, ' . $short($N3) . ': no change for ' . $nm('A')
    && strpos($bs->body, 'The Round 4 fixtures for ' . $long($N3) . ' are back up, and nothing has changed for ' . $nm('A') . '.') !== false
    && strpos($bs->body, $nm('A') . ' plays ' . $nm('B') . ' at 7pm') !== false, $bs ? $bs->body : 'none');
$sent('fx:' . $N3->id . ':');
$remake($N3, array(array($T['A'], $T['C'], 1, '19:00'), array($T['B'], $T['D'], 1, '20:00')));
$go($N3->id);
$check('published again changed: changed', strpos($body($N3->id, $A, 4, $p['A1']), 'has changed since we emailed you.') !== false);
$sent('fx:' . $N3->id . ':');
// 19. Called off in advance: unpublish, clear, make it a bye.
RSL_Fixtures::publish_night($N3->id, false);
foreach (RSL_Fixtures::games_for_night($N3->id) as $x) { RSL_Fixtures::delete_game($x->id); }
$fired = array();
RSL_Courts::set_night_type($N3->id, 'bye', 'Hall closed');
$a3 = RSL_Fixture_Mail::ask($N3->id);
$check('a bye fires type, and asks for a run 5 minutes on; the notice says so', $fired === array(array(intval($N3->id), 'type')) && abs($a3['due'] - (time() + 300)) <= 5
    && strpos(RSL_Fixture_Mail::type_notice($N3->id), 'Teams already emailed about this night are emailed that it\'s off. Change it back before ') === 0, json_encode($fired));
$go($N3->id);
$off = $mail($N3->id, $A, 5, $p['A1']);
$check('the bye: night off, with the note, named by the round it was emailed as (never Bye)', $off && $off->subject === 'No league games on ' . $short($N3)
    && strpos($off->body, 'Round 4 on ' . $long($N3) . ' is off: there are no league games that night. ' . $nm('A') . ' isn\'t charged for it.') !== false
    && strpos($off->body, 'The league\'s note: Hall closed') !== false && strpos($off->body, 'Bye') === false, $off ? $off->body : 'none');
$check('...to every team that was emailed about the night', $count('fx:' . $N3->id . ':' . $T['K']->id . ':') > 0
    && $mail($N3->id, $T['U']->id, 2, $cap['U']));

// --- 12. Finals (night 5) ----------------------------------------------------------------------
$N4 = $n[4];
$game($N4, $T['A'], $T['B'], 1, '19:00');
$backdate($N4->id);
RSL_Requests::record_unpaid($T['J']->id, $N4->id);
RSL_Fixtures::publish_night($N4->id);
// Every game taken: the ref and supervisor jobs claimed first.
$fg = RSL_Fixtures::games_for_night($N4->id);
RSL_Officials::claim_ref($fg[0]->id, $both, $admin);
RSL_Officials::claim_supervisor($N4->id, $hall->id, $sup, $admin);
$go($N4->id);
$fa = $body($N4->id, $A, 1, $p['A1']);
$check('finals: a team with a finals game gets it, with the finals cut-off line', strpos($fa, $nm('A') . ' plays ' . $nm('B') . ' at 7pm') !== false
    && strpos($fa, 'Can\'t make it? Tell your captain straight away.') !== false, $fa);
$check('finals: a team with no finals game gets nothing, an unpaid one included', $count('fx:' . $N4->id . ':' . $T['J']->id . ':') === 0 && $count('fx:' . $N4->id . ':' . $H . ':') === 0);
$jn = $jobs($N4->id, $ref);
$check('ref jobs with every game taken: the fixtures are out, nothing to claim, never "open"', $jn && strpos($jn->body, 'The jobs you can claim that night are all taken.') !== false
    && stripos($jn->subject . $jn->body, 'open') === false && strpos($jn->body, 'Games without a ref') === false, $jn ? $jn->body : 'none');

// --- 24. The switches; 23. a season that isn't current (night 6) ------------------------------
$N5 = $n[5];
$game($N5, $T['A'], $T['B'], 1, '19:00');
$game($N5, $T['C'], $T['D'], 1, '20:00');
$backdate($N5->id);
RSL_Mail_Texts::save_switches(array('cant_make' => 1, 'ref_jobs' => 1)); // weekly fixtures emails off
update_option(RSL_Seasons::CURRENT_OPTION, '2097-post');
RSL_Fixtures::publish_night($N5->id);
$check('the Publish notice with the weekly fixtures emails off, and the ref jobs email waiting for the season',
    strpos(RSL_Fixture_Mail::publish_notice($N5, true, false), 'Weekly fixtures emails are switched off (Social League > Emails), so players aren\'t emailed.') === 0
    && strpos(RSL_Fixture_Mail::publish_notice($N5, true, false), 'The ref jobs email waits until ' . RSL_Seasons::short_label($season) . ' is the current season') !== false);
$go($N5->id);
$s5 = RSL_Fixture_Mail::state($N5->id);
$check('weekly fixtures emails off: nothing queued, the versions recorded quiet', $count('fx:' . $N5->id . ':') === 0 && $s5 && !empty($s5['teams'][$A]['hist'][1]['quiet']));
$check('a season that isn\'t current: the ref jobs email waits', $s5['jobs'] === 'wait' && RSL_Fixture_Mail::ask($N5->id)['jobs_wait'] === true && !$jobs($N5->id, $ref));
RSL_Mail_Texts::save_switches(array('fixtures' => 1, 'cant_make' => 1, 'ref_jobs' => 1));
$go($N5->id);
$check('switched on again: nothing for that night until it changes', $count('fx:' . $N5->id . ':') === 0);
update_option(RSL_Seasons::CURRENT_OPTION, $season);
$lift();
$catch_up_only(array($N5->id));
$rehold();
$check('the catch-up sends the waiting ref jobs email once the season is current', $jobs($N5->id, $ref) && RSL_Fixture_Mail::state($N5->id)['jobs'] === 'done'
    && RSL_Fixture_Mail::ask($N5->id)['jobs_wait'] === false);
$ask_set($N5->id, array('due' => 0));
$game($N5, $T['E'], $T['F'], 2, '19:00'); // a game added on a published night (the data layer)
$check('a game added on a published night asks for a run 5 minutes on', abs(RSL_Fixture_Mail::ask($N5->id)['due'] - (time() + 300)) <= 5);
$go($N5->id);
$check('...then the teams it changed get their (first) email', $mail($N5->id, $E, 2, $p['E1']) && strpos($body($N5->id, $E, 2, $p['E1']), $nm('E') . ' plays ' . $nm('F')) !== false
    && $count('fx:' . $N5->id . ':' . $A . ':') === 0);
RSL_Mail_Texts::save_switches(array('fixtures' => 1, 'ref_jobs' => 1)); // can't-make-it emails off
$captured = array();
$req_c5 = RSL_Requests::request($C, $N5->id, 'cant_make', $cap['C']);
$check('can\'t-make-it emails off: the notice keeps its old line', strpos($notice_for($nm('C')), 'Sort it out with the other team, then mark it handled on Social League > Fixtures:') !== false);
$go($N5->id);
$check('...and nothing to either team (the versions quiet)', $count('fx:' . $N5->id . ':' . $C . ':') === 0 && $count('fx:' . $N5->id . ':' . $D . ':') === 0 && $state_v($N5->id, $C) === 2);
RSL_Requests::cancel($req_c5->id, $admin);
RSL_Mail_Texts::save_switches(array('fixtures' => 1, 'cant_make' => 1, 'ref_jobs' => 1));
// A bye later: the teams were never sent anything about the night (all quiet), so nobody hears, the opted-out included.
RSL_Fixtures::publish_night($N5->id, false);
foreach (RSL_Fixtures::games_for_night($N5->id) as $x) { RSL_Fixtures::delete_game($x->id); }
RSL_Courts::set_night_type($N5->id, 'bye', '');
$go($N5->id);
$check('with the weekly fixtures emails off at Publish, a bye later sends nobody anything (the opted-out player included)', $count('fx:' . $N5->id . ':' . $A . ':') === 0);
RSL_Courts::set_night_type($N5->id, 'regular');

// --- 21. A night removed (night 7), and a renumbering --------------------------------------------
$N6 = $n[6];
$game($N6, $T['A'], $T['B'], 1, '19:00');
$backdate($N6->id);
RSL_Mail_Texts::save_switches(array('fixtures' => 1, 'cant_make' => 1)); // ref jobs emails off
RSL_Fixtures::publish_night($N6->id);
$go($N6->id);
$check('ref jobs emails off: jobs off, nothing to the refs', RSL_Fixture_Mail::state($N6->id)['jobs'] === 'off' && !$jobs($N6->id, $ref));
// A ref jobs email waiting for its season, then switched off: the catch-up must stop running the night.
$s6 = RSL_Fixture_Mail::state($N6->id);
$s6['jobs'] = 'wait';
update_option(RSL_Fixture_Mail::STATE_PREFIX . $N6->id, $s6, false);
$ask_set($N6->id, array('jobs_wait' => true));
$go($N6->id);
$check('a waiting ref jobs email switched off: jobs off and the asks no longer waiting (the catch-up stops running the night)',
    RSL_Fixture_Mail::state($N6->id)['jobs'] === 'off' && RSL_Fixture_Mail::ask($N6->id)['jobs_wait'] === false && !$jobs($N6->id, $ref));
RSL_Mail_Texts::save_switches(array('fixtures' => 1, 'cant_make' => 1, 'ref_jobs' => 1));
$sent('fx:' . $N6->id . ':');
$label6 = RSL_Fixture_Mail::state($N6->id)['label'];
RSL_Fixtures::publish_night($N6->id, false);
foreach (RSL_Fixtures::games_for_night($N6->id) as $x) { RSL_Fixtures::delete_game($x->id); }
$n_before = $count('fx:' . $N6->id . ':');
$fired = array();
$deleted = array();
$on_deleted = function ($row) use (&$deleted) { $deleted[] = $row; };
$add_filter('rsl_night_deleted', $on_deleted, 5, 1);
RSL_Courts::save_settings($season, array('start' => date('Y-m-d', strtotime($today . ' +1 day')), 'end' => $n[5]->night_date,
    'weekday' => intval(date('w', strtotime($today . ' +2 days'))), 'minutes' => array('ranked' => 60, 'unranked' => 60)));
RSL_Courts::generate_nights($season);
$a6 = RSL_Fixture_Mail::ask($N6->id);
$check('a night removed: rsl_night_deleted with its row, the asks entry marked gone, nothing queued in that request',
    !RSL_Courts::get_night($N6->id) && count($deleted) === 1 && intval($deleted[0]->id) === intval($N6->id) && $a6 && $a6['gone'] === true
    && $count('fx:' . $N6->id . ':') === $n_before && RSL_Fixture_Mail::deleted_words() !== '');
RSL_Fixture_Mail::run($N6->id, true);
$off6 = $mail($N6->id, $A, 2, $p['A1']);
$check('the run: night off with the label and date it was emailed under, no note; then the asks entry and the state are gone', $off6
    && strpos($off6->body, $label6 . ' on ' . $long($N6) . ' is off: there are no league games that night.') !== false && strpos($off6->body, 'note') === false
    && RSL_Fixture_Mail::ask($N6->id) === null && RSL_Fixture_Mail::state($N6->id) === null, $off6 ? $off6->body : 'none');
$n_rows = $count('fx:' . $N0->id . ':');
RSL_Courts::save_settings($season, array('start' => date('Y-m-d', strtotime($today . ' -6 days')), 'end' => $n[5]->night_date,
    'weekday' => intval(date('w', strtotime($today . ' +2 days'))), 'minutes' => array('ranked' => 60, 'unranked' => 60)));
RSL_Courts::generate_nights($season);
foreach (RSL_Courts::nights($season) as $x) { if (!in_array(intval($x->id), $night_ids, true)) { $night_ids[] = intval($x->id); } }
$labels_now = RSL_Fixtures::round_labels($season);
$go($N0->id);
$check('a night added before it (renumbering): nothing is sent', $labels_now[$N0->id] === 'Round 2' && $count('fx:' . $N0->id . ':') === $n_rows);

// --- 27. The time budget under WP-cron ---------------------------------------------------------
$s0 = RSL_Fixture_Mail::state($N0->id);
$ask_set($N0->id, array('due' => time() - 1, 'not_before' => time() - 1));
RSL_Teams::add_member($T['A']->id, $mk('pa6', 'Cassian')); // something the run would queue
$add_filter('wp_doing_cron', '__return_true');
$_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 25;
$n_rows = $count('fx:' . $N0->id . ':');
RSL_Fixture_Mail::run($N0->id, true);
$drained = RSL_Mail::drain();
remove_filter('wp_doing_cron', '__return_true');
$_SERVER['REQUEST_TIME_FLOAT'] = $server_time;
$check('under WP-cron with the request 25 s old: run() decides nothing, drain() claims nothing', $count('fx:' . $N0->id . ':') === $n_rows
    && RSL_Fixture_Mail::state($N0->id) === $s0 && $drained === array(0, 0));
$go($N0->id);
$check('...and the next run does it', $count('fx:' . $N0->id . ':') === $n_rows + 1);

// --- 28. baseline() ---------------------------------------------------------------------------
$xb = date('Y-m-d', strtotime($today . ' +50 days'));
$wpdb->insert(RSL_Database::table('nights'), array('season' => $season, 'night_date' => $xb, 'type' => 'regular'));
$XB = RSL_Courts::get_night($wpdb->insert_id);
$extra_nights[] = intval($XB->id);
$night_ids[] = intval($XB->id);
$game($XB, $T['A'], $T['B'], 1, '19:00');
$backdate($XB->id);
RSL_Fixtures::publish_night($XB->id);
$asks = get_option(RSL_Fixture_Mail::ASK_OPTION, array());
unset($asks[intval($XB->id)]);
update_option(RSL_Fixture_Mail::ASK_OPTION, $asks, false); // as if published before 0.24.0
RSL_Fixture_Mail::baseline();
$sb = RSL_Fixture_Mail::state($XB->id);
$check('baseline(): a night published before the upgrade gets quiet versions and an asks entry with nothing due', $sb && !empty($sb['teams'][$A]['hist'][1]['quiet'])
    && $sb['teams'][$A]['told'] === 'v' && $sb['jobs'] === 'done' && RSL_Fixture_Mail::ask($XB->id) && RSL_Fixture_Mail::ask($XB->id)['due'] === 0);
$go($XB->id);
$check('...a run queues nothing for it', $count('fx:' . $XB->id . ':') === 0);
// A night published under 0.24.0 whose first run hasn't happened yet (an asks entry, no state): never settled.
$xb2 = date('Y-m-d', strtotime($today . ' +51 days'));
$wpdb->insert(RSL_Database::table('nights'), array('season' => $season, 'night_date' => $xb2, 'type' => 'regular'));
$XB2 = RSL_Courts::get_night($wpdb->insert_id);
$extra_nights[] = intval($XB2->id);
$night_ids[] = intval($XB2->id);
$game($XB2, $T['A'], $T['B'], 1, '19:00');
$backdate($XB2->id);
RSL_Fixtures::publish_night($XB2->id);
$a_xb2 = RSL_Fixture_Mail::ask($XB2->id);
RSL_Fixture_Mail::baseline();
$check('baseline() leaves a night published under 0.24.0 alone while its first run is still to come', RSL_Fixture_Mail::state($XB2->id) === null
    && RSL_Fixture_Mail::ask($XB2->id) === $a_xb2 && $a_xb2['due'] > time());
$go($XB2->id);
$check('...so its first run emails it', $count('fx:' . $XB2->id . ':' . $A . ':1:') > 0);
$game($XB, $T['A'], $T['C'], 2, '20:00');
$go($XB->id);
$xb_mail = $mail($XB->id, $A, 2, $p['A1']);
$check('...a later change: the first-email wording to readers with no earlier row', $xb_mail && strpos($xb_mail->subject, ': ' . $nm('A') . ' has 2 games') !== false
    && strpos($xb_mail->body, 'since we emailed you') === false, $xb_mail ? $xb_mail->subject : 'none');

// --- 25. The hold; 26. the catch-up and pruning ------------------------------------------------
$asks = get_option(RSL_Fixture_Mail::ASK_OPTION, array());
foreach ($night_ids as $id) {
    if (isset($asks[$id])) { $asks[$id]['touched'] = 1; }
}
update_option(RSL_Fixture_Mail::ASK_OPTION, $asks, false);
$started = time();
$mk_night = function ($days) use ($wpdb, $season, $today, &$extra_nights, &$night_ids) {
    $wpdb->insert(RSL_Database::table('nights'), array('season' => $season, 'night_date' => date('Y-m-d', strtotime($today . ' +' . $days . ' days')), 'type' => 'regular'));
    $id = intval($wpdb->insert_id);
    $extra_nights[] = $id;
    $night_ids[] = $id;
    return RSL_Courts::get_night($id);
};
$X1 = $mk_night(57);
$game($X1, $T['A'], $T['B'], 1, '19:00');
RSL_Fixtures::publish_night($X1->id);
$X2 = $mk_night(64);
$game($X2, $T['A'], $T['B'], 1, '19:00');
RSL_Fixtures::publish_night($X2->id);
RSL_Fixtures::publish_night($X2->id, false);
$X3 = $mk_night(71);
$game($X3, $T['A'], $T['B'], 1, '19:00');
RSL_Fixtures::publish_night($X3->id);
$wpdb->delete(RSL_Database::table('games'), array('night_id' => $X3->id));
$wpdb->delete(RSL_Database::table('ledger'), array('night_id' => $X3->id));
$wpdb->delete(RSL_Database::table('nights'), array('id' => $X3->id));
$ask_set($X1->id, array('due' => time() - 120, 'not_before' => time() - 120));
RSL_Fixture_Mail::run($X1->id);
$catch_up_only(array($X1->id, $X2->id, $X3->id));
$check('while held: run() (not forced) and the catch-up do nothing', RSL_Fixture_Mail::state($X1->id) === null && $count('fx:' . $X1->id . ':') === 0);
RSL_Fixture_Mail::release_hold($started);
$held_after = RSL_Fixture_Mail::held();
$a1x = RSL_Fixture_Mail::ask($X1->id);
$s1x = RSL_Fixture_Mail::state($X1->id);
$check('release_hold(): a removed night\'s entry goes; a published night touched in the hold is settled quietly (nothing due); an unpublished one goes',
    !$held_after && RSL_Fixture_Mail::ask($X3->id) === null && $a1x && $a1x['due'] === 0 && $s1x && !empty($s1x['teams'][$A]['hist'][1]['quiet'])
    && RSL_Fixture_Mail::ask($X2->id) === null && RSL_Fixture_Mail::state($X2->id) === null
    && RSL_Fixture_Mail::ask($N0->id) !== null && RSL_Fixture_Mail::state($N0->id) !== null);
$catch_up_only(array($X1->id, $X2->id, $X3->id));
$check('...and the catch-up then queues nothing for them', $count('fx:' . $X1->id . ':') === 0 && $count('fx:' . $X2->id . ':') === 0);
// 26. A due in the past with no event: the catch-up runs it (a settled night: nothing to send, the due cleared).
$ask_set($X1->id, array('due' => time() - 120));
wp_clear_scheduled_hook(RSL_Fixture_Mail::HOOK, array(intval($X1->id)));
$catch_up_only(array($X1->id));
$check('the catch-up runs a night whose due passed with no event', RSL_Fixture_Mail::ask($X1->id)['due'] === 0 && $count('fx:' . $X1->id . ':') === 0);
$rehold();
$ask_set(2000000000, array('due' => 0, 'date' => date('Y-m-d', strtotime($today . ' -3 days')), 'season' => $season));
RSL_Fixture_Mail::hourly();
$check('the hourly job forgets a night more than two days gone', RSL_Fixture_Mail::ask(2000000000) === null);

// --- 15. The league page's Emails card ----------------------------------------------------------
$portal = new RSL_Portal();
$view = function ($as) use ($portal) {
    wp_set_current_user($as);
    $_GET = array();
    RSL_Portal::flush_menu_state();
    delete_transient(RSL_Portal::FLASH_PREFIX . $as);
    return (string) $portal->render();
};
$front = function ($as, $fields) {
    wp_set_current_user($as);
    delete_transient(RSL_Portal::FLASH_PREFIX . $as);
    $to = RSL_Portal::process(array_merge(array('rsl_nonce' => wp_create_nonce('rsl_front')), $fields));
    $f = get_transient(RSL_Portal::FLASH_PREFIX . $as);
    delete_transient(RSL_Portal::FLASH_PREFIX . $as);
    return array((string) $to, is_array($f) ? (string) $f['message'] : '');
};
$card = function ($html) {
    $a = strpos($html, 'id="rsl-emails"');
    $b = $a === false ? false : strpos($html, '</details>', $a);
    return $a === false || $b === false ? '' : substr($html, $a, $b - $a);
};
$ticked = function ($html, $name) { return strpos($html, 'name="' . $name . '" value="1" checked=\'checked\'') !== false; };
$reg = RSL_Players::register($p['A2'], array('level' => 'social', 'years' => '1to3'));
RSL_Players::set_mail_prefs($p['A2'], array('weekly' => true, 'jobs' => true));
$c = $card($view($p['A2']));
$check('the league page: a registered player has the Emails card, the weekly tick on by default, no ref jobs tick (not an official)',
    !is_wp_error($reg) && $c !== '' && $ticked($c, 'weekly') && strpos($c, 'name="jobs"') === false
    && strpos($c, 'Email me my team\'s game each week') !== false
    && strpos($c, 'This stops only the weekly email. You\'ll still hear if your game changes or is called off, or if your team is left out for owing money. Captains always get it.') !== false, $c);
list($to, $said) = $front($p['A2'], array('do' => 'email_prefs', 'weekly_shown' => '1', 'jobs_shown' => '1'));
$check('saving with the weekly tick off: the meta is written, the flash says so, back to the card; a jobs tick from someone who isn\'t an official is ignored',
    get_user_meta($p['A2'], RSL_Players::WEEKLY_OFF_META, true) === '1' && get_user_meta($p['A2'], RSL_Players::JOBS_OFF_META, true) === ''
    && $said === 'Your email choices are saved.' && $to === RSL_Portal::url() . '#rsl-emails', $to . ' | ' . $said);
$c = $card($view($p['A2']));
$check('...and the card shows it off', $c !== '' && !$ticked($c, 'weekly') && strpos($c, 'name="weekly"') !== false);
$front($p['A2'], array('do' => 'email_prefs', 'weekly_shown' => '1', 'weekly' => '1'));
$check('ticked again: on (the meta gone)', get_user_meta($p['A2'], RSL_Players::WEEKLY_OFF_META, true) === '' && RSL_Players::mail_prefs($p['A2'])['weekly']);
$front($p['A2'], array('do' => 'email_prefs'));
$check('a form that showed no tick changes nothing', RSL_Players::mail_prefs($p['A2']) === array('weekly' => true, 'jobs' => true));
// An unregistered supervisor (added by email): the card above the register form, the jobs tick only.
$html = $view($sup);
$c = $card($html);
$check('an unregistered supervisor: the card above the register form, the ref jobs tick only, on by default',
    !RSL_Players::is_registered($sup) && $c !== '' && $ticked($c, 'jobs') && strpos($c, 'name="weekly"') === false
    && strpos($c, 'Email me when a night\'s fixtures are out, with the ref jobs') !== false
    && strpos($html, 'Register for the Reds Social League') !== false && strpos($html, 'id="rsl-emails"') < strpos($html, 'Register for the Reds Social League'), $c);
$front($sup, array('do' => 'email_prefs', 'jobs_shown' => '1', 'weekly' => '1'));
$check('...saving it turns the ref jobs email off and never writes the weekly choice', get_user_meta($sup, RSL_Players::JOBS_OFF_META, true) === '1'
    && get_user_meta($sup, RSL_Players::WEEKLY_OFF_META, true) === '' && !$ticked($card($view($sup)), 'jobs'));
RSL_Players::set_mail_prefs($sup, array('jobs' => true));
$check('someone who is neither registered nor an official has no card', $card($view($applied)) === '');
$reg = RSL_Players::register($both, array('level' => 'social', 'years' => '1to3'));
$c = $card($view($both));
$check('a registered ref and supervisor: both ticks', !is_wp_error($reg) && $ticked($c, 'weekly') && $ticked($c, 'jobs'), $c);
wp_set_current_user(0);

// --- The night of today: started (8, 16, 19) --------------------------------------------------
$now_local = current_time('timestamp');
if (intval(date('G', $now_local)) >= 22 || intval(date('G', $now_local)) < 1) {
    echo "SKIP: the started-night checks (run between 1am and 10pm)\n";
} else {
    $wpdb->insert(RSL_Database::table('nights'), array('season' => $season, 'night_date' => $today, 'type' => 'regular'));
    $TN = RSL_Courts::get_night($wpdb->insert_id);
    $extra_nights[] = intval($TN->id);
    $night_ids[] = intval($TN->id);
    $wpdb->insert(RSL_Database::table('games'), array('season' => $season, 'night_id' => $TN->id, 'division' => 'ranked', 'venue_id' => $hall->id,
        'court_id' => $court[1], 'start_time' => '23:00', 'end_time' => '23:59', 'home_team_id' => $A, 'away_team_id' => $B, 'status' => 'scheduled',
        'created_at' => date('Y-m-d H:i:s', $now_local - HOUR_IN_SECONDS)));
    RSL_Fixtures::publish_night($TN->id);
    $go($TN->id);
    $sent('fx:' . $TN->id . ':');
    $wpdb->update(RSL_Database::table('games'), array('start_time' => '00:00'), array('night_id' => $TN->id));
    $TN = RSL_Courts::get_night($TN->id);
    $check('today\'s night has started (its game at midnight)', RSL_Fixtures::has_started($TN));
    $check('the Publish notice for a night that starts before the emails would go', RSL_Fixture_Mail::publish_notice($TN, true, false) === 'The night starts before the emails would go, so nobody is emailed about it.');
    $n_rows = $count('fx:' . $TN->id . ':');
    RSL_Requests::request($A, $TN->id, 'cant_make', $cap['A']);
    $go($TN->id);
    $check('a can\'t-make-it for a game already started: nothing to either team', $count('fx:' . $TN->id . ':') === $n_rows && $state_v($TN->id, $B) === 1);
    // One of its emails still unsent when it is called off.
    $tn_unsent = $rows('fx:' . $TN->id . ':')[0];
    $wpdb->update($outbox, array('sent_at' => null), array('id' => $tn_unsent->id));
    $fired = array();
    RSL_Fixtures::publish_night($TN->id, false, true);
    $check('called off after it started: called_off, the night closed, and nothing is sent', $fired === array(array(intval($TN->id), 'called_off'))
        && RSL_Fixture_Mail::ask($TN->id)['closed'] === true && RSL_Fixture_Mail::publish_notice($TN, false, true) === 'Nobody is emailed about a night that has started.');
    $go($TN->id);
    $check('...nothing ever again, and an email about it still unsent is taken out of the queue', $count('fx:' . $TN->id . ':') === $n_rows - 1
        && !$wpdb->get_var($wpdb->prepare("SELECT id FROM $outbox WHERE id = %d", $tn_unsent->id)));
    // A night that has started with no state (its first emails never went): a can't-make-it promises nobody an email.
    // A season has one night a date, so the closed night above moves to yesterday first.
    $wpdb->update(RSL_Database::table('nights'), array('night_date' => date('Y-m-d', strtotime($today . ' -1 day'))), array('id' => $TN->id));
    $wpdb->insert(RSL_Database::table('nights'), array('season' => $season, 'night_date' => $today, 'type' => 'regular'));
    $TN2 = RSL_Courts::get_night($wpdb->insert_id);
    $extra_nights[] = intval($TN2->id);
    $night_ids[] = intval($TN2->id);
    foreach (array(array($A, $B, '00:00', '00:59'), array($C, $D, '23:00', '23:59')) as $tg) {
        $wpdb->insert(RSL_Database::table('games'), array('season' => $season, 'night_id' => $TN2->id, 'division' => 'ranked', 'venue_id' => $hall->id,
            'court_id' => $court[2], 'start_time' => $tg[2], 'end_time' => $tg[3], 'home_team_id' => $tg[0], 'away_team_id' => $tg[1], 'status' => 'scheduled',
            'created_at' => date('Y-m-d H:i:s', $now_local - HOUR_IN_SECONDS)));
    }
    RSL_Fixtures::publish_night($TN2->id);
    $TN2 = RSL_Courts::get_night($TN2->id);
    $check('a night that started before its first emails went: no state, and a can\'t-make-it for a game still ahead promises no email',
        RSL_Fixtures::has_started($TN2) && RSL_Fixture_Mail::ask($TN2->id) !== null && RSL_Fixture_Mail::state($TN2->id) === null
        && RSL_Fixture_Mail::cant_make_confirm_words($TN2, $C) === '' && RSL_Fixture_Mail::cant_make_flash_words($TN2, $C) === ''
        && RSL_Fixture_Mail::cant_make_notice_words($TN2, RSL_Teams::get($C)) === '');
}

} catch (Throwable $thrown) {
    $fails++;
    echo 'FAIL: threw ' . get_class($thrown) . ': ' . $thrown->getMessage() . ' (line ' . $thrown->getLine() . ")\n";
} finally {
// --- Cleanup (runs after a failure too) ------------------------------------------------------------
wp_set_current_user(0);
foreach ($filters as $f) {
    remove_filter($f[0], $f[1], $f[2]);
}
remove_filter('rsl_fixture_mail_seconds', '__return_zero');
remove_filter('rsl_membership_source_available', '__return_false');
remove_filter('wp_doing_cron', '__return_true');
$_SERVER['REQUEST_TIME_FLOAT'] = $server_time;
$team_ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM " . RSL_Database::table('teams') . " WHERE season = %s", $season));
foreach ($team_ids as $tid) {
    $wpdb->delete(RSL_Database::table('requests'), array('team_id' => $tid));
    $wpdb->delete(RSL_Database::table('team_members'), array('team_id' => $tid));
    $wpdb->delete(RSL_Database::table('ledger'), array('team_id' => $tid));
    $wpdb->delete(RSL_Database::table('teams'), array('id' => $tid));
}
foreach (array_merge(RSL_Courts::nights($season), array_map(function ($id) { return (object) array('id' => $id); }, $night_ids)) as $x) {
    $id = intval($x->id);
    $wpdb->delete(RSL_Database::table('jobs'), array('night_id' => $id));
    $wpdb->delete(RSL_Database::table('night_courts'), array('night_id' => $id));
    $wpdb->delete(RSL_Database::table('night_venues'), array('night_id' => $id));
    $wpdb->query($wpdb->prepare("DELETE FROM $outbox WHERE dedupe LIKE %s OR dedupe LIKE %s", 'fx:' . $id . ':%', 'jobs:' . $id . ':%'));
    delete_option(RSL_Fixture_Mail::STATE_PREFIX . $id);
    wp_clear_scheduled_hook(RSL_Fixture_Mail::HOOK, array($id));
}
$asks = get_option(RSL_Fixture_Mail::ASK_OPTION, array());
if (is_array($asks)) {
    foreach (array_merge($night_ids, array(2000000000)) as $id) { unset($asks[$id]); }
    update_option(RSL_Fixture_Mail::ASK_OPTION, $asks, false);
}
$wpdb->delete(RSL_Database::table('games'), array('season' => $season));
$wpdb->delete(RSL_Database::table('nights'), array('season' => $season));
delete_transient(RSL_Stats::CACHE_PREFIX . $season);
RSL_Ratings::forget_start($season);
$settings = get_option(RSL_Courts::SETTINGS_OPTION, array());
if (is_array($settings) && isset($settings[$season])) {
    unset($settings[$season]);
    update_option(RSL_Courts::SETTINGS_OPTION, $settings, false);
}
foreach ($wpdb->get_col($wpdb->prepare("SELECT id FROM " . RSL_Database::table('venues') . " WHERE name LIKE %s", '% ' . $wpdb->esc_like((string) $suffix))) as $vid) {
    $wpdb->delete(RSL_Database::table('courts'), array('venue_id' => $vid));
    $wpdb->delete(RSL_Database::table('venues'), array('id' => $vid));
}
foreach ($users as $u) {
    if (is_int($u) && $u > 0) {
        $wpdb->delete(RSL_Database::table('officials'), array('user_id' => $u));
        $wpdb->delete(RSL_Database::table('regos'), array('user_id' => $u));
        $wpdb->delete(RSL_Database::table('players'), array('user_id' => $u)); // the Emails card's registered players
    }
}
foreach ($saved as $opt => $value) {
    if ($value === '__unset__') { delete_option($opt); } else { update_option($opt, $value); }
}
rsl_dev_delete_users($users);
rsl_dev_release_mail($hold);
}
echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
