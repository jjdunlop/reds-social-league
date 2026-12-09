<?php
/**
 * The club membership a rego gives follows the rego (0.29.0, club decision 9 Dec 2026, with Club
 * Manager 2.1.2). RSL_Rego::club_window() for yearly, season, removed and cut-short rows; the hooks
 * (on_order_paid() at 5, the Club Manager's line filter, the hourly job). With the Club Manager's
 * TeamOversight_Memberships::follow(): a season rego paid once its season has started gives a club
 * grant from the payment date to the last night plus 28, one paid before its start from the first
 * night minus 7; a yearly rego paid while a rego added by hand runs gives a grant from the day after
 * that one ends (and the hand-added rego gives none); a team top-up gives no club membership while
 * the rest of its order grants as before; the filter with no rego row works the window out as
 * grant() would; a refund, a cancellation and an admin's remove each end the club grant (started
 * and not started), and the order paid again brings it back; the season's last night moved later
 * moves the grant in one hourly run, while a grant changed by hand (Revoke all) stays as set; with
 * the league's switch off (rsl_club_follow_available) everything is as 0.28.0 (months from
 * payment, nothing follows, a refund only flags the grant for review); the backfill's dry run
 * writes nothing and lists each grant, applied it makes the grant follow and moves it, applied
 * twice the second run changes nothing; a yearly rego removed while its club grant's lock is held
 * (busy) is ended by the next hourly run. A source check: no league file names the Club Manager's
 * tables. Without the Club Manager's follow() the parts that need it print SKIP and the rest
 * checks the league is as 0.28.0.
 *
 *   wp eval-file dev/tests/test-club-membership.php --user=<an administrator id>
 *
 * Throwaway accounts rslcm-<tag>-<time>@example.test, private throwaway products, orders made by
 * hand and marked paid here (never charged), three far seasons (2082) dated around today. Mail is
 * held (dev/lib-mail-stop.php). The cleanup deletes the orders, refunds, products, rego rows, the
 * Club Manager's grants and log lines of the test's accounts, the seasons' dates and the accounts,
 * and puts the product options and the Club Manager's adopted-grants option back as they were.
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
$checks = 0;
$check = function ($label, $ok, $detail = '') use (&$fails, &$checks, $hold) {
    rsl_dev_park_mail($hold);
    $checks++;
    if (!$ok) { $fails++; }
    echo ($ok ? "OK: $label\n" : "FAIL: $label" . ($detail !== '' ? " — $detail" : '') . "\n");
};
$skip = function ($label) { echo "SKIP: $label\n"; };

$M = 'TeamOversight_Memberships';
$cm = class_exists($M) && method_exists($M, 'follow') && method_exists($M, 'grant_for_order_item');
$A = '2082-pre';   // started: first night 14 days ago
$B = '2082-mid1';  // starts in 30 days
$C = '2082-mid2';  // finished 30 days ago
$today = current_time('Y-m-d');
$day = function ($n) use ($today) { return date('Y-m-d', strtotime($today . ' ' . ($n < 0 ? '' : '+') . intval($n) . ' days')); };
$after = function ($ymd, $what) { return date('Y-m-d', strtotime($ymd . ' ' . $what)); };
$regos = RSL_Database::table('regos');
$log_table = $wpdb->prefix . 'team_activity_log';
$grants_table = $wpdb->prefix . 'team_memberships';

// Everything the cleanup reads, set before the try.
$users = array();
$orders = array();
$products = array();
$season_keys = array($A, $B, $C);
$all_settings = get_option(RSL_Courts::SETTINGS_OPTION, array());
$settings_before = array();
foreach ($season_keys as $k) {
    $settings_before[$k] = is_array($all_settings) && isset($all_settings[$k]) ? $all_settings[$k] : '__unset__';
}
$saved = array(
    RSL_Rego::PRODUCT_OPTION => get_option(RSL_Rego::PRODUCT_OPTION, '__unset__'),
    RSL_Rego::SEASON_PRODUCT_OPTION => get_option(RSL_Rego::SEASON_PRODUCT_OPTION, '__unset__'),
    RSL_Payments::PRODUCT_OPTION => get_option(RSL_Payments::PRODUCT_OPTION, '__unset__'),
);
$adopted_option = $cm && defined($M . '::FOLLOW_ADOPTED_OPTION') ? constant($M . '::FOLLOW_ADOPTED_OPTION') : '';
$adopted_before = $adopted_option !== '' ? get_option($adopted_option, '__unset__') : '__unset__';
$log_start = $cm && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($log_table))) ? (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM $log_table") : 0;
$off = function () { return false; }; // the league's switch: as without Club Manager 2.1.2

$mk = function ($tag) use ($suffix, &$users) {
    $u = wp_insert_user(array('user_login' => "rslcm-$tag-$suffix", 'user_email' => "rslcm-$tag-$suffix@example.test", 'user_pass' => wp_generate_password(24),
        'display_name' => "RSLCM $tag", 'first_name' => 'Cmtest', 'last_name' => ucfirst($tag), 'role' => 'subscriber'));
    if (is_wp_error($u)) {
        throw new Exception("Couldn't make the test account $tag: " . $u->get_error_message());
    }
    $users[] = intval($u);
    return intval($u);
};
// A private product; $club: it gives Associate Member for 12 months (the Club Manager's product rule).
$make_product = function ($name, $club) use (&$products, $suffix, $M) {
    $p = new WC_Product_Simple();
    $p->set_name("Cmtest $name $suffix");
    $p->set_regular_price('15');
    $p->set_virtual(true);
    $p->set_status('private');
    $p->set_catalog_visibility('hidden');
    if ($club && class_exists($M)) {
        $p->update_meta_data($M::PRODUCT_TIER_META, 'associate-member');
        $p->update_meta_data($M::PRODUCT_TERM_META, '12');
    }
    $id = intval($p->save());
    if (!$id) {
        throw new Exception("Couldn't make the product $name.");
    }
    $products[] = $id;
    return $id;
};
// An order made by hand: one line per array(product id, season key or ''). Returns array(order id, line ids in order).
$make_order = function ($uid, $lines) use (&$orders) {
    $order = wc_create_order(array('customer_id' => $uid));
    if (is_wp_error($order)) {
        throw new Exception("Couldn't make an order: " . $order->get_error_message());
    }
    $orders[] = $order->get_id();
    foreach ($lines as $line) {
        $item = new WC_Order_Item_Product();
        $item->set_name('Cmtest line');
        $item->set_product_id($line[0]);
        $item->set_quantity(1);
        $item->set_subtotal('15.00');
        $item->set_total('15.00');
        if ($line[1] !== '') {
            $item->add_meta_data(RSL_Rego::SEASON_META, $line[1], true);
        }
        $order->add_item($item);
    }
    $order->calculate_totals(false);
    $order->save();
    return array($order->get_id(), array_map('intval', array_keys(wc_get_order($order->get_id())->get_items())));
};
$set_status = function ($oid, $status) {
    wc_get_order($oid)->update_status($status);
};
$refund_line = function ($oid, $item_id) {
    $order = wc_get_order($oid);
    $item = $order->get_item($item_id);
    $amount = round((float) $item->get_total() + (float) $item->get_total_tax(), 2);
    return wc_create_refund(array('order_id' => $oid, 'amount' => $amount, 'reason' => 'Cmtest',
        'line_items' => array($item_id => array('qty' => 1, 'refund_total' => $amount, 'refund_tax' => array()))));
};
$row = function ($item_id) use ($wpdb, $regos) {
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM $regos WHERE order_item_id = %d", $item_id));
};
$grant = function ($item_id) use ($cm, $M) {
    return $cm ? $M::grant_for_order_item($item_id) : null;
};
$dates = function ($g) {
    return $g ? $g->start_date . '..' . $g->end_date . ' (follows ' . ($g->follow_start === null ? 'NULL' : $g->follow_start) . '..' . ($g->follow_end === null ? 'NULL' : $g->follow_end) . ')' : 'no grant';
};
$follows = function ($g, $start, $end) {
    return $g && $g->start_date === $start && $g->end_date === $end && $g->follow_start === $start && $g->follow_end === $end;
};
$plain = function ($g, $start, $end) {
    return $g && $g->start_date === $start && $g->end_date === $end && $g->follow_start === null && $g->follow_end === null;
};
$lines = function ($type, $uid) use ($wpdb, $log_table, &$log_start) {
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $log_table WHERE id > %d AND event_type = %s AND subject_user_id = %d", $log_start, $type, $uid));
};
$club_grants = function ($uid) use ($wpdb, $grants_table) {
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $grants_table WHERE user_id = %d", $uid));
};
// An order line not saved (no rego row for it), for the filter.
$loose_item = function ($product_id, $season) {
    $item = new WC_Order_Item_Product();
    $item->set_product_id($product_id);
    $item->set_quantity(1);
    if ($season !== '') {
        $item->add_meta_data(RSL_Rego::SEASON_META, $season, true);
    }
    return $item;
};
$loose_order = function ($uid) {
    $order = new WC_Order();
    $order->set_customer_id($uid);
    return $order;
};

try {
    // ---------------------------------------------------------------- set-up
    foreach (array($A => array($day(-14), $day(40)), $B => array($day(30), $day(90)), $C => array($day(-60), $day(-30))) as $k => $span) {
        $r = RSL_Courts::save_settings($k, array('start' => $span[0], 'end' => $span[1], 'weekday' => 0));
        if (is_wp_error($r)) {
            throw new Exception("Couldn't date the season $k: " . $r->get_error_message());
        }
    }
    $sA = RSL_Seasons::span($A);
    $check('set-up: three far seasons dated around today (started, to come, finished)', $sA['start'] === $day(-14) && RSL_Seasons::span($B)['start'] === $day(30) && RSL_Seasons::span($C)['end'] === $day(-30));
    $YEAR = $make_product('yearly rego', true);
    $SEASON = $make_product('season rego', true);
    $TOPUP = $make_product('top-up', true);
    $OTHER = $make_product('other', false);
    update_option(RSL_Rego::PRODUCT_OPTION, $YEAR);
    update_option(RSL_Rego::SEASON_PRODUCT_OPTION, $SEASON);
    update_option(RSL_Payments::PRODUCT_OPTION, $TOPUP);
    $check('the hooks: the rego\'s paid hook at 5 (before the Club Manager\'s grant at 10), the Club Manager\'s line filter, the hourly job',
        has_action('woocommerce_order_status_processing', array('RSL_Rego', 'on_order_paid')) === 5 && has_action('woocommerce_order_status_completed', array('RSL_Rego', 'on_order_paid')) === 5
        && has_filter('team_oversight_line_grant_window', array('RSL_Rego', 'club_line_window')) === 10 && has_action('rsl_hourly', array('RSL_Rego', 'follow_hourly')) === 10);
    $check('club_follows() is whether the Club Manager has follow()', RSL_Rego::club_follows() === $cm);
    $sources = '';
    foreach ((array) glob(RSL_PLUGIN_DIR . 'includes/*.php') as $file) {
        $sources .= (string) file_get_contents($file);
    }
    $sources .= (string) file_get_contents(RSL_PLUGIN_DIR . 'reds-social-league.php');
    $check('no league file names the Club Manager\'s tables (it moves a grant only through follow())', $sources !== '' && strpos($sources, 'team_memberships') === false && strpos($sources, 'team_activity_log') === false);

    // ---------------------------------------------------------------- club_window(), no Club Manager needed
    $yr = (object) array('season' => '', 'start_date' => $day(3), 'end_date' => $day(367), 'granted_end' => $day(367), 'created_at' => $today . ' 10:00:00');
    $check('club_window(): a yearly rego gives its own dates', RSL_Rego::club_window($yr) === array($day(3), $day(367)));
    $yr->end_date = $day(2);
    $check('...and nothing once removed (it ends before it starts)', RSL_Rego::club_window($yr) === null);
    $mid = (object) array('season' => $A, 'start_date' => $today, 'end_date' => $day(40), 'granted_end' => $day(40), 'created_at' => $today . ' 10:00:00');
    $check('a season rego paid once its season had started: from the payment date to the last night plus 28', RSL_Rego::club_window($mid) === array($today, $day(68)), var_export(RSL_Rego::club_window($mid), true));
    $early = (object) array('season' => $B, 'start_date' => $day(30), 'end_date' => $day(90), 'granted_end' => $day(90), 'created_at' => $today . ' 10:00:00');
    $check('a season rego paid before its start: from the first night minus 7 to the last night plus 28', RSL_Rego::club_window($early) === array($day(23), $day(118)), var_export(RSL_Rego::club_window($early), true));
    $early->start_date = $day(35); // the season moved earlier after it was bought: still paid before the first night
    $check('...also when the season\'s first night moved earlier after it was bought (made before it)', RSL_Rego::club_window($early) === array($day(23), $day(118)));
    $cut = (object) array('season' => $A, 'start_date' => $today, 'end_date' => $day(10), 'granted_end' => $day(40), 'created_at' => $today . ' 10:00:00');
    $check('a season rego cut short (refunded, cancelled or removed) gives nothing, whatever the season\'s dates', RSL_Rego::club_window($cut) === null);
    $odd = (object) array('season' => 'not-a-season', 'start_date' => $today, 'end_date' => $day(10), 'granted_end' => $day(10), 'created_at' => $today . ' 10:00:00');
    $check('a season row whose season can\'t be read gives its own dates', RSL_Rego::club_window($odd) === array($today, $day(10)));
    $check('nothing for no row', RSL_Rego::club_window(null) === null);

    if (!$cm) {
        $skip('the Club Manager\'s grants: TeamOversight_Memberships::follow() isn\'t on this site (Club Manager before 2.1.2)');
        $U0 = $mk('nocm');
        list($O0, $I0) = $make_order($U0, array(array($SEASON, $A)));
        $set_status($O0, 'processing');
        $r0 = $row($I0[0]);
        $check('as 0.28.0: a paid season rego still gives its rego row', $r0 && $r0->start_date === $today && $r0->end_date === $day(40));
        $check('...the filter passes every answer through', RSL_Rego::club_line_window('as-is', wc_get_order($O0)->get_item($I0[0]), wc_get_order($O0), null, $today) === 'as-is');
        $check('...follow_club() does nothing', RSL_Rego::follow_club($r0, 'test') === '');
        $check('...the hourly job moves nothing', RSL_Rego::follow_hourly() === 0);
        $bf = RSL_Rego::follow_backfill(false);
        $check('...the backfill says it needs Club Manager 2.1.2', $bf['grants'] === 0 && strpos($bf['lines'][0], 'Club Manager 2.1.2') !== false);
        $check('...and a refund still ends the rego', !is_wp_error($refund_line($O0, $I0[0])) && RSL_Rego::is_removed($row($I0[0])));
    } else {
        $check('set-up: the Club Manager sells Associate Member', array_key_exists('associate-member', $M::get_purchasable_tiers()) && $M::has_follow_columns());

        // ------------------------------------------------------------ paid: the grant's dates
        $P = $mk('during');
        list($O1, $I1) = $make_order($P, array(array($SEASON, $A)));
        $set_status($O1, 'processing');
        $g = $grant($I1[0]);
        $check('a season rego paid once its season has started: the club grant runs from the payment date (started) to the last night plus 28, and follows', $follows($g, $today, $day(68)) && $g->start_date <= $today, $dates($g));
        $check('...the rego row is as before (payment date to the last night)', ($r = $row($I1[0])) && $r->start_date === $today && $r->end_date === $day(40));
        $check('...paying wrote no moved line', $lines('membership_followed', $P) === 0);

        $Q = $mk('before');
        list($O2, $I2) = $make_order($Q, array(array($SEASON, $B)));
        $set_status($O2, 'processing');
        $g = $grant($I2[0]);
        $check('a season rego paid before its start date: the club grant runs from the first night minus 7 to the last night plus 28', $follows($g, $day(23), $day(118)), $dates($g));

        $R = $mk('yearly');
        $hand_id = RSL_Rego::grant($R, array('source' => 'admin', 'start' => $day(-100), 'note' => 'Cmtest added by hand'));
        $hand = RSL_Rego::get($hand_id);
        $check('a rego added by hand gives no club membership', $hand && $club_grants($R) === 0 && RSL_Rego::follow_club($hand, 'test') === '');
        list($O3, $I3) = $make_order($R, array(array($YEAR, '')));
        $set_status($O3, 'processing');
        $r3 = $row($I3[0]);
        $g = $grant($I3[0]);
        $chain = $after($hand->end_date, '+1 day');
        $check('a yearly rego paid while another runs: the club grant starts the day after the running one ends, to the rego\'s end', $r3 && $r3->start_date === $chain
            && $follows($g, $chain, $after($chain, '+1 year -1 day')), $dates($g));
        $check('...and it is the only club grant the account has (the hand-added rego still gives none)', $club_grants($R) === 1);

        $T = $mk('topup');
        list($O4, $I4) = $make_order($T, array(array($TOPUP, ''), array($YEAR, '')));
        $set_status($O4, 'processing');
        $mapping = (new TeamOversight_Memberships())->get_product_mapping($TOPUP);
        $check('a paid team top-up gives no club membership (its product gives one by the Club Manager\'s rule)', is_array($mapping) && $grant($I4[0]) === null);
        $g = $grant($I4[1]);
        $check('...the order\'s rego line grants as before, following the rego', $follows($g, $today, $after($today, '+1 year -1 day')) && $club_grants($T) === 1, $dates($g));

        // ------------------------------------------------------------ the filter itself
        $o = wc_get_order($O4);
        $check('the filter: the top-up\'s line is false', apply_filters('team_oversight_line_grant_window', null, $o->get_item($I4[0]), $o, null, $today) === false);
        $check('...a line of another product keeps the answer it came with', apply_filters('team_oversight_line_grant_window', 'as-is', $loose_item($OTHER, ''), $o, null, $today) === 'as-is');
        $check('...a rego line with its row: the row\'s window', apply_filters('team_oversight_line_grant_window', null, wc_get_order($O1)->get_item($I1[0]), wc_get_order($O1), null, $today) === array($today, $day(68)));
        $check('...with no row, a season line is worked out as grant() would: started, from the payment date',
            RSL_Rego::club_line_window(null, $loose_item($SEASON, $A), $loose_order($P), null, $today) === array($today, $day(68)));
        $check('...to come, from the first night minus 7', RSL_Rego::club_line_window(null, $loose_item($SEASON, $B), $loose_order($P), null, $today) === array($day(23), $day(118)));
        $check('...a season that finished before the payment gives no membership', RSL_Rego::club_line_window(null, $loose_item($SEASON, $C), $loose_order($P), null, $today) === false);
        $check('...a yearly line chains after the account\'s running regos', RSL_Rego::club_line_window(null, $loose_item($YEAR, ''), $loose_order($R), null, $today) === array($after($r3->end_date, '+1 day'), $after($after($r3->end_date, '+1 day'), '+1 year -1 day')));
        // ------------------------------------------------------------ refund, cancel, remove, paid again
        $refund_line($O1, $I1[0]);
        $g = $grant($I1[0]);
        $check('a refund ends the club grant (started: it ends yesterday)', $follows($g, $today, $day(-1)), $dates($g));
        $check('...one moved line, no review line', $lines('membership_followed', $P) === 1 && $lines('membership_order_refunded', $P) === 0);
        $check('...and the filter answers false for that line now (a rego row that covers nothing gives no grant, never months from payment)',
            RSL_Rego::club_line_window(null, wc_get_order($O1)->get_item($I1[0]), wc_get_order($O1), null, $today) === false);
        $refund_line($O2, $I2[0]);
        $g = $grant($I2[0]);
        $check('a refund of a grant not started: it covers nothing (ends the day before its start)', $follows($g, $day(23), $day(22)), $dates($g));

        $S = $mk('cancel');
        list($O5, $I5) = $make_order($S, array(array($SEASON, $A)));
        $set_status($O5, 'processing');
        $set_status($O5, 'cancelled');
        $g = $grant($I5[0]);
        $check('a cancelled order ends the club grant', $follows($g, $today, $day(-1)), $dates($g));
        $set_status($O5, 'processing');
        $g = $grant($I5[0]);
        $check('...the order paid again brings it back', $follows($g, $today, $day(68)) && $row($I5[0])->end_date === $day(40), $dates($g));
        $check('...one moved line each way', $lines('membership_followed', $S) === 2);
        $V = $mk('cancel-ahead');
        list($O6, $I6) = $make_order($V, array(array($SEASON, $B)));
        $set_status($O6, 'processing');
        $set_status($O6, 'cancelled');
        $g1 = $grant($I6[0]);
        $set_status($O6, 'processing');
        $g = $grant($I6[0]);
        $check('...not started: cancelled it covers nothing, paid again it covers the season again', $follows($g1, $day(23), $day(22)) && $follows($g, $day(23), $day(118)), $dates($g1) . ' then ' . $dates($g));

        $W = $mk('remove');
        list($O7, $I7) = $make_order($W, array(array($YEAR, '')));
        $set_status($O7, 'processing');
        $r7 = $row($I7[0]);
        $before = $grant($I7[0]);
        $done = RSL_Rego::revoke($r7->id, 'Removed');
        $g = $grant($I7[0]);
        $check('a league admin\'s remove ends the club grant', $done === true && $follows($before, $today, $after($today, '+1 year -1 day')) && $follows($g, $today, $day(-1)), $dates($g));

        // ------------------------------------------------------------ the season moved; a grant changed by hand
        $H = $mk('hand');
        list($O8, $I8) = $make_order($H, array(array($SEASON, $A)));
        $set_status($O8, 'processing');
        (new TeamOversight_Memberships())->revoke_all($H); // the committee's Revoke all: a change by hand
        $hand_g = $grant($I8[0]);
        $r = RSL_Courts::save_settings($A, array('start' => $day(-14), 'end' => $day(60), 'weekday' => 0));
        $moved = RSL_Rego::follow_hourly();
        $g = $grant($I5[0]);
        $check('the season\'s last night moved later: one hourly run moves the club grant to the new last night plus 28', !is_wp_error($r) && $moved >= 1 && $follows($g, $today, $day(88)), $moved . ' moved, ' . $dates($g));
        $gh = $grant($I8[0]);
        $check('...a grant changed by hand stays as set, stops following, with one left line', $gh && $gh->start_date === $hand_g->start_date && $gh->end_date === $day(-1)
            && $gh->follow_start === null && $gh->follow_end === null && $lines('membership_follow_left', $H) === 1, $dates($gh));
        $check('...a refunded rego\'s grant stays ended', $follows($grant($I1[0]), $today, $day(-1)));
        $s_lines = $lines('membership_followed', $S);
        RSL_Rego::follow_hourly();
        $check('...a second run changes nothing and writes no line', $follows($grant($I5[0]), $today, $day(88)) && $lines('membership_followed', $S) === $s_lines && $lines('membership_follow_left', $H) === 1);

        // ------------------------------------------------------------ a busy answer in revoke() (0.29.0 check)
        $Y = $mk('busy');
        list($O10, $I10) = $make_order($Y, array(array($YEAR, '')));
        $set_status($O10, 'processing');
        $gb = $grant($I10[0]);
        $lock = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        try {
            $got = (string) $lock->get_var($lock->prepare('SELECT GET_LOCK(%s, 0)', $M::FOLLOW_LOCK_PREFIX . intval($gb->id)));
            $done10 = RSL_Rego::revoke($row($I10[0])->id, 'Removed');
            $still = $grant($I10[0]);
        } finally {
            $lock->query('SELECT RELEASE_ALL_LOCKS()');
            $lock->close();
        }
        $check('a yearly rego removed while its club grant is busy (another connection holds its lock): the grant still runs to its end', $got === '1' && $done10 === true
            && $follows($still, $today, $after($today, '+1 year -1 day')), $dates($still));
        $moved10 = RSL_Rego::follow_hourly();
        $g = $grant($I10[0]);
        $check('...the next hourly run ends it, though a yearly rego has no season pass', $moved10 >= 1 && $follows($g, $today, $day(-1)) && $lines('membership_followed', $Y) === 1, $moved10 . ' moved, ' . $dates($g));
        $y_lines = $lines('membership_followed', $Y);
        RSL_Rego::follow_hourly();
        $check('...and the run after that leaves it alone', $follows($grant($I10[0]), $today, $day(-1)) && $lines('membership_followed', $Y) === $y_lines);

        // ------------------------------------------------------------ as 0.28.0 (the switch off)
        add_filter('rsl_club_follow_available', $off);
        $check('switched off: club_follows() is false and the filter passes its answer through', RSL_Rego::club_follows() === false
            && RSL_Rego::club_line_window('as-is', wc_get_order($O1)->get_item($I1[0]), wc_get_order($O1), null, $today) === 'as-is');
        $X = $mk('old-season');
        list($O9, $I9) = $make_order($X, array(array($SEASON, $A)));
        $set_status($O9, 'processing');
        $twelve = $after($today, '+12 months');
        $check('...a paid season rego gives months from payment, not following (as 0.28.0)', $plain($grant($I9[0]), $today, $twelve), $dates($grant($I9[0])));
        $Y = $mk('old-refund');
        list($O10, $I10) = $make_order($Y, array(array($SEASON, $A)));
        $set_status($O10, 'processing');
        $refund_line($O10, $I10[0]);
        $check('...a refund ends the rego and only flags the club grant for review', RSL_Rego::club_window($row($I10[0])) === null && $plain($grant($I10[0]), $today, $twelve)
            && $lines('membership_order_refunded', $Y) >= 1 && $lines('membership_followed', $Y) === 0, $dates($grant($I10[0])));
        $Z = $mk('old-yearly');
        list($O11, $I11) = $make_order($Z, array(array($YEAR, '')));
        $set_status($O11, 'processing');
        $check('...a yearly rego likewise', $plain($grant($I11[0]), $today, $twelve));
        $check('...the hourly job moves nothing, follow_club() does nothing, the backfill needs 2.1.2', RSL_Rego::follow_hourly() === 0 && RSL_Rego::follow_club($row($I9[0]), 'test') === ''
            && strpos(RSL_Rego::follow_backfill(false)['lines'][0], 'Club Manager 2.1.2') !== false);
        remove_filter('rsl_club_follow_available', $off);
        RSL_Rego::follow_hourly();
        $check('switched back on, the hourly job leaves a grant that doesn\'t follow as it is', $plain($grant($I9[0]), $today, $twelve) && $plain($grant($I11[0]), $today, $twelve));

        // ------------------------------------------------------------ the backfill (only this test's rows)
        $rx = $row($I9[0]);
        $rz = $row($I11[0]);
        $gx = $grant($I9[0]);
        $gz = $grant($I11[0]);
        $only = array(intval($rx->id), intval($rz->id));
        $adopted_now = get_option($adopted_option, '__unset__');
        $year_end = $after($today, '+1 year -1 day');
        $dry = RSL_Rego::follow_backfill(false, $only);
        $want = array(
            'rego ' . $rx->id . ' grant ' . $gx->id . ' order ' . $O9 . ': now ' . $today . '..' . $twelve . ' -> ' . $today . '..' . $day(88),
            'rego ' . $rz->id . ' grant ' . $gz->id . ' order ' . $O11 . ': now ' . $today . '..' . $twelve . ' -> ' . $today . '..' . $year_end,
        );
        $check('the backfill\'s dry run lists each grant with its dates now and after (ids and dates only)', $dry['grants'] === 2 && $dry['lines'] === $want, implode(' | ', $dry['lines']));
        $check('...and writes nothing', $plain($grant($I9[0]), $today, $twelve) && $plain($grant($I11[0]), $today, $twelve) && get_option($adopted_option, '__unset__') === $adopted_now
            && $lines('membership_followed', $X) === 0 && $lines('membership_followed', $Z) === 0);
        $run1 = RSL_Rego::follow_backfill(true, $only);
        $check('applied: both grants follow and move to the rego\'s window (the yearly one a day shorter)', $run1['adopted'] === 2 && $run1['moved'] === 2
            && $follows($grant($I9[0]), $today, $day(88)) && $follows($grant($I11[0]), $today, $year_end), implode(' | ', $run1['lines']));
        $adopted = get_option($adopted_option, array());
        $check('...recorded in the Club Manager\'s adopted grants', is_array($adopted) && in_array(intval($gx->id), array_map('intval', $adopted), true) && in_array(intval($gz->id), array_map('intval', $adopted), true));
        $x_lines = $lines('membership_followed', $X);
        $run2 = RSL_Rego::follow_backfill(true, $only);
        $check('applied twice: the second run finds nothing and changes nothing', $run2['grants'] === 0 && $run2['moved'] === 0 && $run2['adopted'] === 0
            && $follows($grant($I9[0]), $today, $day(88)) && $follows($grant($I11[0]), $today, $year_end) && $lines('membership_followed', $X) === $x_lines, implode(' | ', $run2['lines']));
        $check('...and a refunded order\'s grant left out of the run is untouched', $plain($grant($I10[0]), $today, $twelve));
        $check('a grant made after the deploy follows without the backfill (paid above)', $follows($grant($I3[0]), $chain, $after($chain, '+1 year -1 day')));
    }
} catch (Throwable $thrown) {
    $fails++;
    echo 'FAIL: threw ' . get_class($thrown) . ': ' . $thrown->getMessage() . ' (line ' . $thrown->getLine() . ")\n";
} finally {
    remove_filter('rsl_club_follow_available', $off);
    foreach ($orders as $oid) {
        $order = wc_get_order($oid);
        if (!$order) {
            continue;
        }
        foreach ($order->get_refunds() as $refund) {
            $orders[] = $refund->get_id();
            $refund->delete(true);
        }
        $order->delete(true);
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $orders))));
    if ($ids) {
        $in = implode(',', $ids);
        $wpdb->query("DELETE FROM {$wpdb->prefix}wc_order_stats WHERE order_id IN ($in) OR parent_id IN ($in)");
        $wpdb->query("DELETE FROM {$wpdb->prefix}wc_order_product_lookup WHERE order_id IN ($in)");
    }
    foreach ($products as $pid) {
        if (get_post($pid)) {
            wp_delete_post($pid, true);
        }
        wc_delete_product_transients($pid);
    }
    foreach ($saved as $option => $value) {
        if ($value === '__unset__') {
            delete_option($option);
        } else {
            update_option($option, $value);
        }
    }
    $all = get_option(RSL_Courts::SETTINGS_OPTION, array());
    if (is_array($all)) {
        foreach ($settings_before as $k => $value) {
            if ($value === '__unset__') {
                unset($all[$k]);
            } else {
                $all[$k] = $value;
            }
        }
        update_option(RSL_Courts::SETTINGS_OPTION, $all, false);
    }
    if ($adopted_option !== '') {
        if ($adopted_before === '__unset__') {
            delete_option($adopted_option);
        } else {
            update_option($adopted_option, $adopted_before, false);
        }
    }
    $uids = array_values(array_filter($users, function ($u) { return is_int($u) && $u > 0; }));
    if ($uids) {
        $in = implode(',', $uids);
        $wpdb->query("DELETE FROM $regos WHERE user_id IN ($in)");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($grants_table)))) {
            $wpdb->query("DELETE FROM $grants_table WHERE user_id IN ($in)");
        }
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($log_table)))) {
            $wpdb->query("DELETE FROM $log_table WHERE subject_user_id IN ($in)");
        }
    }
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}wc_customer_lookup WHERE email LIKE %s", 'rslcm-%-' . $wpdb->esc_like((string) $suffix) . '@example.test'));
    rsl_dev_delete_users($users);
    rsl_dev_release_mail($hold);
}
echo $fails ? "$fails FAILED\n" : "ALL PASSED ($checks checks)\n";
