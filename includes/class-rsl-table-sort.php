<?php
/**
 * Sortable tables (0.25.0, club request 12 Nov 2026): every list table on a
 * Social League admin screen sorts by a click on a column heading. The same
 * approach as the Club Manager's (its 1.94.0), copied rather than shared, so
 * neither plugin needs the other.
 *
 * One script and one small stylesheet (assets/table-sort.js, table-sort.css),
 * loaded only on the Social League admin screens (applies(): every one of
 * their page slugs starts rsl-). The script takes every plain list table by
 * itself, so a new table needs nothing; a screen only marks the exceptions:
 *
 *  - data-nosort on a table, or on anything around it: never sorted (the
 *    season calendar grid);
 *  - data-nosort on a heading: that column gets no button;
 *  - data-sort="..." on a cell: the value to sort by, in place of its text
 *    (a team's balance, whose text reads "owes $150.00");
 *  - data-sort-child on a row: it belongs to the row above and moves with it;
 *  - data-sort-pin on a row: it keeps its end of the table (the pay report's
 *    Total row, each venue's Add court row).
 *
 * A table with a merged cell in its body (a night's games under their
 * headings, a "nothing yet" row) is left alone. Sorting is in the browser
 * only: it moves the rows already on the page, asks the server nothing and
 * saves nothing, so a reload shows the page's own order again (as does a
 * third click on the same heading). The public pages (the ladder, fixtures,
 * team pages) and the league page are not touched: the ladder's order is the
 * ladder.
 */

if (!defined('ABSPATH')) {
    exit;
}

class RSL_Table_Sort {

    /** The script and stylesheet handle. */
    const HANDLE = 'rsl-table-sort';

    /** Every Social League admin page slug starts with this. */
    const PAGE_PREFIX = 'rsl-';

    /** The enqueue hook, added once per request (from rsl_init()). */
    public static function register_hooks() {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
    }

    /** Is this admin page slug one of the Social League's? The current request's page when null. */
    public static function applies($page = null) {
        if ($page === null) {
            $page = isset($_GET['page']) ? wp_unslash($_GET['page']) : '';
        }
        return is_string($page) && strpos($page, self::PAGE_PREFIX) === 0;
    }

    /** admin_enqueue_scripts: the script (in the footer, after the tables) and its stylesheet, on Social League screens only. */
    public static function enqueue() {
        if (!self::applies()) {
            return;
        }
        wp_enqueue_style(self::HANDLE, RSL_PLUGIN_URL . 'assets/table-sort.css', array(), RSL_VERSION);
        wp_enqueue_script(self::HANDLE, RSL_PLUGIN_URL . 'assets/table-sort.js', array(), RSL_VERSION, true);
    }
}
