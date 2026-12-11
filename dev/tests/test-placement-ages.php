<?php
/**
 * Placement by age on the database (0.31.0, club decisions 11 Dec 2026):
 * ages read from the club profile's date of birth (`RSL_Players::ages_map()`,
 * whole years, no date of birth = unknown), rosters' ages, the admin's Treat
 * as under 18 tick, a free agent going to the team nearer their age, two
 * under-18s on their own ending on one team, the draft's ages per team and
 * the Placement tab's ages line and Age column (0.31.1), and no age in any
 * reason a player can see.
 *
 *   wp eval-file dev/tests/test-placement-ages.php
 *
 * Uses a far-future season and throwaway @example.test users; cleans up
 * (teams, list rows, the season's draft, queued emails, users). Nothing is
 * confirmed, so nobody is placed or emailed.
 */

if (!defined('WP_CLI') || !WP_CLI || (wp_get_environment_type() === 'production' && !getenv('RSL_DEV'))) {
    exit("Local copy only: run with wp eval-file, with RSL_DEV=1 set (docker exec -e RSL_DEV=1 ...).\n");
}
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once dirname(__DIR__) . '/lib-profile.php';
require_once dirname(__DIR__) . '/lib-mail-stop.php';
global $wpdb;

$season = '2087-pre';
$suffix = time();
$hold = rsl_dev_hold_mail($suffix);
$fails = 0;
$check = function ($label, $ok, $detail = '') use (&$fails, $hold) {
    rsl_dev_park_mail($hold);
    if (!$ok) { $fails++; }
    echo ($ok ? "OK: $label\n" : "FAIL: $label" . ($detail !== '' ? " — $detail" : '') . "\n");
};
$saved_fa = get_option(RSL_Free_Agents::SETTINGS_OPTION, '__unset__');
delete_option(RSL_Free_Agents::SETTINGS_OPTION); // the defaults: teams of 7–10, filled to 8, new teams of 8
$forget_draft = function () use ($season) {
    $all = get_option(RSL_Free_Agents::BUILDING_OPTION, array());
    if (is_array($all) && isset($all[$season])) {
        unset($all[$season]);
        update_option(RSL_Free_Agents::BUILDING_OPTION, $all, false);
    }
};
$forget_draft();
$users = array(); // set before the try, so the cleanup can always run

try {

/** A throwaway account $years old (null: no date of birth), registered at social level when $level. */
$mk = function ($tag, $years, $level = true) use ($suffix, &$users) {
    $u = wp_insert_user(array('user_login' => "rslpa-$tag-$suffix", 'user_email' => "rslpa-$tag-$suffix@example.test", 'user_pass' => wp_generate_password(),
        'display_name' => "Pa$tag Tester", 'first_name' => "Pa$tag", 'role' => 'subscriber'));
    $users[] = $u;
    rsl_dev_profile($u, $years === null ? '1995/06/15' : rsl_dev_dob($years));
    if ($years === null) {
        delete_user_meta($u, 'birth_date');
    }
    if ($level) {
        RSL_Players::register($u, array('level' => 'social', 'years' => '1to3', 'positions' => array('outside')));
    }
    return $u;
};
$row = function ($uid) use ($season) {
    return RSL_Free_Agents::get($uid, $season);
};
$dest_of = function ($uid) use ($row) {
    $r = $row($uid);
    return $r ? (string) $r->proposed_dest : '';
};
$join = function ($uid) use ($season) {
    RSL_Free_Agents::join($uid, $season, array('division_pref' => 'unranked', 'browsable' => 1), true);
};

// --- Two teams of one level, one around 40 and one around 20, each with one open spot ------------
$old = RSL_Teams::create($season, array('name' => "PA Old $suffix", 'division' => 'unranked', 'level' => 'social', 'status' => 'active'));
$young = RSL_Teams::create($season, array('name' => "PA Young $suffix", 'division' => 'unranked', 'level' => 'social', 'status' => 'active'));
$cap_o = $mk('capo', 40);
$cap_y = $mk('capy', 20);
RSL_Teams::add_member($old->id, $cap_o, 'captain');
RSL_Teams::add_member($young->id, $cap_y, 'captain');
for ($i = 1; $i <= 6; $i++) {
    RSL_Teams::add_member($old->id, $mk("o$i", 39 + $i % 3));
    RSL_Teams::add_member($young->id, $mk("y$i", 19 + $i % 3));
}
RSL_Free_Agents::set_spots($old->id, $cap_o, array('spots' => 1));
RSL_Free_Agents::set_spots($young->id, $cap_y, array('spots' => 1));

// The younger free agent signs up first, so without ages the older team (made first) would take them.
$fa_young = $mk('fay', 21);
$join($fa_young);
$fa_old = $mk('fao', 41);
$join($fa_old);
$teen = $mk('teen', 16);
$join($teen);
// Registering needs a date of birth, so an account in the pool without one registered before that rule:
// it registers and joins with one here, which is then taken off the account.
$nodob = $mk('nodob', 30);
$join($nodob);
delete_user_meta($nodob, 'birth_date');
$ticked = $mk('tick', 30);
$join($ticked);
RSL_Free_Agents::admin_update($row($ticked)->id, array('under18' => 1, 'admin_note' => ''));

// --- The ages read from the accounts --------------------------------------------------------------
$ages = RSL_Players::ages_map(array($fa_young, $fa_old, $teen, $nodob, $ticked), $season);
$check('ages_map(): whole years from the date of birth, null with none', $ages[$fa_young] === 21 && $ages[$fa_old] === 41 && $ages[$teen] === 16 && $ages[$nodob] === null && $ages[$ticked] === 30, json_encode($ages));
$check('age_date(): a season with no first night is judged today', RSL_Players::age_date($season) === current_time('Y-m-d'));
$u18 = RSL_Free_Agents::under18_for(array($row($teen), $row($nodob), $row($ticked), $row($fa_old)), $season);
$check('the browse list\'s under-18 rule is unchanged: no date of birth and the tick count there', !empty($u18[$teen]) && !empty($u18[$nodob]) && !empty($u18[$ticked]) && empty($u18[$fa_old]), json_encode($u18));

// --- Suggest ---------------------------------------------------------------------------------------
$summary = RSL_Placement::suggest($season);
$check('suggest works with ages on the accounts', is_array($summary) && $summary, is_wp_error($summary) ? $summary->get_error_message() : '');
$check('the 41-year-old goes to the team around 40', $dest_of($fa_old) === 't:' . $old->id, $dest_of($fa_old));
$check('the 21-year-old goes to the team around 20', $dest_of($fa_young) === 't:' . $young->id, $dest_of($fa_young));
$check('the 16-year-old and the ticked under-18, both on their own, end on one team', $dest_of($teen) !== 'none' && $dest_of($teen) === $dest_of($ticked), $dest_of($teen) . ' / ' . $dest_of($ticked));
$check('the account with no date of birth is placed too', $dest_of($nodob) !== '' && $dest_of($nodob) !== 'none', $dest_of($nodob));
$said = array();
foreach (array($fa_young, $fa_old, $teen, $nodob, $ticked) as $uid) {
    $r = $row($uid);
    if (preg_match('/\bage|under.?18|\byear/i', (string) $r->proposed_reason)) {
        $said[] = $r->proposed_reason;
    }
    $words = RSL_Free_Agents::unplaced_words((string) $r->proposed_reason);
    if (is_string($words) && preg_match('/\bage|under.?18|\byear/i', $words)) {
        $said[] = $words;
    }
}
$check('no reason or player-facing words mention age', !$said, implode(' | ', $said));

// --- The draft and the Placement tab ---------------------------------------------------------------
$draft = RSL_Placement::draft($season);
$block = array();
foreach ($draft['existing'] as $b) {
    $block[intval($b['team']->id)] = $b;
}
$ao = isset($block[$old->id]['ages']) ? $block[$old->id]['ages'] : array();
$old_unknown = $dest_of($nodob) === 't:' . $old->id ? 1 : 0; // the account with no date of birth costs the same at both teams
$check('draft(): the older team\'s ages are its roster and who joins it (39–41), an unknown age counted', isset($ao['age_min']) && $ao['age_min'] === 39 && $ao['age_max'] === 41 && $ao['unknown'] === $old_unknown && empty($ao['lone_u18']), json_encode($ao));
$teen_team = intval(substr($dest_of($teen), 2));
$at = isset($block[$teen_team]['ages']) ? $block[$teen_team]['ages'] : array();
$check('draft(): the under-18s\' team counts two under-18s and isn\'t flagged', isset($at['u18']) && $at['u18'] === 2 && empty($at['lone_u18']), json_encode($at));
$nodob_team = intval(substr($dest_of($nodob), 2));
$an = isset($block[$nodob_team]['ages']) ? $block[$nodob_team]['ages'] : array();
$check('draft(): the account with no date of birth is an unknown age (and the ticked one, 30, has no age here)', isset($an['unknown']) && $an['unknown'] >= 1, json_encode($an));
$line = new ReflectionMethod('RSL_Admin_Free_Agents', 'ages_line');
$line->setAccessible(true);
$words = $line->invoke(null, $block[$old->id]);
$check('the ages line reads Ages 39–41 (with the unknown one when they\'re there)', strpos($words, 'Ages 39–41' . ($old_unknown ? ', 1 unknown' : '')) !== false && ($old_unknown || strpos($words, 'unknown') === false), $words);
$lone = $line->invoke(null, array('ages' => array('age_min' => 16, 'age_max' => 30, 'unknown' => 1, 'u18' => 1, 'lone_u18' => true)));
$check('...and a team with a lone under-18 gets the pill', strpos($lone, 'Ages 16–30, 1 unknown') !== false && strpos($lone, '1 under 18 on their own') !== false, $lone);
$tab = new ReflectionMethod('RSL_Admin_Free_Agents', 'placement_tab');
$tab->setAccessible(true);
$html = $tab->invoke(null, $season);
$check('the Placement tab draws with the ages lines and the intro sentence about age', is_string($html) && strpos($html, 'Ages 39–41') !== false && strpos($html, 'Placement also groups people by age') !== false);
// The Age column (0.31.1): each person's row, found by its id, has their age, "unknown" without a date of birth.
$age_row = function ($uid) use ($html) {
    return is_string($html) && preg_match('#<tr id="fa-u' . intval($uid) . '">(.*?)</tr>#s', $html, $m) ? $m[1] : '';
};
$check('the people tables have an Age column after Player', is_string($html) && substr_count($html, '<th>Player</th><th>Age</th><th>Level</th>') >= 2);
$check('...the 41-year-old\'s row shows 41', strpos($age_row($fa_old), '<td data-sort="41">41</td>') !== false, $age_row($fa_old));
$check('...the 16-year-old\'s row shows 16', strpos($age_row($teen), '<td data-sort="16">16</td>') !== false);
$check('...the account with no date of birth shows unknown', strpos($age_row($nodob), '>unknown</span></td>') !== false && strpos($age_row($nodob), 'data-sort=') === false);
$check('...the ticked 30-year-old shows 30, placed as under 18', strpos($age_row($ticked), '<td data-sort="30">30<br><span class="rsl-fa-sub"') !== false && strpos($age_row($ticked), 'placed as under 18') !== false);
$check('...and only the ticked one says placed as under 18', substr_count($html, 'placed as under 18</span>') === 1);

// --- Captains never see an age ---------------------------------------------------------------------
$browse = RSL_Free_Agents::browse_for_captain($old->id, $cap_o);
$keys = array();
foreach ((array) $browse as $card) {
    $keys = array_merge($keys, array_keys((array) $card));
}
$check('the captain\'s browse list carries no age', !array_intersect(array_unique($keys), array('age', 'ages', 'birth_date', 'u18', 'under18')), json_encode(array_values(array_unique($keys))));

} catch (Throwable $thrown) {
    $fails++;
    echo 'FAIL: threw ' . get_class($thrown) . ': ' . $thrown->getMessage() . ' (line ' . $thrown->getLine() . ")\n";
} finally {
// --- Cleanup (runs after a failure too) -------------------------------------------------------------------------------------
wp_set_current_user(0);
foreach ($wpdb->get_col($wpdb->prepare("SELECT id FROM " . RSL_Database::table('teams') . " WHERE season = %s", $season)) as $tid) {
    $wpdb->delete(RSL_Database::table('team_members'), array('team_id' => $tid));
    $wpdb->delete(RSL_Database::table('invites'), array('team_id' => $tid));
}
$wpdb->delete(RSL_Database::table('teams'), array('season' => $season));
$wpdb->delete(RSL_Database::table('free_agents'), array('season' => $season));
$wpdb->delete(RSL_Database::table('join_requests'), array('season' => $season));
$forget_draft();
foreach ($users as $u) {
    if (!is_int($u) || $u <= 0) {
        continue;
    }
    $wpdb->delete(RSL_Database::table('team_members'), array('user_id' => $u));
    $wpdb->delete(RSL_Database::table('players'), array('user_id' => $u));
    $wpdb->delete(RSL_Database::table('free_agents'), array('user_id' => $u));
    $wpdb->delete(RSL_Database::table('invites'), array('user_id' => $u));
}
$wpdb->query($wpdb->prepare("DELETE FROM " . RSL_Database::table('outbox') . " WHERE to_email LIKE %s", '%-' . $suffix . '@example.test'));
if ($saved_fa === '__unset__') {
    delete_option(RSL_Free_Agents::SETTINGS_OPTION);
} else {
    update_option(RSL_Free_Agents::SETTINGS_OPTION, $saved_fa);
}
rsl_dev_delete_users($users);
rsl_dev_release_mail($hold);
}
echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
