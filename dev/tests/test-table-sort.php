<?php
/**
 * Sortable tables (0.25.0): every list table on a Social League admin
 * screen sorts by its headings, through one script (assets/table-sort.js).
 * The sorting itself was checked in a browser against sample tables and the
 * real screens; this checks the PHP side: the hook, which admin pages load
 * it (applies()), the enqueue, the two asset files (the script never writes
 * markup), and the markers on the tables that need one. It writes nothing:
 * $_GET['page'] and the script queue are put back.
 *
 *   wp eval-file dev/tests/test-table-sort.php
 */

if (!defined('WP_CLI') || !WP_CLI || (wp_get_environment_type() === 'production' && !getenv('RSL_DEV'))) {
    exit("Local copy only: run with wp eval-file, with RSL_DEV=1 set (docker exec -e RSL_DEV=1 ...).\n");
}

$fails = 0;
$check = function ($label, $ok, $detail = '') use (&$fails) {
    if (!$ok) { $fails++; }
    echo ($ok ? "OK: $label\n" : "FAIL: $label" . ($detail !== '' ? " — $detail" : '') . "\n");
};
$had_page = array_key_exists('page', $_GET);
$old_page = $had_page ? $_GET['page'] : null;
$handle = 'rsl-table-sort';

try {
    // ------------------------------------------------------------ the class and its hook
    $check('the class is loaded', class_exists('RSL_Table_Sort'));
    $check('the enqueue hook is registered', has_action('admin_enqueue_scripts', array('RSL_Table_Sort', 'enqueue')) !== false);
    RSL_Table_Sort::register_hooks();
    RSL_Table_Sort::register_hooks();
    $count = 0;
    global $wp_filter;
    if (isset($wp_filter['admin_enqueue_scripts'])) {
        foreach ($wp_filter['admin_enqueue_scripts']->callbacks as $callbacks) {
            foreach ($callbacks as $cb) {
                if (is_array($cb['function']) && $cb['function'][0] === 'RSL_Table_Sort' && $cb['function'][1] === 'enqueue') { $count++; }
            }
        }
    }
    $check('registering again adds it once only', $count === 1, "found $count");
    $handle = RSL_Table_Sort::HANDLE;

    // ------------------------------------------------------------ which admin pages
    $pages = array(RSL_Admin::PAGE, RSL_Admin::REG_PAGE, RSL_Admin_Courts::PAGE, RSL_Admin_Fixtures::PAGE, RSL_Admin_Officials::PAGE,
        RSL_Admin_Payments::PAGE, RSL_Admin_Free_Agents::PAGE, RSL_Admin_Emails::PAGE, RSL_Admin_Email_Log::PAGE, RSL_Access::PAGE);
    $missed = array();
    foreach ($pages as $slug) {
        if (!RSL_Table_Sort::applies($slug)) { $missed[] = $slug; }
    }
    $check('every Social League admin page is taken', count($pages) === 10 && !$missed, implode(', ', $missed));
    $taken = array();
    foreach (array('', 'team-oversight', 'team-oversight-invoices', 'club-membership', 'wc-settings', 'xrsl-teams', 'RSL-teams', 'rsl') as $slug) {
        if (RSL_Table_Sort::applies($slug)) { $taken[] = $slug; }
    }
    $check('no other page is taken (the slug must start rsl-)', !$taken, implode(', ', $taken));
    $check('a page that is not text is nobody\'s', !RSL_Table_Sort::applies(array('rsl-teams')) && !RSL_Table_Sort::applies(0) && !RSL_Table_Sort::applies(false));
    unset($_GET['page']);
    $check('with no page in the address it does not apply', !RSL_Table_Sort::applies());
    $_GET['page'] = RSL_Admin_Payments::PAGE;
    $check('the current page is read from the address', RSL_Table_Sort::applies());
    $_GET['page'] = array('rsl-teams');
    $check('an array in the address is refused', !RSL_Table_Sort::applies());

    // Every page slug constant in the plugin starts rsl- (a screen under another prefix would get no sorting).
    $stray = array();
    foreach (glob(RSL_PLUGIN_DIR . 'includes/*.php') as $file) {
        if (preg_match_all('/const\s+(?:[A-Z_]*PAGE)\s*=\s*\'([^\']+)\'/', file_get_contents($file), $m)) {
            foreach ($m[1] as $slug) {
                if (strpos($slug, RSL_Table_Sort::PAGE_PREFIX) !== 0) { $stray[] = $slug . ' (' . basename($file) . ')'; }
            }
        }
    }
    $check('every page slug constant in the plugin starts rsl-', !$stray, implode(', ', $stray));

    // ------------------------------------------------------------ the enqueue
    wp_dequeue_script($handle);
    wp_dequeue_style($handle);
    $_GET['page'] = 'team-oversight-invoices';
    RSL_Table_Sort::enqueue();
    $check('nothing is loaded on another plugin\'s screen', !wp_script_is($handle, 'enqueued') && !wp_style_is($handle, 'enqueued'));
    unset($_GET['page']);
    RSL_Table_Sort::enqueue();
    $check('nothing is loaded on a screen with no page', !wp_script_is($handle, 'enqueued'));
    $_GET['page'] = RSL_Admin_Free_Agents::PAGE;
    RSL_Table_Sort::enqueue();
    $check('Free Agents loads the script and the stylesheet', wp_script_is($handle, 'enqueued') && wp_style_is($handle, 'enqueued'));
    $script = isset(wp_scripts()->registered[$handle]) ? wp_scripts()->registered[$handle] : null;
    $style = isset(wp_styles()->registered[$handle]) ? wp_styles()->registered[$handle] : null;
    $check('the script is the plugin\'s own file, with the plugin version and no dependency', $script && $script->src === RSL_PLUGIN_URL . 'assets/table-sort.js' && $script->ver === RSL_VERSION && $script->deps === array());
    $check('the script goes in the footer, after the tables', $script && intval(wp_scripts()->get_data($handle, 'group')) === 1);
    $check('the stylesheet is the plugin\'s own file, with the plugin version', $style && $style->src === RSL_PLUGIN_URL . 'assets/table-sort.css' && $style->ver === RSL_VERSION);

    // ------------------------------------------------------------ the asset files
    $js = is_readable(RSL_PLUGIN_DIR . 'assets/table-sort.js') ? file_get_contents(RSL_PLUGIN_DIR . 'assets/table-sort.js') : '';
    $css = is_readable(RSL_PLUGIN_DIR . 'assets/table-sort.css') ? file_get_contents(RSL_PLUGIN_DIR . 'assets/table-sort.css') : '';
    $check('both files are in the build', $js !== '' && $css !== '');
    $bad = array();
    foreach (array('innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', 'jQuery', 'fetch(', 'XMLHttpRequest', 'localStorage', 'murvc') as $word) {
        if (strpos($js . $css, $word) !== false) { $bad[] = $word; }
    }
    $check('the script never writes markup, asks the server nothing, keeps nothing and names no other plugin', !$bad, implode(', ', $bad));
    $check('the script reads every marker the screens use', strpos($js, 'data-nosort') !== false && strpos($js, 'data-sort-child') !== false && strpos($js, 'data-sort-pin') !== false && strpos($js, "getAttribute('data-sort')") !== false);
    $check('the script takes list tables only and never a form table', strpos($js, 'widefat|wp-list-table|rsl-sortable') !== false && strpos($js, 'form-table') !== false);
    $check('the heading is a real button that sets aria-sort', strpos($js, "document.createElement('button')") !== false && strpos($js, "button.className = 'rsl-sort'") !== false && strpos($js, "setAttribute('aria-sort'") !== false);
    $check('the stylesheet styles the button and its states', strpos($css, '.rsl-sort') !== false && strpos($css, 'th[aria-sort="ascending"]') !== false && strpos($css, 'th[aria-sort="descending"]') !== false && strpos($css, ':focus-visible') !== false);

    // ------------------------------------------------------------ the markers
    $check('the season calendar grid is left alone', strpos(file_get_contents(RSL_PLUGIN_DIR . 'includes/class-rsl-admin-courts.php'), '<table class="widefat rsl-calendar" data-nosort>') !== false);
    $check('the pay report\'s Total row stays at the bottom', strpos(file_get_contents(RSL_PLUGIN_DIR . 'includes/class-rsl-admin-officials.php'), '<tr class="rsl-off-total" data-sort-pin>') !== false);
    $check('a night\'s games stay under their division headings (a merged heading row, so the script leaves the table alone)', strpos(file_get_contents(RSL_PLUGIN_DIR . 'includes/class-rsl-admin-fixtures.php'), '<tr class="rsl-fx-division"><td colspan="') !== false);
    $pay = file_get_contents(RSL_PLUGIN_DIR . 'includes/class-rsl-admin-payments.php');
    $check('both Team Balances tables sort Balance by the amount (owing below zero), not by the words owes and credit', substr_count($pay, 'data-sort="<?php echo esc_attr(round(floatval($r->balance), 2)); ?>"') === 2);
    $check('the Add court row stays at the bottom of its venue\'s courts', preg_match('/rsl-new-court-[^\n]*\n\s*<tr data-sort-pin>/', str_replace("\r\n", "\n", file_get_contents(RSL_PLUGIN_DIR . 'includes/class-rsl-admin-courts.php'))) === 1);
    $check('a date column keeps sorting as dates beside a word, a date with no year takes the nearest one, and a cell sorts by its control and not its button', strpos($js, 'wordsBesideDates') !== false && strpos($js, 'function nearestYear(') !== false && strpos($js, "tag !== 'BUTTON'") !== false && strpos($js, 'function hasValues(') !== false);
    $check('the arrow has an empty text alternative for screen readers', substr_count($css, '" / "";') === 3);
    $public = '';
    foreach (array('class-rsl-public.php', 'class-rsl-public-fixtures.php', 'class-rsl-portal.php', 'class-rsl-ref-page.php') as $name) {
        $public .= file_get_contents(RSL_PLUGIN_DIR . 'includes/' . $name);
    }
    $check('no public page loads the script or uses its class', strpos($public, 'table-sort') === false && strpos($public, 'RSL_Table_Sort') === false && strpos($public, 'rsl-sortable') === false);
} catch (Throwable $e) {
    $check('no error while testing', false, get_class($e) . ': ' . $e->getMessage() . ' at line ' . $e->getLine());
} finally {
    if ($had_page) { $_GET['page'] = $old_page; } else { unset($_GET['page']); }
    wp_dequeue_script($handle);
    wp_dequeue_style($handle);
}
echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
