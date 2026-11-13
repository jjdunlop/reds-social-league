<?php
/**
 * The early team credit (0.26.0, club decisions 13 Nov 2026): a promo a
 * season can run, in two steps so a team can't take the money and leave.
 *
 *  1. FLAGGED. A team that registers by the season's date and has enough
 *     players on it by that date is flagged for the credit (teams.promo_amount
 *     and promo_at, schema 16, written once). Nobody has to have paid
 *     anything by then.
 *  2. CREDITED. Once a flagged team has played the season's number of games
 *     (3 unless changed), the flagged amount goes on its team balance: one
 *     ledger row of type promo, written only by RSL_Payments::promo_credit()
 *     with the charge key promo:<team id> (UNIQUE).
 *
 * So a team is flagged once and credited once, whatever asks: the hooks here
 * (a player joining, a team approved, a result saved), or the admin's "Apply
 * to teams already registered" button (apply_all()).
 *
 * - Settings are per season (OPTION, autoload off: season => on, by, amount,
 *   players, games; no account id). It does nothing until an admin ticks it
 *   on, on Social League > Team Balances.
 * - The rule for the flag (state_for(), pure): the team is active, it
 *   registered on or before the date (when its captain applied, else when it
 *   was made), and enough of its current players joined on or before the
 *   date. Players who join later don't count; a team that reaches the number
 *   late has missed it.
 * - A game counts as played once it has a result that isn't a forfeit, on a
 *   published night (games_played()).
 * - A flag stays: a player leaving, the promo being switched off or its
 *   numbers changing takes nothing back, and the amount credited is the
 *   amount the team was flagged for. A credit stays too (an admin can adjust
 *   a balance by hand).
 *
 * Data only. What players read comes from the *_line() helpers (plain text,
 * escaped where printed): the team form, a waiting application and the team
 * page. No email is sent about it. Neither column names an account: nothing
 * for RSL_Merge.
 */

if (!defined('ABSPATH')) {
    exit;
}

class RSL_Promo {

    const OPTION = 'rsl_promo_settings';
    /** The ledger charge key is KEY_PREFIX . team id: one credit a team, ever. */
    const KEY_PREFIX = 'promo:';
    const MAX_AMOUNT = 1000;
    const MAX_PLAYERS = 20;
    const MAX_GAMES = 20;
    const DEFAULT_PLAYERS = 6;
    const DEFAULT_GAMES = 3;

    /** The hooks, added once per request (from rsl_init()). */
    public static function register_hooks() {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        // After the league's own handlers: the roster row is written before either fires.
        add_action('rsl_member_added', array(__CLASS__, 'on_change'), 20, 1);
        add_action('rsl_team_activated', array(__CLASS__, 'on_change'), 20, 1);
        // A result saved, changed or cleared, a night published: a flagged team may have its games now.
        add_action('rsl_results_changed', array(__CLASS__, 'on_results'), 20, 1);
    }

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    private static function all() {
        $all = get_option(self::OPTION, array());
        return is_array($all) ? $all : array();
    }

    /** A real date written YYYY-MM-DD. */
    public static function valid_date($date) {
        return is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $date, $m) === 1 && checkdate(intval($m[2]), intval($m[3]), intval($m[1]));
    }

    /**
     * A season's promo: on (only with a date and an amount), by (YYYY-MM-DD,
     * '' when none), amount (dollars), players (on the team by the date) and
     * games (played before the credit lands; 0 = as soon as it's flagged).
     * With nothing saved: off, no date, one game fee, DEFAULT_PLAYERS and
     * DEFAULT_GAMES, as the form's starting values.
     */
    public static function settings($season) {
        $all = self::all();
        $s = isset($all[$season]) && is_array($all[$season]) ? $all[$season] : array();
        $by = isset($s['by']) && self::valid_date($s['by']) ? (string) $s['by'] : '';
        $amount = isset($s['amount']) ? round(max(0, min(self::MAX_AMOUNT, (float) $s['amount'])), 2) : round((float) RSL_Payments::settings()['game_fee'], 2);
        $players = isset($s['players']) ? max(1, min(self::MAX_PLAYERS, intval($s['players']))) : self::DEFAULT_PLAYERS;
        $games = isset($s['games']) ? max(0, min(self::MAX_GAMES, intval($s['games']))) : self::DEFAULT_GAMES;
        return array('on' => !empty($s['on']) && $by !== '' && $amount >= 0.01, 'by' => $by, 'amount' => $amount, 'players' => $players, 'games' => $games);
    }

    /**
     * Save a season's promo. Refused with a sentence, nothing written, for a
     * season that isn't one, a date that isn't real, an amount, a player
     * count or a game count out of range, or switching it on with no date or
     * no amount. Returns the settings as saved, or WP_Error.
     */
    public static function save($season, $args) {
        if (!RSL_Seasons::is_valid($season)) {
            return new WP_Error('rsl_promo', 'Pick a valid season.');
        }
        $args = is_array($args) ? $args : array();
        $text = function ($key) use ($args) {
            return isset($args[$key]) && is_scalar($args[$key]) ? trim((string) $args[$key]) : '';
        };
        $on = !empty($args['on']);
        $by = $text('by');
        $amount = $text('amount');
        $players = $text('players');
        $games = $text('games');
        if ($by !== '' && !self::valid_date($by)) {
            return new WP_Error('rsl_promo', 'Enter the date as a real date.');
        }
        if (!is_numeric($amount) || (float) $amount < 0 || (float) $amount > self::MAX_AMOUNT) {
            return new WP_Error('rsl_promo', 'The credit is an amount from $0 to $' . number_format(self::MAX_AMOUNT) . '.');
        }
        if (!preg_match('/^\d{1,3}\z/', $players) || intval($players) < 1 || intval($players) > self::MAX_PLAYERS) {
            return new WP_Error('rsl_promo', 'Players needed is a whole number from 1 to ' . self::MAX_PLAYERS . '.');
        }
        if (!preg_match('/^\d{1,3}\z/', $games) || intval($games) > self::MAX_GAMES) {
            return new WP_Error('rsl_promo', 'Games played is a whole number from 0 to ' . self::MAX_GAMES . '.');
        }
        if ($on && $by === '') {
            return new WP_Error('rsl_promo', 'Enter the date before switching it on.');
        }
        if ($on && (float) $amount < 0.01) {
            return new WP_Error('rsl_promo', 'Enter the credit before switching it on.');
        }
        $all = self::all();
        $all[$season] = array('on' => $on ? 1 : 0, 'by' => $by, 'amount' => round((float) $amount, 2), 'players' => intval($players), 'games' => intval($games));
        update_option(self::OPTION, $all, false);
        return self::settings($season);
    }

    // ------------------------------------------------------------------
    // The rule
    // ------------------------------------------------------------------

    /** The day a team registered: when its captain applied, else when it was made (Add a team, placement). YYYY-MM-DD, '' when unknown. */
    public static function registered_on($team) {
        $at = !empty($team->applied_at) ? (string) $team->applied_at : (!empty($team->created_at) ? (string) $team->created_at : '');
        $day = substr($at, 0, 10);
        return self::valid_date($day) ? $day : '';
    }

    /** How many of a team's current players joined on or before a date. */
    public static function players_by($team_id, $by) {
        global $wpdb;
        if (!self::valid_date($by)) {
            return 0;
        }
        return intval($wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . RSL_Database::table('team_members') . " WHERE team_id = %d AND left_at IS NULL AND joined_at <= %s",
            intval($team_id), $by
        )));
    }

    /** Games a team has played: a result that isn't a forfeit, on a published night (a double-header is two). */
    public static function games_played($team_id) {
        global $wpdb;
        return intval($wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . RSL_Database::table('games') . " g JOIN " . RSL_Database::table('nights') . " n ON n.id = g.night_id
             WHERE (g.home_team_id = %d OR g.away_team_id = %d) AND g.status = 'played' AND n.published_at IS NOT NULL",
            intval($team_id), intval($team_id)
        )));
    }

    /** The amount a team is flagged for, or null when it isn't flagged (or the schema upgrade is still to finish). */
    public static function flagged_amount($team) {
        if (!RSL_Database::schema_current() || !is_object($team) || !isset($team->promo_amount) || $team->promo_amount === null) {
            return null;
        }
        return round((float) $team->promo_amount, 2);
    }

    /** The team's credit row (id, amount, note, created_at), or null when it has none. */
    public static function credit_row($team_id) {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id, amount, note, created_at FROM " . RSL_Database::table('ledger') . " WHERE charge_key = %s",
            self::KEY_PREFIX . intval($team_id)
        ));
        return $row ? $row : null;
    }

    /**
     * Where a team stands (pure): credited (it has the credit), flagged (it
     * is flagged and the credit waits for its games), off (no promo on for
     * its season), late (registered after the date), out (declined or
     * withdrawn), pending (waiting for approval, the date not passed), earned
     * (every condition met: to be flagged), open (short of players, the date
     * not passed) or missed. A flag or a credit counts whatever the settings
     * say now. $s: settings(); $today and the dates are YYYY-MM-DD, compared
     * as text.
     */
    public static function state_for($s, $status, $registered, $have, $flagged, $credited, $today) {
        if ($credited) {
            return 'credited';
        }
        if ($flagged) {
            return 'flagged';
        }
        if (empty($s['on'])) {
            return 'off';
        }
        if ($registered === '' || $registered > $s['by']) {
            return 'late';
        }
        if ($status === 'pending') {
            return $today <= $s['by'] ? 'pending' : 'missed';
        }
        if ($status !== 'active') {
            return 'out';
        }
        if ($have >= $s['players']) {
            return 'earned';
        }
        return $today <= $s['by'] ? 'open' : 'missed';
    }

    /**
     * A team against its season's promo: state, have (players by the date),
     * need, by, amount (the flagged amount once flagged, else the season's),
     * games (needed), played, registered, credit (the row or null).
     */
    public static function check($team) {
        $s = self::settings($team->season);
        $credit = self::credit_row($team->id);
        $promised = self::flagged_amount($team);
        $have = $s['by'] !== '' ? self::players_by($team->id, $s['by']) : 0;
        $registered = self::registered_on($team);
        return array(
            'state' => self::state_for($s, (string) $team->status, $registered, $have, $promised !== null, (bool) $credit, current_time('Y-m-d')),
            'have' => $have, 'need' => $s['players'], 'by' => $s['by'], 'amount' => $promised !== null ? $promised : $s['amount'],
            'games' => $s['games'], 'played' => ($promised !== null && !$credit) ? self::games_played($team->id) : 0,
            'registered' => $registered, 'credit' => $credit,
        );
    }

    // ------------------------------------------------------------------
    // Flagging and crediting
    // ------------------------------------------------------------------

    /** Flag a team for an amount: written only while it has no flag. True when this call flagged it. */
    private static function flag($team_id, $amount) {
        global $wpdb;
        if (!RSL_Database::schema_current()) {
            return false;
        }
        return (bool) $wpdb->query($wpdb->prepare(
            "UPDATE " . RSL_Database::table('teams') . " SET promo_amount = %f, promo_at = %s WHERE id = %d AND promo_amount IS NULL",
            round((float) $amount, 2), current_time('mysql'), intval($team_id)
        ));
    }

    /**
     * Move a team on as far as it has earned: flag it when it meets the
     * rule, then credit it when it is flagged and has played its games.
     * Returns check()'s array with the state credited_now when this call
     * wrote the credit, flagged_now when it flagged the team (and the credit
     * still waits), error (with 'error') when the ledger refused, gone for
     * no such team, else where the team stands. Safe to call any number of
     * times: the flag is written once and the credit once.
     */
    public static function apply($team_id, $actor = 0) {
        $team = RSL_Teams::get(intval($team_id));
        if (!$team) {
            return array('state' => 'gone', 'have' => 0, 'need' => 0, 'by' => '', 'amount' => 0.0, 'games' => 0, 'played' => 0, 'registered' => '', 'credit' => null);
        }
        $c = self::check($team);
        $flagged_now = false;
        if ($c['state'] === 'earned') {
            $flagged_now = self::flag($team->id, $c['amount']);
            $team = RSL_Teams::get($team->id); // as stored now: flagged by this call or by another request
            $c = $team ? self::check($team) : $c;
        }
        if ($c['state'] === 'flagged' && $c['played'] >= $c['games']) {
            $note = 'Early team credit' . ($c['games'] > 0 ? ', after ' . self::games_words($c['games']) . ' played' : '');
            $id = RSL_Payments::promo_credit($team->id, $c['amount'], $note, $actor);
            if (is_wp_error($id)) {
                $c['state'] = 'error';
                $c['error'] = $id->get_error_message();
                return $c;
            }
            $c['credit'] = self::credit_row($team->id);
            $c['state'] = $id ? 'credited_now' : 'credited';
            return $c;
        }
        if ($flagged_now && $c['state'] === 'flagged') {
            $c['state'] = 'flagged_now';
        }
        return $c;
    }

    /**
     * The admin's "Apply to teams already registered": every active team of
     * the season is moved on as far as it has earned. Returns flagged and
     * credited (the names this call flagged and credited; a team it did both
     * to is in credited), had (how many were flagged or credited already),
     * waiting (how many haven't earned the flag) and errors (names).
     */
    public static function apply_all($season, $actor = 0) {
        $out = array('flagged' => array(), 'credited' => array(), 'had' => 0, 'waiting' => 0, 'errors' => array());
        foreach (RSL_Teams::list_for_season($season) as $team) {
            $r = self::apply($team->id, $actor);
            if ($r['state'] === 'credited_now') {
                $out['credited'][] = $team->name;
            } elseif ($r['state'] === 'flagged_now') {
                $out['flagged'][] = $team->name;
            } elseif ($r['state'] === 'flagged' || $r['state'] === 'credited') {
                $out['had']++;
            } elseif ($r['state'] === 'error') {
                $out['errors'][] = $team->name;
            } else {
                $out['waiting']++;
            }
        }
        return $out;
    }

    /** The season's flagged teams that have no credit yet (ids). */
    public static function waiting_for_games($season) {
        global $wpdb;
        if (!RSL_Database::schema_current()) {
            return array();
        }
        return array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT t.id FROM " . RSL_Database::table('teams') . " t
             LEFT JOIN " . RSL_Database::table('ledger') . " l ON l.charge_key = CONCAT(%s, t.id)
             WHERE t.season = %s AND t.promo_amount IS NOT NULL AND l.id IS NULL ORDER BY t.id",
            self::KEY_PREFIX, (string) $season
        )));
    }

    /** rsl_member_added / rsl_team_activated: flag the team if that made it meet the rule. A join or an approval never fails for it. */
    public static function on_change($team_id) {
        try {
            self::apply(intval($team_id));
        } catch (Throwable $e) {
            // It can be applied later from Team Balances.
        }
    }

    /** rsl_results_changed: credit each flagged team of the season that now has its games. One query when none is waiting. */
    public static function on_results($season) {
        try {
            foreach (self::waiting_for_games($season) as $team_id) {
                self::apply($team_id);
            }
        } catch (Throwable $e) {
            // Saving a result never fails for it; Team Balances can apply it later.
        }
    }

    // ------------------------------------------------------------------
    // Words (plain text: escape where printed)
    // ------------------------------------------------------------------

    public static function players_words($n) {
        return intval($n) . ' player' . (intval($n) === 1 ? '' : 's');
    }

    public static function games_words($n) {
        return intval($n) . ' game' . (intval($n) === 1 ? '' : 's');
    }

    /** 24 December, with the year when asked or when it isn't this year. */
    public static function date_words($by, $with_year = false) {
        $ts = strtotime($by . ' 12:00:00');
        return date_i18n(($with_year || date('Y', $ts) !== current_time('Y')) ? 'j F Y' : 'j F', $ts);
    }

    /** "$75 goes on your team balance once the team has played 3 games" (no games part when none are needed). */
    public static function lands_words($amount, $games) {
        return RSL_Payments::money($amount) . ' goes on your team balance' . (intval($games) > 0 ? ' once the team has played ' . self::games_words($games) : '');
    }

    /** Is a season's promo on and its date today or later? */
    public static function open($season) {
        $s = self::settings($season);
        return $s['on'] && current_time('Y-m-d') <= $s['by'];
    }

    /**
     * The team form's lines: one for each season offered whose promo is open.
     * $choices: season key => label, as the form's season picker has them;
     * the season is named only when the form offers more than one.
     */
    public static function form_lines($choices) {
        $choices = is_array($choices) ? $choices : array();
        $lines = array();
        foreach ($choices as $season => $label) {
            if (!self::open($season)) {
                continue;
            }
            $s = self::settings($season);
            $lines[] = 'Early team credit' . (count($choices) > 1 ? ' for the ' . RSL_Seasons::label($season) : '') . ': enter your team and have '
                . self::players_words($s['players']) . ' on it by ' . self::date_words($s['by']) . '. ' . self::lands_words($s['amount'], $s['games']) . '.';
        }
        return $lines;
    }

    /** A waiting application's line: '' unless it can still earn the credit once approved. */
    public static function pending_line($team) {
        $c = self::check($team);
        if ($c['state'] !== 'pending') {
            return '';
        }
        return 'Early team credit: once your team is approved, have ' . self::players_words($c['need']) . ' on it by ' . self::date_words($c['by'])
            . '. ' . self::lands_words($c['amount'], $c['games']) . '.';
    }

    /**
     * The team page's line: while the team can still earn it, how many
     * players it has of how many and by when; once flagged, what it is
     * waiting for. '' otherwise (credited: the balance's history shows it).
     */
    public static function team_line($team) {
        $c = self::check($team);
        if ($c['state'] === 'open') {
            return 'Early team credit: ' . $c['have'] . ' of ' . self::players_words($c['need']) . ' so far. Reach ' . $c['need'] . ' by ' . self::date_words($c['by'])
                . '. ' . self::lands_words($c['amount'], $c['games']) . '.';
        }
        if ($c['state'] === 'flagged') {
            return 'Early team credit earned: ' . self::lands_words($c['amount'], $c['games']) . ' (' . $c['played'] . ' played so far).';
        }
        return '';
    }

    /** The Team Balances table's words for a team's state (admin only). */
    public static function admin_words($c) {
        switch ($c['state']) {
            case 'credited':
            case 'credited_now':
                return 'Credited ' . RSL_Payments::money($c['credit'] ? (float) $c['credit']->amount : $c['amount'])
                    . ($c['credit'] ? ' on ' . date_i18n('j M Y', strtotime($c['credit']->created_at)) : '');
            case 'flagged':
            case 'flagged_now':
                return 'Flagged for ' . RSL_Payments::money($c['amount']) . ': ' . $c['played'] . ' of ' . self::games_words($c['games']) . ' played';
            case 'earned':
                return 'Meets the rule, not flagged yet';
            case 'open':
                return $c['have'] . ' of ' . self::players_words($c['need']) . ' so far';
            case 'missed':
                return 'Missed: ' . $c['have'] . ' of ' . self::players_words($c['need']) . ' by the date';
            case 'late':
                return 'Registered after the date';
            case 'pending':
                return 'Waiting for approval';
            default:
                return '—';
        }
    }
}
