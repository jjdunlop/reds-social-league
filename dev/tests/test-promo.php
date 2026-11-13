<?php
/**
 * The early team credit (0.26.0, RSL_Promo): a season's promo in two steps.
 * A team that registers by the date with enough players by the date is
 * FLAGGED; a flagged team is CREDITED once it has played its games. Covers
 * the pure rule (state_for()), the settings and every refusal, the schema
 * 16 columns, the automatic flag (a player joining, a team approved), the
 * automatic credit (a result saved; a forfeit and an unplayed game count
 * nothing), nothing ever applied twice (the flag, the credit, the button, a
 * second direct call), a flag that keeps its amount when the settings
 * change, switching the promo off, players who join after the date, a team
 * registered after it, a team that already met it when the promo was
 * switched on (the Apply button), games set to 0, the words players read
 * (the team form, a waiting application, the team page, the balance's
 * history) and the Team Balances box and its two actions.
 *
 *   wp eval-file dev/tests/test-promo.php
 */

if (!defined('WP_CLI') || !WP_CLI || (wp_get_environment_type() === 'production' && !getenv('RSL_DEV'))) {
    exit("Local copy only: run with wp eval-file, with RSL_DEV=1 set (docker exec -e RSL_DEV=1 ...).\n");
}
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once dirname(__DIR__) . '/lib-mail-stop.php';
global $wpdb;

$season = '2087-pre';
$other = '2087-mid1';
$suffix = time();
$hold = rsl_dev_hold_mail($suffix);
$fails = 0;
$check = function ($label, $ok, $detail = '') use (&$fails, $hold) {
    rsl_dev_park_mail($hold);
    if (!$ok) { $fails++; }
    echo ($ok ? "OK: $label\n" : "FAIL: $label" . ($detail !== '' ? " — $detail" : '') . "\n");
};
$saved = array(
    'current' => get_option(RSL_Seasons::CURRENT_OPTION, '__unset__'),
    'settings' => get_option(RSL_Payments::SETTINGS_OPTION, '__unset__'),
    'promo' => get_option(RSL_Promo::OPTION, '__unset__'),
);
$users = array();
$was_user = get_current_user_id();
update_option(RSL_Seasons::CURRENT_OPTION, $season);
delete_option(RSL_Payments::SETTINGS_OPTION);
delete_option(RSL_Promo::OPTION);
add_filter('pre_wp_mail', '__return_true');
$parked = $wpdb->get_col("SELECT id FROM " . RSL_Database::table('venues') . " WHERE active = 1");
if ($parked) { $wpdb->query("UPDATE " . RSL_Database::table('venues') . " SET active = 0 WHERE id IN (" . implode(',', array_map('intval', $parked)) . ")"); }

try {

$today = current_time('Y-m-d');
$day = function ($n) use ($today) { return date('Y-m-d', strtotime($today . ' ' . ($n < 0 ? '' : '+') . intval($n) . ' days')); };
$by = $day(5);
$ledger = RSL_Database::table('ledger');
$teams_t = RSL_Database::table('teams');
$members_t = RSL_Database::table('team_members');

// ---------------------------------------------------------------- the pure rule
$on = array('on' => true, 'by' => '2087-01-10', 'amount' => 75.0, 'players' => 6, 'games' => 3);
$off = array('on' => false, 'by' => '2087-01-10', 'amount' => 75.0, 'players' => 6, 'games' => 3);
$st = function ($s, $status, $reg, $have, $flagged, $credited, $now) { return RSL_Promo::state_for($s, $status, $reg, $have, $flagged, $credited, $now); };
$check('rule: a credit counts first, then a flag, whatever the settings say now',
    $st($off, 'active', '2087-02-01', 0, true, true, '2087-03-01') === 'credited' && $st($off, 'active', '2087-02-01', 0, true, false, '2087-03-01') === 'flagged');
$check('rule: off for a season with no promo on', $st($off, 'active', '2087-01-01', 9, false, false, '2087-01-05') === 'off');
$check('rule: registered after the date (or with no date known) is late, however many players',
    $st($on, 'active', '2087-01-11', 9, false, false, '2087-01-12') === 'late' && $st($on, 'active', '', 9, false, false, '2087-01-05') === 'late');
$check('rule: registered on the date itself is in time', $st($on, 'active', '2087-01-10', 6, false, false, '2087-01-10') === 'earned');
$check('rule: a waiting application can still earn it until the date, then has missed it',
    $st($on, 'pending', '2087-01-02', 1, false, false, '2087-01-10') === 'pending' && $st($on, 'pending', '2087-01-02', 1, false, false, '2087-01-11') === 'missed');
$check('rule: a declined or withdrawn team is out', $st($on, 'declined', '2087-01-02', 6, false, false, '2087-01-05') === 'out' && $st($on, 'withdrawn', '2087-01-02', 6, false, false, '2087-01-05') === 'out');
$check('rule: short of players is open until the date, then missed', $st($on, 'active', '2087-01-02', 5, false, false, '2087-01-10') === 'open'
    && $st($on, 'active', '2087-01-02', 5, false, false, '2087-01-11') === 'missed');
$check('rule: enough players by the date is earned, also when looked at after the date', $st($on, 'active', '2087-01-02', 6, false, false, '2087-01-05') === 'earned'
    && $st($on, 'active', '2087-01-02', 7, false, false, '2087-06-01') === 'earned');

// ---------------------------------------------------------------- settings
$d = RSL_Promo::settings($season);
$check('settings: nothing saved is off, no date, one game fee, 6 players, 3 games', $d['on'] === false && $d['by'] === '' && $d['amount'] == 75 && $d['players'] === 6 && $d['games'] === 3);
$good = array('on' => 1, 'by' => $by, 'amount' => '75', 'players' => '3', 'games' => '2');
$refused = array(
    'a season that isn\'t one' => array('nonsense', $good),
    'a date that isn\'t real' => array($season, array_merge($good, array('by' => '2087-02-30'))),
    'a date written another way' => array($season, array_merge($good, array('by' => '24/12/2086'))),
    'an amount below 0' => array($season, array_merge($good, array('amount' => '-1'))),
    'an amount over the most' => array($season, array_merge($good, array('amount' => '1001'))),
    'an amount that isn\'t a number' => array($season, array_merge($good, array('amount' => 'lots'))),
    'no players' => array($season, array_merge($good, array('players' => '0'))),
    'too many players' => array($season, array_merge($good, array('players' => '21'))),
    'half a player' => array($season, array_merge($good, array('players' => '6.5'))),
    'games below 0' => array($season, array_merge($good, array('games' => '-1'))),
    'too many games' => array($season, array_merge($good, array('games' => '21'))),
    'on with no date' => array($season, array_merge($good, array('by' => ''))),
    'on with no amount' => array($season, array_merge($good, array('amount' => '0'))),
);
$bad = array();
foreach ($refused as $what => $r) {
    $res = RSL_Promo::save($r[0], $r[1]);
    if (!is_wp_error($res) || get_option(RSL_Promo::OPTION, '__none__') !== '__none__') { $bad[] = $what; }
}
$check('settings: every bad save is refused with a sentence and nothing is written', !$bad, implode(', ', $bad));
$s = RSL_Promo::save($season, $good);
$check('settings: a good save is kept', !is_wp_error($s) && $s['on'] === true && $s['by'] === $by && $s['amount'] == 75 && $s['players'] === 3 && $s['games'] === 2
    && RSL_Promo::settings($season) === $s && RSL_Promo::settings($other)['on'] === false);
$check('settings: off can be saved with no date', !is_wp_error(RSL_Promo::save($other, array('on' => 0, 'by' => '', 'amount' => '75', 'players' => '6', 'games' => '3'))));
$check('settings: the option isn\'t autoloaded and holds no account', in_array($wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", RSL_Promo::OPTION)), array('no', 'off', 'auto-off'), true)
    && array_keys(get_option(RSL_Promo::OPTION)[$season]) === array('on', 'by', 'amount', 'players', 'games'));
$check('open(): on with the date still to come; not for a season with it off', RSL_Promo::open($season) && !RSL_Promo::open($other));

// ---------------------------------------------------------------- schema 16
$cols = $wpdb->get_col("SHOW COLUMNS FROM $teams_t");
$check('schema 16: teams has promo_amount and promo_at, and the hooks are on', RSL_Database::SCHEMA_VERSION >= 16 && RSL_Database::schema_current()
    && in_array('promo_amount', $cols, true) && in_array('promo_at', $cols, true)
    && has_action('rsl_member_added', array('RSL_Promo', 'on_change')) !== false && has_action('rsl_team_activated', array('RSL_Promo', 'on_change')) !== false
    && has_action('rsl_results_changed', array('RSL_Promo', 'on_results')) !== false);

// ---------------------------------------------------------------- a season to play in
$hall = RSL_Courts::create_venue("Promo Hall $suffix", 'ranked');
foreach (array('Q1', 'Q2') as $c) { RSL_Courts::create_court($hall->id, $c, '19:00', '22:00'); }
RSL_Courts::save_settings($season, array('start' => $day(6), 'end' => $day(34), 'weekday' => intval(date('w', strtotime($day(6)))), 'minutes' => array('ranked' => 60, 'unranked' => 60)));
RSL_Courts::generate_nights($season);
$nights = RSL_Courts::nights($season);
$courts = RSL_Courts::courts($hall->id);
$c1 = intval($courts[0]->id);
$c2 = intval($courts[1]->id);
$mk = function ($tag, $role = 'subscriber') use ($suffix, &$users) {
    $u = wp_insert_user(array('user_login' => "rslp-$tag-$suffix", 'user_email' => "rslp-$tag-$suffix@example.test", 'user_pass' => wp_generate_password(), 'display_name' => "RSLP $tag", 'role' => $role));
    $users[] = $u;
    return $u;
};
$admin = $mk('admin', 'administrator');
$plain = $mk('plain');
$rows = function ($team_id) use ($wpdb, $ledger) { return intval($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $ledger WHERE team_id = %d AND type = 'promo'", $team_id))); };
$flag = function ($team_id) use ($wpdb, $teams_t) { return $wpdb->get_var($wpdb->prepare("SELECT promo_amount FROM $teams_t WHERE id = %d", $team_id)); };
$state = function ($team_id) { return RSL_Promo::check(RSL_Teams::get($team_id))['state']; };

// ---------------------------------------------------------------- waiting, approved, short of players
$capA = $mk('capA');
$A = RSL_Teams::create($season, array('name' => "Promo A $suffix", 'division' => 'ranked', 'level' => 'solid', 'status' => 'pending', 'applied_by' => $capA));
RSL_Teams::add_member($A->id, $capA, 'captain', true);
$A = RSL_Teams::get($A->id);
$date_words = RSL_Promo::date_words($by);
$check('a waiting application: the line says what to do once it\'s approved, and it isn\'t flagged',
    RSL_Promo::pending_line($A) === 'Early team credit: once your team is approved, have 3 players on it by ' . $date_words . '. $75 goes on your team balance once the team has played 2 games.'
    && $state($A->id) === 'pending' && $flag($A->id) === null && RSL_Promo::team_line($A) === '');
RSL_Teams::approve($A->id);
$A = RSL_Teams::get($A->id);
$check('approved with one player: open, not flagged; the team page counts the players',
    $state($A->id) === 'open' && $flag($A->id) === null
    && RSL_Promo::team_line($A) === 'Early team credit: 1 of 3 players so far. Reach 3 by ' . $date_words . '. $75 goes on your team balance once the team has played 2 games.'
    && RSL_Promo::pending_line($A) === '');
$tools = RSL_Portal::team_tools($A, $capA);
$check('the team page shows that line to the team', strpos($tools, '<p class="rsl-hint rsl-promo">Early team credit: 1 of 3 players so far.') !== false);
$a2 = $mk('a2');
$a3 = $mk('a3');
RSL_Teams::add_member($A->id, $a2);
$check('two players: still open', $state($A->id) === 'open' && $flag($A->id) === null);
RSL_Teams::add_member($A->id, $a3);
$A = RSL_Teams::get($A->id);
$check('the third player joining flags the team by itself: flagged for $75, nothing on the balance yet',
    $state($A->id) === 'flagged' && (float) $flag($A->id) == 75.0 && !empty($A->promo_at) && $rows($A->id) === 0 && RSL_Payments::balance($A->id) == 0);
$check('the team page then says what it is waiting for',
    RSL_Promo::team_line($A) === 'Early team credit earned: $75 goes on your team balance once the team has played 2 games (0 played so far).');
$at = $A->promo_at;
RSL_Promo::apply($A->id);
RSL_Promo::apply_all($season, $admin);
$check('asking again changes nothing: the flag is written once', RSL_Teams::get($A->id)->promo_at === $at && (float) $flag($A->id) == 75.0 && $rows($A->id) === 0);

// The settings change, a player leaves, the promo goes off: the flag stays, with its amount.
RSL_Promo::save($season, array('on' => 1, 'by' => $by, 'amount' => '50', 'players' => '3', 'games' => '2'));
RSL_Teams::remove_member($A->id, $a3);
$cA = RSL_Promo::check(RSL_Teams::get($A->id));
$check('a flagged team keeps the amount it was flagged for when the credit changes, and its flag when a player leaves', $cA['state'] === 'flagged' && $cA['amount'] == 75 && $cA['have'] === 2);
RSL_Promo::save($season, array('on' => 0, 'by' => $by, 'amount' => '50', 'players' => '3', 'games' => '2'));
$check('...and when the promo is switched off', $state($A->id) === 'flagged');

// ---------------------------------------------------------------- a team that already meets it when the promo goes on
$B = RSL_Teams::create($season, array('name' => "Promo B $suffix", 'division' => 'ranked', 'level' => 'solid'));
$capB = $mk('capB');
RSL_Teams::add_member($B->id, $capB, 'captain');
RSL_Teams::add_member($B->id, $mk('b2'));
RSL_Teams::add_member($B->id, $mk('b3'));
$check('with the promo off nothing is flagged, three players or not', $state($B->id) === 'off' && $flag($B->id) === null);
$r0 = RSL_Promo::apply_all($season, $admin);
$check('...and the button flags nobody while it is off', !$r0['flagged'] && !$r0['credited'] && $flag($B->id) === null);
RSL_Promo::save($season, array('on' => 1, 'by' => $by, 'amount' => '50', 'players' => '3', 'games' => '2'));
$check('switched on: the team meets it but nothing has asked yet', $state($B->id) === 'earned' && $flag($B->id) === null
    && RSL_Promo::admin_words(RSL_Promo::check(RSL_Teams::get($B->id))) === 'Meets the rule, not flagged yet');
$r1 = RSL_Promo::apply_all($season, $admin);
$check('Apply to teams already registered flags it (at the amount now), and counts the team already flagged',
    $r1['flagged'] === array($B->name) && !$r1['credited'] && $r1['had'] === 1 && $r1['waiting'] === 0 && (float) $flag($B->id) == 50.0 && $rows($B->id) === 0);
$r2 = RSL_Promo::apply_all($season, $admin);
$check('pressing it again flags nobody twice', !$r2['flagged'] && !$r2['credited'] && $r2['had'] === 2);
$words1 = RSL_Admin_Payments::promo_applied_words($r1);
$words2 = RSL_Admin_Payments::promo_applied_words($r2);
$check('the notice says who was flagged, and that nothing is applied twice', strpos($words1, 'Flagged: ' . $B->name . '.') === 0 && strpos($words1, '1 already flagged or credited (nothing is applied twice).') !== false
    && strpos($words2, 'No team was flagged or credited. 2 already flagged or credited') === 0, $words1 . ' || ' . $words2);

// ---------------------------------------------------------------- registered late, players late
$C = RSL_Teams::create($season, array('name' => "Promo C $suffix", 'division' => 'ranked', 'level' => 'solid'));
$wpdb->update($teams_t, array('created_at' => $day(6) . ' 09:00:00'), array('id' => $C->id));
RSL_Teams::add_member($C->id, $mk('capC'), 'captain');
RSL_Teams::add_member($C->id, $mk('c2'));
RSL_Teams::add_member($C->id, $mk('c3'));
$check('a team registered after the date is late: never flagged', $state($C->id) === 'late' && $flag($C->id) === null
    && RSL_Promo::team_line(RSL_Teams::get($C->id)) === '' && RSL_Promo::registered_on(RSL_Teams::get($C->id)) === $day(6));
$D = RSL_Teams::create($season, array('name' => "Promo D $suffix", 'division' => 'ranked', 'level' => 'solid'));
$capD = $mk('capD');
$d2 = $mk('d2');
$d3 = $mk('d3');
RSL_Teams::add_member($D->id, $capD, 'captain');
RSL_Teams::add_member($D->id, $d2);
$wpdb->update($members_t, array('joined_at' => $day(6)), array('team_id' => $D->id, 'user_id' => $d2));
RSL_Teams::add_member($D->id, $d3);
$check('a player who joined after the date doesn\'t count: two of three by the date, so not flagged',
    RSL_Promo::players_by($D->id, $by) === 2 && $state($D->id) === 'open' && $flag($D->id) === null);

// ---------------------------------------------------------------- games: the credit lands after 2 played
$n1 = $nights[0];
$n2 = $nights[1];
$g1 = RSL_Fixtures::add_game($n1->id, array('home' => $A->id, 'away' => $B->id, 'court_id' => $c1, 'start' => '19:00'));
$g2 = RSL_Fixtures::add_game($n1->id, array('home' => $A->id, 'away' => $C->id, 'court_id' => $c1, 'start' => '20:00'));
$check('a game drawn but not published or played counts nothing', RSL_Promo::games_played($A->id) === 0);
RSL_Fixtures::publish_night($n1->id);
$check('publishing charges the fees; no game is played yet, so no credit', RSL_Promo::games_played($A->id) === 0 && $rows($A->id) === 0 && RSL_Payments::balance($A->id) == -150);
RSL_Fixtures::record_result($g1->id, '25-20, 25-22');
$check('one game played: one of two, not credited', RSL_Promo::games_played($A->id) === 1 && $rows($A->id) === 0 && $state($A->id) === 'flagged'
    && strpos(RSL_Promo::team_line(RSL_Teams::get($A->id)), '(1 played so far)') !== false
    && RSL_Promo::admin_words(RSL_Promo::check(RSL_Teams::get($A->id))) === 'Flagged for $75: 1 of 2 games played');
RSL_Fixtures::record_forfeit($g2->id, $C->id);
$check('a forfeit is no game played', RSL_Promo::games_played($A->id) === 1 && $rows($A->id) === 0);
$g3 = RSL_Fixtures::add_game($n2->id, array('home' => $B->id, 'away' => $A->id, 'court_id' => $c1, 'start' => '19:00'));
RSL_Fixtures::publish_night($n2->id);
$before = RSL_Payments::balance($A->id);
RSL_Fixtures::record_result($g3->id, '25-18, 20-25, 15-10');
$rowA = RSL_Promo::credit_row($A->id);
$check('the second game played credits the team by itself: one promo row for the amount it was flagged for',
    RSL_Promo::games_played($A->id) === 2 && $rows($A->id) === 1 && $rowA && (float) $rowA->amount == 75.0
    && abs(RSL_Payments::balance($A->id) - ($before + 75)) < 0.001 && $state($A->id) === 'credited'
    && $wpdb->get_var($wpdb->prepare("SELECT charge_key FROM $ledger WHERE id = %d", $rowA->id)) === 'promo:' . $A->id);
$check('the same result credits team B too (flagged for $50, its second game)', RSL_Promo::games_played($B->id) === 2 && $rows($B->id) === 1 && (float) RSL_Promo::credit_row($B->id)->amount == 50.0);
$hist = RSL_Payments::ledger($A->id);
$promo_row = null;
foreach ($hist as $h) { if ($h->type === 'promo') { $promo_row = $h; } }
$check('the balance\'s history names it the same for every player, with nobody\'s name', $promo_row
    && RSL_Payments::describe($promo_row, array(), true) === 'Early team credit, after 2 games played'
    && RSL_Payments::describe($promo_row, array(), false, $a2) === 'Early team credit, after 2 games played');
$check('once credited the team page has no promo line', RSL_Promo::team_line(RSL_Teams::get($A->id)) === ''
    && strpos(RSL_Promo::admin_words(RSL_Promo::check(RSL_Teams::get($A->id))), 'Credited $75 on ') === 0);

// Nothing twice: the hook again, the button, a direct call, a result changed and saved again.
$bal = RSL_Payments::balance($A->id);
RSL_Fixtures::clear_result($g3->id);
RSL_Fixtures::record_result($g3->id, '25-18, 25-10');
$r3 = RSL_Promo::apply_all($season, $admin);
$again = RSL_Promo::apply($A->id, $admin);
$direct = RSL_Payments::promo_credit($A->id, 75, 'Second try', $admin);
$check('never credited twice: a result saved again, the button, apply() and a direct second credit all write nothing',
    $rows($A->id) === 1 && $rows($B->id) === 1 && abs(RSL_Payments::balance($A->id) - $bal) < 0.001 && !$r3['credited'] && !$r3['flagged']
    && $again['state'] === 'credited' && $direct === 0);
$check('a credit needs an amount', is_wp_error(RSL_Payments::promo_credit($D->id, 0, 'Nothing')) && $rows($D->id) === 0);
RSL_Fixtures::clear_result($g1->id);
$check('a cleared result takes no credit back', RSL_Promo::games_played($A->id) === 1 && $rows($A->id) === 1 && $state($A->id) === 'credited');
$check('no team waits for its games now', RSL_Promo::waiting_for_games($season) === array());

// ---------------------------------------------------------------- games set to 0, and the schema guard
RSL_Promo::save($other, array('on' => 1, 'by' => $by, 'amount' => '30', 'players' => '1', 'games' => '0'));
$E = RSL_Teams::create($other, array('name' => "Promo E $suffix", 'division' => 'ranked', 'level' => 'solid'));
RSL_Teams::add_member($E->id, $mk('capE'), 'captain');
$check('with no games needed the first player flags and credits the team at once, with no games in the note',
    $state($E->id) === 'credited' && (float) $flag($E->id) == 30.0 && $rows($E->id) === 1 && RSL_Payments::balance($E->id) == 30
    && RSL_Promo::credit_row($E->id)->note === 'Early team credit');
$F = RSL_Teams::create($other, array('name' => "Promo F $suffix", 'division' => 'ranked', 'level' => 'solid'));
$old_schema = function () { return '15'; };
add_filter('pre_option_' . RSL_Database::SCHEMA_OPTION, $old_schema);
RSL_Teams::add_member($F->id, $mk('capF'), 'captain');
$midway = RSL_Promo::apply($F->id);
remove_filter('pre_option_' . RSL_Database::SCHEMA_OPTION, $old_schema);
$check('while the schema upgrade is still to finish nothing is flagged or credited', $midway['state'] === 'earned' && $flag($F->id) === null && $rows($F->id) === 0);
$after = RSL_Promo::apply($F->id);
$check('...and once it has, the team is', $after['state'] === 'credited_now' && $rows($F->id) === 1);

// ---------------------------------------------------------------- the words on the team form
$one = RSL_Promo::form_lines(array($season => 'x'));
$two = RSL_Promo::form_lines(array($season => 'x', $other => 'y', '2087-mid2' => 'z'));
$check('the team form: one line for an open promo, the season named only when the form offers more than one',
    $one === array('Early team credit: enter your team and have 3 players on it by ' . $date_words . '. $50 goes on your team balance once the team has played 2 games.')
    && count($two) === 2 && strpos($two[0], 'Early team credit for the ' . RSL_Seasons::label($season) . ': ') === 0
    && $two[1] === 'Early team credit for the ' . RSL_Seasons::label($other) . ': enter your team and have 1 player on it by ' . $date_words . '. $30 goes on your team balance.', implode(' | ', $two));
$form = RSL_Portal::team_fields(array(), array($season => RSL_Seasons::label($season)), false);
$check('the form prints it', strpos($form, '<p class="rsl-hint rsl-promo">Early team credit: enter your team and have 3 players on it by') !== false);
RSL_Promo::save($season, array('on' => 1, 'by' => $day(-1), 'amount' => '50', 'players' => '3', 'games' => '2'));
$check('once the date has passed the form says nothing, and a team short of players has missed it', RSL_Promo::form_lines(array($season => 'x')) === array()
    && strpos(RSL_Portal::team_fields(array(), array($season => 'x'), false), 'rsl-promo') === false);
RSL_Promo::save($season, array('on' => 1, 'by' => $by, 'amount' => '50', 'players' => '3', 'games' => '2'));

// ---------------------------------------------------------------- Team Balances: the box and its actions
$nonce_for = function ($uid) { wp_set_current_user($uid); return wp_create_nonce('rsl_payments_action'); };
$notice = function ($uid) { $n = get_transient(RSL_Admin::NOTICE_PREFIX . $uid); delete_transient(RSL_Admin::NOTICE_PREFIX . $uid); return is_array($n) ? $n : array('type' => '', 'message' => ''); };
$nonce = $nonce_for($plain);
RSL_Admin_Payments::process(array('rsl_nonce' => $nonce, 'do' => 'promo_save', 'promo_season' => $season, 'promo_on' => '1', 'promo_by' => $by, 'promo_amount' => '999', 'promo_players' => '3', 'promo_games' => '2'));
$n_plain = $notice($plain);
$check('a member can\'t change the promo', $n_plain['type'] === 'error' && RSL_Promo::settings($season)['amount'] == 50);
RSL_Admin_Payments::process(array('rsl_nonce' => $nonce, 'do' => 'promo_apply', 'promo_season' => $season));
$check('...or press Apply', $notice($plain)['type'] === 'error');
$nonce = $nonce_for($admin);
$back = RSL_Admin_Payments::process(array('rsl_nonce' => $nonce, 'do' => 'promo_save', 'promo_season' => $season, 'promo_on' => '1', 'promo_by' => $by, 'promo_amount' => '60', 'promo_players' => '4', 'promo_games' => '3'));
$n_ok = $notice($admin);
$check('an admin saves it from the screen, and comes back to the box', $n_ok['type'] === 'success' && strpos($n_ok['message'], 'Saved. The early team credit is on for the ' . RSL_Seasons::label($season) . '.') === 0
    && RSL_Promo::settings($season) === array('on' => true, 'by' => $by, 'amount' => 60.0, 'players' => 4, 'games' => 3)
    && strpos($back, 'promo_season=' . $season) !== false && substr($back, -10) === '#rsl-promo');
RSL_Admin_Payments::process(array('rsl_nonce' => $nonce, 'do' => 'promo_save', 'promo_season' => $season, 'promo_on' => '1', 'promo_by' => 'tomorrow', 'promo_amount' => '60', 'promo_players' => '4', 'promo_games' => '3'));
$n_bad = $notice($admin);
$check('a bad save from the screen says why and saves nothing', $n_bad['type'] === 'error' && $n_bad['message'] === 'Enter the date as a real date. Nothing was saved.' && RSL_Promo::settings($season)['by'] === $by);
RSL_Admin_Payments::process(array('rsl_nonce' => $nonce, 'do' => 'promo_save', 'promo_season' => $season, 'promo_by' => $by, 'promo_amount' => '60', 'promo_players' => '4', 'promo_games' => '3'));
$check('an unticked box switches it off', $notice($admin)['type'] === 'success' && RSL_Promo::settings($season)['on'] === false);
RSL_Admin_Payments::process(array('rsl_nonce' => $nonce, 'do' => 'promo_save', 'promo_season' => $season, 'promo_on' => '1', 'promo_by' => $by, 'promo_amount' => '60', 'promo_players' => '3', 'promo_games' => '3'));
$notice($admin);
RSL_Teams::add_member($D->id, $mk('d4')); // D: capD, d3 and d4 joined by the date (d2 after it): three now
$check('a team that reaches the number by the date is flagged at the amount of the day', $state($D->id) === 'flagged' && (float) $flag($D->id) == 60.0);
RSL_Admin_Payments::process(array('rsl_nonce' => $nonce, 'do' => 'promo_apply', 'promo_season' => $season));
$n_apply = $notice($admin);
$check('Apply from the screen reports what it did', $n_apply['type'] === 'success' && strpos($n_apply['message'], 'No team was flagged or credited.') === 0
    && strpos($n_apply['message'], 'already flagged or credited (nothing is applied twice).') !== false, $n_apply['message']);
$_GET = array('page' => RSL_Admin_Payments::PAGE, 'promo_season' => $season);
ob_start();
(new RSL_Admin_Payments())->render();
$screen = ob_get_clean();
$_GET = array();
$check('the Team Balances screen has the box: the tick, the date, the players, the amount, the games, the button and each team\'s state',
    strpos($screen, '<h2 id="rsl-promo">Early team credit</h2>') !== false && preg_match('/name="promo_on" value="1"\s+checked/', $screen) === 1);
$check('...with its fields and the button', strpos($screen, 'name="promo_by" value="' . $by . '"') !== false && strpos($screen, 'name="promo_players"') !== false
    && strpos($screen, 'name="promo_amount"') !== false && strpos($screen, 'name="promo_games"') !== false
    && strpos($screen, 'Apply to teams already registered</button>') !== false && strpos($screen, 'Nothing is applied twice') !== false);
$check('...and where each team stands', strpos($screen, 'Credited $75 on ') !== false && strpos($screen, 'Flagged for $60: 0 of 3 games played') !== false
    && strpos($screen, 'Registered after the date') !== false);
$check('the rules box names the tolerance and says players never see it', strpos($screen, 'name="tolerance"') !== false && strpos($screen, 'name="max_owing"') === false
    && strpos($screen, 'they never see it') !== false);
wp_set_current_user($plain);
ob_start();
(new RSL_Admin_Payments())->render();
$none = ob_get_clean();
$check('a member sees none of it', $none === '');

} catch (Throwable $e) {
    $check('no error while testing', false, get_class($e) . ': ' . $e->getMessage() . ' at line ' . $e->getLine());
} finally {
    wp_set_current_user($was_user);
    remove_all_filters('pre_option_' . RSL_Database::SCHEMA_OPTION);
    foreach (array($season, $other) as $s_key) {
        foreach ($wpdb->get_col($wpdb->prepare("SELECT id FROM " . RSL_Database::table('teams') . " WHERE season = %s", $s_key)) as $tid) {
            $wpdb->delete(RSL_Database::table('ledger'), array('team_id' => $tid));
            $wpdb->delete(RSL_Database::table('requests'), array('team_id' => $tid));
            $wpdb->delete(RSL_Database::table('invites'), array('team_id' => $tid));
            $wpdb->delete(RSL_Database::table('team_members'), array('team_id' => $tid));
            $wpdb->delete(RSL_Database::table('teams'), array('id' => $tid));
        }
        $wpdb->delete(RSL_Database::table('ledger'), array('season' => $s_key));
        $wpdb->delete(RSL_Database::table('games'), array('season' => $s_key));
        foreach (RSL_Courts::nights($s_key) as $n) {
            $wpdb->delete(RSL_Database::table('night_courts'), array('night_id' => $n->id));
        }
        $wpdb->delete(RSL_Database::table('nights'), array('season' => $s_key));
        RSL_Ratings::forget_start($s_key);
    }
    $settings = get_option(RSL_Courts::SETTINGS_OPTION, array());
    if (is_array($settings) && (isset($settings[$season]) || isset($settings[$other]))) {
        unset($settings[$season], $settings[$other]);
        update_option(RSL_Courts::SETTINGS_OPTION, $settings, false);
    }
    foreach ($wpdb->get_col($wpdb->prepare("SELECT id FROM " . RSL_Database::table('venues') . " WHERE name LIKE %s", '% ' . $wpdb->esc_like((string) $suffix))) as $vid) {
        $wpdb->delete(RSL_Database::table('courts'), array('venue_id' => $vid));
        $wpdb->delete(RSL_Database::table('venues'), array('id' => $vid));
    }
    if ($parked) { $wpdb->query("UPDATE " . RSL_Database::table('venues') . " SET active = 1 WHERE id IN (" . implode(',', array_map('intval', $parked)) . ")"); }
    rsl_dev_delete_users($users);
    foreach (array('current' => RSL_Seasons::CURRENT_OPTION, 'settings' => RSL_Payments::SETTINGS_OPTION, 'promo' => RSL_Promo::OPTION) as $k => $opt) {
        if ($saved[$k] === '__unset__') { delete_option($opt); } else { update_option($opt, $saved[$k], false); }
    }
    foreach ($users as $uid) { delete_transient(RSL_Admin::NOTICE_PREFIX . $uid); }
    rsl_dev_release_mail($hold);
}
echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
