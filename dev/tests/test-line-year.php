<?php
/**
 * The year a league order line is for (0.30.0, club decision 11 Dec 2026, with Club Manager 2.3.2):
 * the league's answer to the Club Manager's murvc_order_line_year filter. The Club Manager puts
 * that year in front of the line's name at checkout and keeps it as the line's hidden meta; the
 * league never sets or reads a line's name.
 *
 * Pure: RSL_Seasons::year_of() and RSL_Rego::yearly_year() (the calendar year holding most of a
 * yearly rego's 12 months, a tie to the start's year, '' for a bad date). RSL_Payments::
 * topup_season(). The filter, called as the Club Manager calls it: a season rego line (the cart
 * line's season, else the order line's, else the sign-up season's; a year it came with ignored),
 * a yearly rego line (12 months from today, or chained after a running rego as grant() chains it,
 * which grant() for the purchase then agrees with; the order's customer, never the person signed
 * in; with no customer on the order yet, the person signed in), a team top-up (the team's own season
 * from the cart line, else from the line's meta; no team, or a team that's gone: the sign-up
 * season's), another product and anything that isn't an order line (the year as it came), and
 * order_line_year() writing no meta on any line. The product screen's words
 * (murvc_order_line_year_rule), the league's own for its three products whatever words came in. The real checkout hook fired on order
 * lines that are never saved: the league's own line meta is still written and, with the Club
 * Manager's TeamOversight_Line_Year, each league line is named "<year> <product name>" with the
 * year as meta, another product's line is untouched and firing the hook twice never prefixes
 * twice (SKIP without it; then every line keeps its product's name). A source check: no league
 * file calls ->set_name( at all, or ->get_name( on anything but a product in the admin pickers.
 *
 *   wp eval-file dev/tests/test-line-year.php
 *
 * Throwaway accounts rslly-<tag>-<time>@example.test, private throwaway products set into the
 * three product options, one pending team in a far season (2086), the sign-up season pinned to a
 * far season (2096), other far season keys (2083, 2085); no order is saved. Mail is held
 * (dev/lib-mail-stop.php). The cleanup deletes the products, the team, the accounts' rego rows
 * and the accounts, and puts the options back as they were.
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

$S = '2083-mid1';      // the season a season rego's cart line names
$S_META = '2085-mid2'; // the season on an order line's meta only
$SIGNUP = '2096-post'; // the sign-up season, pinned for the test
$TEAM_S = '2086-mid2'; // the top-up team's own season
$yr = function ($key) { return substr($key, 0, 4); };
$today = current_time('Y-m-d');
$day = function ($n) use ($today) { return date('Y-m-d', strtotime($today . ' ' . ($n < 0 ? '' : '+') . intval($n) . ' days')); };
$after = function ($ymd, $what) { return date('Y-m-d', strtotime($ymd . ' ' . $what)); };
$CM = 'TeamOversight_Line_Year';
$cm_line = class_exists($CM);
$META = $cm_line && defined($CM . '::META') ? constant($CM . '::META') : '_murvc_revenue_year';
$regos = RSL_Database::table('regos');
$was_user = get_current_user_id();

// Everything the cleanup reads, set before the try.
$users = array();
$products = array();
$team_ids = array();
$saved = array(
    RSL_Rego::PRODUCT_OPTION => get_option(RSL_Rego::PRODUCT_OPTION, '__unset__'),
    RSL_Rego::SEASON_PRODUCT_OPTION => get_option(RSL_Rego::SEASON_PRODUCT_OPTION, '__unset__'),
    RSL_Payments::PRODUCT_OPTION => get_option(RSL_Payments::PRODUCT_OPTION, '__unset__'),
    RSL_Seasons::SIGNUP_OPTION => get_option(RSL_Seasons::SIGNUP_OPTION, '__unset__'),
);

$mk = function ($tag) use ($suffix, &$users) {
    $u = wp_insert_user(array('user_login' => "rslly-$tag-$suffix", 'user_email' => "rslly-$tag-$suffix@example.test", 'user_pass' => wp_generate_password(24),
        'display_name' => "RSLLY $tag", 'first_name' => 'Lytest', 'last_name' => ucfirst($tag), 'role' => 'subscriber'));
    if (is_wp_error($u)) {
        throw new Exception("Couldn't make the test account $tag: " . $u->get_error_message());
    }
    $users[] = intval($u);
    return intval($u);
};
// A private product (no year-like word in its name, so the expected name is plain).
$make_product = function ($name) use (&$products, $suffix) {
    $p = new WC_Product_Simple();
    $p->set_name("Lytest $name $suffix");
    $p->set_regular_price('10');
    $p->set_virtual(true);
    $p->set_status('private');
    $p->set_catalog_visibility('hidden');
    $id = intval($p->save());
    if (!$id) {
        throw new Exception("Couldn't make the product $name.");
    }
    $products[] = $id;
    return $id;
};
$title = function ($product_id) { return (string) get_post_field('post_title', $product_id, 'raw'); };
// An order line that is never saved, with line meta.
$loose_item = function ($product_id, $meta = array()) {
    $item = new WC_Order_Item_Product();
    $item->set_product_id($product_id);
    $item->set_quantity(1);
    foreach ($meta as $k => $v) {
        $item->add_meta_data($k, $v, true);
    }
    return $item;
};
$loose_order = function ($uid) {
    $order = new WC_Order();
    $order->set_customer_id($uid);
    return $order;
};
// A cart line's values as WooCommerce passes them to the checkout hook, plus $extra.
$cart_line = function ($product_id, $extra = array()) {
    return array_merge(array('key' => 'lytest', 'product_id' => $product_id, 'variation_id' => 0, 'variation' => array(), 'quantity' => 1,
        'line_tax_data' => array('subtotal' => array(), 'total' => array()), 'line_subtotal' => 10, 'line_subtotal_tax' => 0, 'line_total' => 10, 'line_tax' => 0), $extra);
};
// The filter as the Club Manager applies it.
$ask = function ($year, $item, $values, $order) { return apply_filters('murvc_order_line_year', $year, $item, $values, $order); };

try {
    // ---------------------------------------------------------------- pure
    $check('year_of(): the year a season key names, as a string', RSL_Seasons::year_of('2083-mid1') === '2083' && RSL_Seasons::year_of('2096-post') === '2096');
    $check('...\'\' for a bad key (not a key, a part that isn\'t a season, not a string)', RSL_Seasons::year_of('x') === '' && RSL_Seasons::year_of('2083-foo') === ''
        && RSL_Seasons::year_of('') === '' && RSL_Seasons::year_of(null) === '' && RSL_Seasons::year_of(2083) === '' && RSL_Seasons::year_of(array('2083-pre')) === '');
    $want = array('2026-12-11' => '2027', '2027-01-01' => '2027', '2027-07-03' => '2028', '2027-07-02' => '2027', '2026-07-03' => '2027', '2026-07-02' => '2026',
        '2027-12-31' => '2028', '2028-02-29' => '2028');
    $got = array();
    foreach ($want as $start => $year) {
        $got[$start] = RSL_Rego::yearly_year($start);
    }
    $check('yearly_year(): the calendar year holding most of the 12 months (11 Dec 2026 -> 2027, 1 Jan 2027 -> 2027, 3 Jul 2027 -> 2028), a tie to the start\'s year',
        $got === $want, wp_json_encode($got));
    $bad = array('x', '', '2027-02-30', '2027-13-01', '2027-1-01', '2027-01-01 10:00:00', ' 2027-01-01');
    $bad_got = array_map(array('RSL_Rego', 'yearly_year'), $bad);
    $check('...\'\' for a bad date', $bad_got === array_fill(0, count($bad), '') && RSL_Rego::yearly_year(null) === '' && RSL_Rego::yearly_year(20270101) === '', wp_json_encode($bad_got));

    // ---------------------------------------------------------------- set-up
    $YEAR = $make_product('yearly rego');
    $SEASON = $make_product('season rego');
    $TOPUP = $make_product('team top-up');
    $OTHER = $make_product('other');
    update_option(RSL_Rego::PRODUCT_OPTION, $YEAR);
    update_option(RSL_Rego::SEASON_PRODUCT_OPTION, $SEASON);
    update_option(RSL_Payments::PRODUCT_OPTION, $TOPUP);
    RSL_Seasons::set_signup($SIGNUP);
    $team = RSL_Teams::create($TEAM_S, array('name' => "Lytest team $suffix", 'division' => 'ranked', 'status' => 'pending'));
    if (is_wp_error($team)) {
        throw new Exception("Couldn't make the team: " . $team->get_error_message());
    }
    $T = intval($team->id);
    $team_ids[] = $T;
    $gone = intval($wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM " . RSL_Database::table('teams'))) + 1000;
    $U = $mk('buyer');
    $R = $mk('renewer');
    $check('set-up: the sign-up season pinned to a far season, a team in another', RSL_Seasons::signup() === $SIGNUP && RSL_Teams::get($T)->season === $TEAM_S);
    $check('the filters are added at 10 (inert without the Club Manager, which alone applies them)',
        has_filter('murvc_order_line_year', array('RSL_Rego', 'order_line_year')) === 10 && has_filter('murvc_order_line_year_rule', array('RSL_Rego', 'order_line_year_rule')) === 10);

    // ---------------------------------------------------------------- topup_season()
    $check('topup_season(): the team\'s own season (the one its credit is booked to)', RSL_Payments::topup_season($T) === $TEAM_S);
    $check('...the sign-up season with no team, or a team that\'s gone', RSL_Payments::topup_season(0) === $SIGNUP && RSL_Payments::topup_season($gone) === $SIGNUP);

    // ---------------------------------------------------------------- the filter: a season rego
    $o = $loose_order($U);
    $with_meta = function () use ($loose_item, $SEASON, $S_META) { return $loose_item($SEASON, array(RSL_Rego::SEASON_META => $S_META)); };
    $got = $ask('', $loose_item($SEASON), $cart_line($SEASON, array(RSL_Rego::CART_SEASON => $S)), $o);
    $check('a season rego line: the year of the season in its cart line', $got === $yr($S), var_export($got, true));
    $got = $ask('', $with_meta(), $cart_line($SEASON, array(RSL_Rego::CART_SEASON => $S)), $o);
    $check('...the cart line\'s season wins over the order line\'s meta', $got === $yr($S), var_export($got, true));
    $got = $ask('', $with_meta(), array(), $o);
    $check('...meta only (no cart line): the order line\'s season', $got === $yr($S_META), var_export($got, true));
    $got = $ask('', $with_meta(), $cart_line($SEASON, array(RSL_Rego::CART_SEASON => '2083-foo')), $o);
    $check('...a bad season in the cart line: the order line\'s season', $got === $yr($S_META), var_export($got, true));
    $got = $ask('', $loose_item($SEASON), $cart_line($SEASON), $o);
    $check('...neither: the sign-up season\'s year (as a live payment takes it)', $got === $yr($SIGNUP), var_export($got, true));
    $got = $ask('1999', $loose_item($SEASON), $cart_line($SEASON, array(RSL_Rego::CART_SEASON => $S)), $o);
    $check('...a year it came with is ignored for a league line', $got === $yr($S), var_export($got, true));
    $got = RSL_Rego::order_line_year('', $with_meta(), 'not an array', $o);
    $check('...values that aren\'t an array count as none', $got === $yr($S_META), var_export($got, true));

    // ---------------------------------------------------------------- the filter: a yearly rego
    $got = $ask('', $loose_item($YEAR), $cart_line($YEAR), $loose_order($U));
    $check('a yearly rego line: the year most of the 12 months from today fall in', $got === RSL_Rego::yearly_year($today), var_export($got, true));
    $first = RSL_Rego::grant($R, array('start' => $day(-10), 'source' => 'manual', 'note' => 'Lytest added by hand'));
    $first_row = $first ? RSL_Rego::get($first) : null;
    $second = $first_row ? RSL_Rego::grant($R, array('start' => $after($first_row->end_date, '+1 day'), 'source' => 'manual', 'note' => 'Lytest added by hand')) : 0;
    $run_end = RSL_Rego::rego_valid_until($R, $today);
    $chain = $run_end ? $after($run_end, '+1 day') : '';
    $got = $ask('', $loose_item($YEAR), $cart_line($YEAR), $loose_order($R));
    $got_chain = $got;
    $check('...chained after a running rego (two years of regos added by hand): the year of the 12 months from the day after it ends, as grant() starts it',
        $first && $second && $chain > $after($today, '+1 year') && $got === RSL_Rego::yearly_year($chain) && $got !== RSL_Rego::yearly_year($today), var_export($got, true) . ' from ' . $chain);
    $got = $ask('1999', $loose_item($YEAR), $cart_line($YEAR), $loose_order($U));
    $check('...a year it came with is ignored', $got === RSL_Rego::yearly_year($today), var_export($got, true));
    wp_set_current_user($R);
    $no_customer = $ask('', $loose_item($YEAR), $cart_line($YEAR), new WC_Order());
    $no_order = $ask('', $loose_item($YEAR), $cart_line($YEAR), null);
    wp_set_current_user($was_user);
    $check('...no customer on the order yet (the block checkout makes its lines first), or no order: the person signed in',
        $chain !== '' && $no_customer === RSL_Rego::yearly_year($chain) && $no_order === RSL_Rego::yearly_year($chain), var_export(array($no_customer, $no_order), true));
    wp_set_current_user($R);
    $cust_wins = $ask('', $loose_item($YEAR), $cart_line($YEAR), $loose_order($U));
    wp_set_current_user($was_user);
    $check('...an order with a customer: the customer\'s regos, never those of the person signed in',
        $cust_wins === RSL_Rego::yearly_year($today) && $cust_wins !== RSL_Rego::yearly_year($chain), var_export($cust_wins, true));
    // What grant() really does for that purchase (it adds a third rego, so this comes after every check that reads the chain).
    $bought = RSL_Rego::grant($R, array('source' => 'purchase', 'note' => 'Lytest purchase'));
    $bought_row = $bought ? RSL_Rego::get($bought) : null;
    $check('...and grant() for the purchase starts the rego on a day whose 12 months fall mostly in that same year',
        $bought_row && $bought_row->start_date === $chain && $got_chain === RSL_Rego::yearly_year($bought_row->start_date),
        var_export(array($got_chain, $bought_row ? $bought_row->start_date : null), true));

    // ---------------------------------------------------------------- the filter: a team top-up
    $topup_cart = array(RSL_Payments::CART_KEY => array('team_id' => $T, 'user_id' => $U, 'amount' => 25));
    $got = $ask('', $loose_item($TOPUP), $cart_line($TOPUP, $topup_cart), $o);
    $check('a team top-up line: the year of the team\'s own season, from its cart line', $got === $yr($TEAM_S), var_export($got, true));
    $got = $ask('', $loose_item($TOPUP, array('_rsl_topup_team' => $T)), array(), $o);
    $check('...from the line\'s meta only', $got === $yr($TEAM_S), var_export($got, true));
    $got = array($ask('', $loose_item($TOPUP), $cart_line($TOPUP), $o), $ask('', $loose_item($TOPUP, array('_rsl_topup_team' => $gone)), array(), $o));
    $check('...no team, or a team that\'s gone: the sign-up season\'s year', $got === array($yr($SIGNUP), $yr($SIGNUP)), var_export($got, true));
    $got = $ask('1999', $loose_item($TOPUP), $cart_line($TOPUP, $topup_cart), $o);
    $check('...a year it came with is ignored', $got === $yr($TEAM_S), var_export($got, true));

    // ---------------------------------------------------------------- the filter: anything else
    $got = array($ask('', $loose_item($OTHER), $cart_line($OTHER), $o), $ask('keep', $loose_item($OTHER), $cart_line($OTHER), $o));
    $check('another product\'s line: the year as it came (\'\' stays \'\', and so does anything else)', $got === array('', 'keep'), var_export($got, true));
    // The Club Manager only ever passes order lines: these are the league's own guard, called directly.
    $got = array(RSL_Rego::order_line_year('keep', 'not a line', array(), null), RSL_Rego::order_line_year('', null), RSL_Rego::order_line_year('keep', new stdClass(), array(), null));
    $check('anything that isn\'t an order line: the year as it came', $got === array('keep', '', 'keep'), var_export($got, true));
    // The league only answers: it never writes a line's meta (the Club Manager keeps the year).
    $meta_of = function ($item) {
        return wp_json_encode(array_map(function ($m) { return array($m->key, $m->value); }, $item->get_meta_data())); // current values (get_data() is the copy from when it was made)
    };
    $touched = array();
    foreach (array(
        'season' => array($loose_item($SEASON, array(RSL_Rego::SEASON_META => $S_META)), $cart_line($SEASON, array(RSL_Rego::CART_SEASON => $S))),
        'yearly' => array($loose_item($YEAR), $cart_line($YEAR)),
        'top-up' => array($loose_item($TOPUP, array('_rsl_topup_team' => $T)), $cart_line($TOPUP, $topup_cart)),
        'other' => array($loose_item($OTHER), $cart_line($OTHER)),
    ) as $kind => $pair) {
        $before = $meta_of($pair[0]);
        RSL_Rego::order_line_year('', $pair[0], $pair[1], $o);
        if ($meta_of($pair[0]) !== $before) {
            $touched[] = $kind;
        }
    }
    $check('order_line_year() writes no meta on any line (season, yearly, top-up, other)', $touched === array(), implode(', ', $touched));

    // ---------------------------------------------------------------- the product screen's words
    $rule = function ($product_id, $words = '') { return apply_filters('murvc_order_line_year_rule', $words, $product_id); };
    $got = array($rule($SEASON), $rule($YEAR), $rule($TOPUP));
    $check('the product screen\'s words for the season rego, the yearly rego and the team top-up', $got === array('the season registered for (set by the Social League)',
        'the year most of its 12 months fall in (set by the Social League)', 'the team\'s season (set by the Social League)'), var_export($got, true));
    $got = array(RSL_Rego::order_line_year_rule('keep', $SEASON), RSL_Rego::order_line_year_rule('keep', $YEAR), RSL_Rego::order_line_year_rule('keep', $TOPUP));
    $check('...its own words for its three products even when other words came in', $got === array('the season registered for (set by the Social League)',
        'the year most of its 12 months fall in (set by the Social League)', 'the team\'s season (set by the Social League)'), var_export($got, true));
    $got = array($rule($OTHER), $rule($OTHER, 'keep'), RSL_Rego::order_line_year_rule('keep', 0));
    $check('...another product keeps the words it came with', $got === array('', 'keep', 'keep'), var_export($got, true));

    // ---------------------------------------------------------------- the real checkout hook (order lines never saved)
    $fire = function ($item, $product_id, $extra, $order) use ($cart_line) {
        do_action('woocommerce_checkout_create_order_line_item', $item, 'lytest', $cart_line($product_id, array_merge(array('data' => wc_get_product($product_id)), $extra)), $order);
        return $item;
    };
    // As WooCommerce's create_order_line_items() makes the line: named after its product.
    $line_of = function ($product_id) {
        $item = new WC_Order_Item_Product();
        $item->set_product(wc_get_product($product_id));
        $item->set_quantity(1);
        return $item;
    };
    $o2 = $loose_order($U);
    $hs = $fire($line_of($SEASON), $SEASON, array(RSL_Rego::CART_SEASON => $S), $o2);
    $hy = $fire($line_of($YEAR), $YEAR, array(), $o2);
    $ht = $fire($line_of($TOPUP), $TOPUP, $topup_cart, $o2);
    $ho = $fire($line_of($OTHER), $OTHER, array(), $o2);
    $check('the real hook: the league\'s own line meta is still written (the season; the top-up\'s team and payer; no season on a yearly line)',
        $hs->get_meta(RSL_Rego::SEASON_META) === $S && intval($ht->get_meta('_rsl_topup_team')) === $T && intval($ht->get_meta('_rsl_topup_user')) === $U
        && $hy->get_meta(RSL_Rego::SEASON_META) === '');
    $named = function ($item, $product_id, $year) use ($META, $title) {
        return $item->get_name() === $year . ' ' . $title($product_id) && (string) $item->get_meta($META) === $year;
    };
    $desc = function ($item) use ($META) { return $item->get_name() . ' / ' . var_export($item->get_meta($META), true); };
    if (!$cm_line) {
        $skip('the names and the year meta: the Club Manager\'s TeamOversight_Line_Year isn\'t on this site (Club Manager before 2.3.2)');
        $check('...without it, every line keeps its product\'s name (the league never names a line)', $hs->get_name() === $title($SEASON) && $hy->get_name() === $title($YEAR)
            && $ht->get_name() === $title($TOPUP) && $ho->get_name() === $title($OTHER), $desc($hs) . ' | ' . $desc($ht));
    } else {
        $prio = has_action('woocommerce_checkout_create_order_line_item', array($CM, 'name_line'));
        if ($prio === false && defined($CM . '::PRIORITY')) {
            $prio = intval(constant($CM . '::PRIORITY')); // registered some other way: its own constant
        }
        $check('the Club Manager names lines after the league writes its line meta (its hook above 10)', $prio !== false && $prio > 10, var_export($prio, true));
        $check('...a season rego line: the season\'s year in front of the product\'s name, and as the line\'s meta', $named($hs, $SEASON, $yr($S)), $desc($hs));
        $check('...a yearly rego line: the year most of its 12 months fall in', $named($hy, $YEAR, RSL_Rego::yearly_year($today)), $desc($hy));
        $check('...a team top-up line: the year of the team\'s season', $named($ht, $TOPUP, $yr($TEAM_S)), $desc($ht));
        $check('...another product\'s line: its name untouched, no year', $ho->get_name() === $title($OTHER) && (string) $ho->get_meta($META) === '', $desc($ho));
        $once = $hs->get_name();
        $fire($hs, $SEASON, array(RSL_Rego::CART_SEASON => $S), $o2);
        $check('...firing the hook again on the same line never prefixes twice', $hs->get_name() === $once && $named($hs, $SEASON, $yr($S)), $desc($hs));
    }

    // ---------------------------------------------------------------- source check
    $sources = '';
    foreach ((array) glob(RSL_PLUGIN_DIR . 'includes/*.php') as $file) {
        $sources .= (string) file_get_contents($file);
    }
    $sources .= (string) file_get_contents(RSL_PLUGIN_DIR . 'reds-social-league.php');
    // No name is set on anything; a name is read only from a product in the two admin product pickers ($p, $product), so any
    // other ->get_name( (a chain like $order->get_item($id)->get_name( included) fails. The array form $item['name'] can't be
    // told from a plain array's key, so it isn't checked.
    $check('no league file sets or reads an order line\'s name (it picks out its lines by product and meta)', $sources !== ''
        && strpos($sources, '->set_name(') === false && !preg_match('/(?<!\$p)(?<!\$product)->get_name\(/', $sources) && strpos($sources, 'order_item_name') === false);
} catch (Throwable $thrown) {
    $fails++;
    echo 'FAIL: threw ' . get_class($thrown) . ': ' . $thrown->getMessage() . ' (line ' . $thrown->getLine() . ")\n";
} finally {
    wp_set_current_user($was_user);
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
    foreach ($team_ids as $tid) {
        $wpdb->delete(RSL_Database::table('team_members'), array('team_id' => $tid));
        $wpdb->delete(RSL_Database::table('teams'), array('id' => $tid));
    }
    $uids = array_values(array_filter($users, function ($u) { return is_int($u) && $u > 0; }));
    if ($uids) {
        $wpdb->query("DELETE FROM $regos WHERE user_id IN (" . implode(',', $uids) . ")");
    }
    rsl_dev_delete_users($users);
    rsl_dev_release_mail($hold);
}
echo $fails ? "$fails FAILED\n" : "ALL PASSED ($checks checks)\n";
