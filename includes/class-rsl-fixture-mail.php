<?php
/**
 * The fixtures emails (0.24.0, club decisions 8 Nov 2026). When a night's fixtures are
 * published, every current player on every active team in the season gets ONE email about
 * their own team's night (the captain the captain's copy), 15 minutes after Publish; after
 * that only teams whose games changed hear again. Plus the can't-make-it emails to both
 * teams, a night taken down for an hour, a night called off (made a bye) or removed, late
 * joiners and teams made after the draw, and the ref jobs email to every approved referee
 * and supervisor. Data only: no screen.
 *
 * Nothing is built or queued in the request that changes the fixtures. The data classes fire
 * actions after their writes (rsl_night_changed, rsl_night_deleted, rsl_team_activated, and
 * the existing rsl_member_added); the handlers here only write the asks option (ASK_OPTION:
 * night id => when its next run is due) and schedule the WP-cron event HOOK for the night. A
 * run (run(), one at a time per site under a database lock) reads the database as it is,
 * decides for each team whether anything changed since its last version (a fingerprint of its
 * games), records new versions in the night's state option (STATE_PREFIX . id), and queues one
 * email per person through RSL_Mail (dedupe fx:{night}:{team}:{version}:{user}, so a run is
 * safe to repeat or resume). The wording comes from RSL_Mail_Texts (editable on Social League >
 * Emails). Every team's version belongs to one switch by its kind; a switch that is off makes
 * the version quiet (recorded, never sent), so switching back on never sends a backlog.
 *
 * Two clocks, never mixed: night and game times are the site's local time written as a
 * timestamp (current_time('timestamp'), date_i18n()), as RSL_Requests::request() judges late;
 * the asks' times (due, not_before, pulled_since, touched) are real time() seconds, WP-cron's
 * clock (wp_date()). Where one is compared with the other the offset is
 * current_time('timestamp') - time().
 *
 * The asks and state options hold night and team ids, team and venue names: no account id
 * (nothing for RSL_Merge). The pure helpers (fingerprint() ... or_words()) need no WordPress:
 * dev/tests/test-fixture-mail.php runs them standalone.
 */

if (!defined('ABSPATH')) {
    exit;
}

class RSL_Fixture_Mail {

    const HOOK = 'rsl_fixture_mail';
    const ASK_OPTION = 'rsl_fixture_mail_asks';
    const STATE_PREFIX = 'rsl_fixture_mail_';
    const HOLD_OPTION = 'rsl_fixture_mail_hold_until';
    const LOCK_PREFIX = 'rsl_fxmail_';
    const DELAY = 900;          // Publish to the first run
    const PULLED_DELAY = 3600;  // a night still down this long after Unpublish: the readers already emailed are told
    const CANT_DELAY = 300;     // the can't-make-it take-back window
    const CANT_DELAY_SOON = 60; // ...when the night starts within SOON_HOURS
    const SOON_HOURS = 6;
    const CHANGE_DELAY = 300;
    const JOIN_DELAY = 120;
    const RESUME_DELAY = 30;
    const RUN_SECONDS = 20;     // a run's own budget (filter rsl_fixture_mail_seconds, for the tests)
    const KEEP_DAYS = 2;

    /** Bases whose first email the weekly opt-out stops. */
    const WEEKLY = array('game', 'double', 'sit', 'week_off', 'late', 'no_games');
    /** Emails that change what a team was told: sent ahead of the weekly emails. */
    const URGENT = array('fx_changed', 'fx_redoing', 'fx_back_same', 'fx_off', 'cm_game_off', 'cm_pulled_out', 'cm_back_on', 'cm_out');
    /** Emails that carry the reader's own rego line. */
    const REGO_KEYS = array('fx_game', 'fx_double', 'fx_sit', 'fx_week_off', 'fx_owing', 'fx_late', 'fx_no_games');
    /** Emails whose captain's copy carries the captain's lines. */
    const CAPTAIN_KEYS = array('fx_game', 'fx_double', 'fx_sit', 'fx_week_off', 'fx_owing', 'fx_late', 'fx_no_games', 'fx_changed', 'cm_out');
    /** Emails with the weekly email's opt-out line (a player's copy). */
    const OPT_OUT_KEYS = array('fx_game', 'fx_double', 'fx_sit', 'fx_week_off', 'fx_late', 'fx_no_games');
    /** Emails with the money line. */
    const MONEY_KEYS = array('fx_game', 'fx_double', 'fx_sit', 'fx_week_off', 'fx_late', 'fx_no_games', 'cm_out', 'fx_changed');

    private static $hooked = false;
    private static $busy = false;
    private static $catching = false;
    /** A night removed in this request had teams that were emailed (deleted_words()). */
    private static $deleted_told = false;

    public static function register_hooks() {
        if (self::$hooked) {
            return;
        }
        self::$hooked = true;
        add_action(self::HOOK, array(__CLASS__, 'run'), 10, 1);
        add_action('rsl_night_changed', array(__CLASS__, 'on_night_changed'), 10, 2);
        add_action('rsl_night_deleted', array(__CLASS__, 'on_night_deleted'), 10, 1);
        add_action('rsl_member_added', array(__CLASS__, 'on_member_added'), 10, 3);
        add_action('rsl_team_activated', array(__CLASS__, 'on_team_activated'), 10, 1);
        add_action('rsl_hourly', array(__CLASS__, 'hourly'));
    }

    // ------------------------------------------------------------------
    // Pure helpers (no WordPress)
    // ------------------------------------------------------------------

    /** A game's identity apart from its off flag: start, court, venue, opponent. */
    public static function game_key($g) {
        return (string) $g['start'] . '|' . intval($g['court_id']) . '|' . intval($g['venue_id']) . '|' . intval($g['opp']);
    }

    /**
     * The fixtures state a team was emailed: the night type, its games (start, court, venue,
     * opponent id, off flag; any order) and, with no game, its base kind. Opponent ids, not names
     * (a rename sends nothing); no money, clearance, round label or published flag.
     */
    public static function fingerprint($type, $games, $base) {
        $list = array();
        foreach ((array) $games as $g) {
            $list[] = array((string) $g['start'], intval($g['court_id']), intval($g['venue_id']), intval($g['opp']), (string) $g['off']);
        }
        sort($list);
        return md5(json_encode(array((string) $type, $list, $list ? '' : (string) $base)));
    }

    /**
     * A team's base kind for a night, first match wins: its games (all off its own can't-make-it:
     * pulled_out; any off the other team's: game_off; else game or double); no game on a finals
     * night: none; no game and a live can't-make-it: out; a week off; owing; joined after the
     * draw (late); no game in its division (no_games); else sit. $f: finals, cant, week_off,
     * unpaid (bools), late ('' or 'night' / 'draw'), no_games.
     */
    public static function base_kind($games, $f) {
        $f = array_merge(array('finals' => false, 'cant' => false, 'week_off' => false, 'unpaid' => false, 'late' => '', 'no_games' => false), (array) $f);
        $games = (array) $games;
        if ($games) {
            $mine = 0;
            $theirs = 0;
            foreach ($games as $g) {
                if ($g['off'] === 'mine') {
                    $mine++;
                } elseif ($g['off'] === 'theirs') {
                    $theirs++;
                }
            }
            if ($mine === count($games)) {
                return 'pulled_out';
            }
            if ($theirs > 0) {
                return 'game_off';
            }
            return count($games) === 1 ? 'game' : 'double';
        }
        if ($f['finals']) {
            return 'none';
        }
        if ($f['cant']) {
            return 'out';
        }
        if ($f['week_off']) {
            return 'week_off';
        }
        if ($f['unpaid']) {
            return 'owing';
        }
        if ((string) $f['late'] !== '') {
            return 'late';
        }
        if ($f['no_games']) {
            return 'no_games';
        }
        return 'sit';
    }

    /**
     * What to send a team now: null, or array(kind, lead, back, moved). $prev: its state entry
     * (or null); $now: its snapshot (games, base, fp). kind: first, changed (lead changed | back),
     * back_same, game_off, pulled_out, back_on (back them | us). moved: the keys of the games whose
     * off flag went that way (game_off: to theirs; pulled_out: to mine; back_on: back on).
     */
    public static function decide($prev, $now) {
        $d = array('kind' => '', 'lead' => '', 'back' => '', 'moved' => array());
        if (!$prev) {
            return $now['base'] === 'none' ? null : array_merge($d, array('kind' => 'first'));
        }
        $told = isset($prev['told']) ? $prev['told'] : 'v';
        if ($told === 'off') {
            return $now['base'] === 'none' ? null : array_merge($d, array('kind' => 'changed', 'lead' => 'back'));
        }
        if ($told === 'redoing') {
            return (string) $prev['fp'] === (string) $now['fp'] ? array_merge($d, array('kind' => 'back_same'))
                : array_merge($d, array('kind' => 'changed', 'lead' => 'changed'));
        }
        if ((string) $prev['fp'] === (string) $now['fp']) {
            return null;
        }
        $old = array();
        foreach ((array) $prev['games'] as $g) {
            $old[self::game_key($g)] = (string) $g['off'];
        }
        $new = array();
        foreach ((array) $now['games'] as $g) {
            $new[self::game_key($g)] = (string) $g['off'];
        }
        $same = $old && count($old) === count($new) && !array_diff_key($old, $new) && !array_diff_key($new, $old);
        if ($same) {
            $from_on = false;
            $to_on = false;
            $to = array('theirs' => array(), 'mine' => array(), '' => array());
            $first_old = null;
            foreach ($new as $k => $is) {
                $was = $old[$k];
                if ($was === $is) {
                    continue;
                }
                if ($was === '') {
                    $from_on = true;
                }
                if ($is === '') {
                    $to_on = true;
                    if ($first_old === null) {
                        $first_old = $was;
                    }
                }
                $to[$is][] = $k;
            }
            if ($from_on || $to_on || $to['theirs'] || $to['mine']) {
                if ($from_on && $to_on) {
                    return array_merge($d, array('kind' => 'changed', 'lead' => 'changed'));
                }
                if ($to['theirs']) {
                    return array_merge($d, array('kind' => 'game_off', 'moved' => $to['theirs']));
                }
                if ($to['mine']) {
                    return array_merge($d, array('kind' => 'pulled_out', 'moved' => $to['mine']));
                }
                return array_merge($d, array('kind' => 'back_on', 'back' => $first_old === 'mine' ? 'us' : 'them', 'moved' => $to['']));
            }
        }
        return array_merge($d, array('kind' => 'changed', 'lead' => 'changed'));
    }

    /** The email a base kind's first email is ('' for none, and for a weekly kind when $opted_out). */
    public static function first_key($base, $opted_out = false) {
        $keys = array('game' => 'fx_game', 'double' => 'fx_double', 'sit' => 'fx_sit', 'week_off' => 'fx_week_off', 'owing' => 'fx_owing',
            'late' => 'fx_late', 'no_games' => 'fx_no_games', 'game_off' => 'cm_game_off', 'pulled_out' => 'cm_pulled_out', 'out' => 'cm_out');
        if (!isset($keys[$base]) || ($opted_out && in_array($base, self::WEEKLY, true))) {
            return '';
        }
        return $keys[$base];
    }

    /**
     * The ONE rule for who gets which wording of a version: an email key, or '' (nothing).
     * $had_earlier: the reader has a SENT row for an earlier version of this team's night;
     * $opted_out: a player (never the captain) with the weekly email off; $team_emailed: someone
     * on the team has a sent row for an earlier version. Weekly first emails can be turned off;
     * changes, call-offs, owing and the can't-make-it emails can't (club decision 2), and an
     * opted-out reader is never told about an email they never got.
     */
    public static function wording_for($kind, $base, $had_earlier, $opted_out, $team_emailed) {
        $optedin_told = $opted_out && $team_emailed;
        switch ($kind) {
            case 'game_off':
                return 'cm_game_off';
            case 'pulled_out':
                return 'cm_pulled_out';
            case 'changed':
                return $had_earlier || $optedin_told ? 'fx_changed' : self::first_key($base, $opted_out);
            case 'back_same':
                return $had_earlier ? 'fx_back_same' : self::first_key($base, $opted_out);
            case 'back_on':
                return $had_earlier || $optedin_told ? 'cm_back_on' : self::first_key($base, $opted_out);
            case 'redoing':
                return $had_earlier ? 'fx_redoing' : '';
            case 'off':
                return $had_earlier || $optedin_told ? 'fx_off' : '';
            default:
                return self::first_key($base, $opted_out);
        }
    }

    /** The switch a version belongs to, from its kind (first: by its base). */
    public static function switch_for($kind, $base) {
        if (in_array($kind, array('game_off', 'pulled_out', 'back_on'), true)) {
            return 'cant_make';
        }
        if ($kind === 'first' && in_array($base, array('game_off', 'pulled_out', 'out'), true)) {
            return 'cant_make';
        }
        return 'fixtures';
    }

    /** The cut-off line: '' without a game on; the finals lines; passed once the email is made after the cut-off. */
    public static function cutoff_choice($now_ts, $until, $type, $is_captain, $has_game_on) {
        if (!$has_game_on) {
            return '';
        }
        $who = $is_captain ? 'captain' : 'player';
        if ($type === 'finals') {
            return 'cutoff_finals_' . $who;
        }
        if ($until !== null && $now_ts > $until) {
            return 'cutoff_passed_' . $who;
        }
        return 'cutoff_' . $who;
    }

    /** The money line: '' at 0 or in credit; money_over when over the limit with a draw still to come; else money_owing. */
    public static function money_choice($balance, $max_owing, $has_next) {
        $owing = -1 * (float) $balance;
        if ($owing < 0.005) {
            return '';
        }
        return $owing > (float) $max_owing + 0.001 && $has_next ? 'money_over' : 'money_owing';
    }

    /** The left-out-for-owing line. */
    public static function owing_choice($owing, $max_owing, $has_next) {
        if ($has_next) {
            return (float) $owing > (float) $max_owing + 0.001 ? 'owing_pay' : 'owing_paid';
        }
        return (float) $owing >= 0.005 ? 'owing_last' : '';
    }

    /** What to pay to be within the limit: owing − limit rounded up to the cent, at least a cent when over it; 0 when not over. */
    public static function pay_needed($owing, $max_owing) {
        if ((float) $owing <= (float) $max_owing + 0.001) {
            return 0.0;
        }
        return max(0.01, ceil(round(((float) $owing - (float) $max_owing) * 100, 2)) / 100);
    }

    /**
     * The next draw (never assumes one night a week): the earliest regular night by date, other
     * than this one, not published, dated today or later. array(night_id, date, draw_date: its date
     * − 6 days while that is today or later, else ''), or null. $nights: rows (objects or arrays)
     * with id, night_date, type, published_at.
     */
    public static function next_draw($nights, $night_id, $today) {
        $best = null;
        foreach ((array) $nights as $n) {
            $n = (object) $n;
            if (intval($n->id) === intval($night_id) || $n->type !== 'regular' || !empty($n->published_at) || (string) $n->night_date < (string) $today) {
                continue;
            }
            if ($best === null || (string) $n->night_date < (string) $best->night_date) {
                $best = $n;
            }
        }
        if (!$best) {
            return null;
        }
        $draw = date('Y-m-d', strtotime($best->night_date . ' -6 days'));
        return array('night_id' => intval($best->id), 'date' => (string) $best->night_date, 'draw_date' => $draw >= (string) $today ? $draw : '');
    }

    /** The {now} line for a base kind. */
    public static function now_choice($base, $games) {
        $n = count((array) $games);
        switch ($base) {
            case 'pulled_out':
                return 'say_pulled';
            case 'game_off':
                return $n > 1 ? 'say_games' : 'say_game_off';
            case 'double':
                return 'say_games';
            case 'game':
                return 'say_game';
            case 'out':
                return 'say_out';
            case 'week_off':
                return 'say_week_off';
            case 'owing':
                return 'say_owing';
            case 'late':
                return 'say_late';
            case 'no_games':
                return 'say_no_games';
            case 'sit':
                return 'say_sit';
            default:
                return 'say_none';
        }
    }

    /** How long a run waits after an ask. Night start and now on the local clock. */
    public static function delay_for($what, $night_start_local, $now_local) {
        if ($what === 'cant_make') {
            return $night_start_local !== null && (int) $night_start_local - (int) $now_local < self::SOON_HOURS * 3600
                ? self::CANT_DELAY_SOON : self::CANT_DELAY;
        }
        if ($what === 'published') {
            return self::DELAY;
        }
        if ($what === 'join') {
            return self::JOIN_DELAY;
        }
        return self::CHANGE_DELAY;
    }

    /** Seconds in words, rounded up to whole minutes: a minute, 5 minutes. */
    public static function wait_words($seconds) {
        $m = max(1, (int) ceil(((int) $seconds) / 60));
        return $m === 1 ? 'a minute' : $m . ' minutes';
    }

    /** A, A and B, A, B and C. */
    public static function join_words($list) {
        return self::list_with(array_values((array) $list), ' and ');
    }

    /** A, A or B, A, B or C. */
    public static function or_words($list) {
        return self::list_with(array_values((array) $list), ' or ');
    }

    private static function list_with($items, $last_glue) {
        if (count($items) < 2) {
            return implode('', $items);
        }
        $last = array_pop($items);
        return implode(', ', $items) . $last_glue . $last;
    }

    // ------------------------------------------------------------------
    // Options, locks, the hold
    // ------------------------------------------------------------------

    /** A database lock's name for this site (GET_LOCK names are server-wide: another site on the same database server never shares one). */
    public static function lock_name($what) {
        global $wpdb;
        return self::LOCK_PREFIX . $what . '_' . substr(md5((defined('DB_NAME') ? DB_NAME : '') . '|' . $wpdb->prefix), 0, 16);
    }

    /** An option as stored now: the request's cache dropped first, and taken off a cached notoptions list. */
    private static function stored($option, $default) {
        wp_cache_delete($option, 'options');
        $not = wp_cache_get('notoptions', 'options');
        if (is_array($not) && isset($not[$option])) {
            unset($not[$option]);
            wp_cache_set('notoptions', $not, 'options');
        }
        return get_option($option, $default);
    }

    private static function entry($e) {
        return array_merge(array('due' => 0, 'not_before' => 0, 'pulled_since' => 0, 'swept' => 0, 'swept_rows' => 0, 'closed' => false,
            'gone' => false, 'jobs_wait' => false, 'jobs_redo' => false, 'cant_until' => 0, 'season' => '', 'date' => '', 'touched' => 0), is_array($e) ? $e : array());
    }

    /** The asks, as stored now: night id => entry. */
    public static function asks() {
        $a = self::stored(self::ASK_OPTION, array());
        $out = array();
        foreach (is_array($a) ? $a : array() as $id => $e) {
            $out[intval($id)] = self::entry($e);
        }
        return $out;
    }

    /** One night's asks entry, or null. */
    public static function ask($night_id) {
        $a = self::asks();
        return isset($a[intval($night_id)]) ? $a[intval($night_id)] : null;
    }

    /**
     * Change one asks entry under the short ask lock (one read, one write): $fn gets the entry (or
     * null when there is none) and returns the new entry, or null for none. Returns the entry after.
     */
    private static function ask_update($night_id, $fn) {
        global $wpdb;
        $night_id = intval($night_id);
        $lock = self::lock_name('ask');
        $got = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) === '1';
        try {
            $all = self::stored(self::ASK_OPTION, array());
            $all = is_array($all) ? $all : array();
            $before = isset($all[$night_id]) ? self::entry($all[$night_id]) : null;
            $after = $fn($before);
            if ($after === null) {
                unset($all[$night_id]);
            } else {
                $after = self::entry($after);
                $all[$night_id] = $after;
            }
            if ($after !== $before) {
                update_option(self::ASK_OPTION, $all, false);
            }
            return $after;
        } finally {
            if ($got) {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
    }

    /** The night's state (written only by runs, under the run lock), as stored now; null when none. */
    public static function state($night_id) {
        $s = self::stored(self::STATE_PREFIX . intval($night_id), null);
        return is_array($s) ? $s : null;
    }

    private static function save_state($night_id, $state) {
        update_option(self::STATE_PREFIX . intval($night_id), $state, false);
    }

    /** Forget a night: its asks entry, its state and its event. */
    private static function forget($night_id) {
        self::ask_update($night_id, function () { return null; });
        delete_option(self::STATE_PREFIX . intval($night_id));
        wp_clear_scheduled_hook(self::HOOK, array(intval($night_id)));
    }

    /** The night's run at $at (0: none). Cleared first, as WordPress refuses an identical event within 10 minutes. None while held. */
    public static function schedule($night_id, $at) {
        $night_id = intval($night_id);
        wp_clear_scheduled_hook(self::HOOK, array($night_id));
        if ((int) $at > 0 && !self::held()) {
            wp_schedule_single_event(max(time(), (int) $at), self::HOOK, array($night_id));
        }
    }

    /** The test hold (dev/lib-mail-stop.php): until then no run (unless forced) and no catch-up, and no event is scheduled. */
    public static function hold($until) {
        update_option(self::HOLD_OPTION, intval($until), false);
    }

    public static function held() {
        return intval(get_option(self::HOLD_OPTION, 0)) > time();
    }

    /**
     * Lift the test hold. Every asks entry whose night no longer exists goes with its state and
     * event; every entry a handler touched since $started (a test's own Publish, join or
     * can't-make-it) is settled quietly when its night is published (its state at the current
     * snapshot, every team told, nothing due) and goes when it isn't (so a real Publish later
     * emails it normally).
     */
    public static function release_hold($started) {
        foreach (self::asks() as $id => $e) {
            $night = RSL_Courts::get_night($id);
            if (!$night) {
                self::forget($id);
            } elseif ((int) $e['touched'] >= (int) $started) {
                if (RSL_Fixtures::is_published($night)) {
                    self::settle($night);
                } else {
                    self::forget($id);
                }
            }
        }
        delete_option(self::HOLD_OPTION);
    }

    /** A night recorded as emailed at its current snapshot, quietly: every team told at version 1 (quiet), ref jobs done, nothing due. */
    private static function settle($night) {
        $snap = self::snapshot($night);
        $state = array('season' => $night->season, 'date' => $night->night_date, 'label' => $snap['label'], 'jobs' => 'done', 'teams' => array());
        foreach ($snap['teams'] as $tid => $t) {
            if ($t['base'] === 'none') {
                continue;
            }
            $state['teams'][$tid] = array('v' => 1, 'fp' => $t['fp'], 'base' => $t['base'], 'told' => 'v', 'games' => $t['games'],
                'hist' => array(1 => self::hist_entry('first', $t, true, array())));
        }
        self::save_state($night->id, $state);
        self::ask_update($night->id, function ($e) use ($night) {
            $e = $e ?: array();
            return array_merge($e, array('due' => 0, 'not_before' => 0, 'pulled_since' => 0, 'swept' => 0, 'swept_rows' => 0, 'gone' => false,
                'jobs_wait' => false, 'closed' => false, 'season' => $night->season, 'date' => $night->night_date));
        });
        wp_clear_scheduled_hook(self::HOOK, array(intval($night->id)));
    }

    /**
     * Schema 15's data step, run once (RSL_Database::after_upgrade() keeps the flag): every night
     * published and not started with no state and no asks entry is settled quietly, so nothing is
     * sent for a night already out when 0.24.0 arrives; later changes to it email as changes, and
     * its asks entry lets the handlers act on it. A night with an asks entry was published under
     * 0.24.0 (its first run may still be to come: it has no state until then), so it is left alone.
     */
    public static function baseline() {
        global $wpdb;
        $nights = $wpdb->get_results($wpdb->prepare("SELECT * FROM " . RSL_Database::table('nights') . " WHERE published_at IS NOT NULL AND night_date >= %s",
            current_time('Y-m-d')));
        foreach ((array) $nights as $night) {
            if (RSL_Fixtures::has_started($night) || self::state($night->id) !== null || self::ask($night->id) !== null) {
                continue;
            }
            self::settle($night);
        }
    }

    /** People who get a reader's email: the reader (club decision 6; the one place a parent copy can be added). */
    public static function recipients_for($user_id) {
        return array(intval($user_id));
    }

    /** A run's own budget in seconds. */
    private static function seconds() {
        return (float) apply_filters('rsl_fixture_mail_seconds', self::RUN_SECONDS);
    }

    // ------------------------------------------------------------------
    // Handlers (they write the asks entry and schedule; never build or queue an email)
    // ------------------------------------------------------------------

    /** rsl_night_changed: published, unpublished, called_off, games, cant_make, type. */
    public static function on_night_changed($night_id, $what) {
        $night_id = intval($night_id);
        $night = RSL_Courts::get_night($night_id);
        $now = time();
        if ($what === 'published') {
            if (!$night) {
                return;
            }
            $e = self::ask_update($night_id, function ($e) use ($night, $now) {
                $e = $e ?: array();
                return array_merge($e, array('due' => $now + self::DELAY, 'not_before' => $now + self::DELAY, 'pulled_since' => 0, 'swept' => 0,
                    'closed' => false, 'gone' => false, 'season' => $night->season, 'date' => $night->night_date, 'touched' => $now));
            });
            self::schedule($night_id, $e['due']);
            return;
        }
        $emailed = $what === 'unpublished' && self::emailed($night_id);
        // A night taken down after its emails went, or called off: its unsent rows are withdrawn now,
        // best effort (a short wait for the outbox lock), so a send run due before the night's own
        // run can't send them first; the run sweeps again whatever is left.
        $early = ($emailed || $what === 'called_off') && self::ask($night_id) !== null ? self::withdraw_night($night_id, 2) : false;
        $start_local = in_array($what, array('cant_make', 'games'), true) && $night ? RSL_Officials::night_start($night) : null;
        $now_local = current_time('timestamp');
        $e = self::ask_update($night_id, function ($e) use ($what, $emailed, $now, $start_local, $now_local, $early) {
            if ($e === null) {
                return null; // never emailed about: nothing to follow
            }
            if ($early !== false) {
                $e['swept_rows'] = (int) $e['swept_rows'] + (int) $early['fx'];
                $e['jobs_redo'] = $e['jobs_redo'] || $early['jobs'] > 0;
            }
            switch ($what) {
                case 'unpublished':
                    if ($emailed) {
                        $e['pulled_since'] = $now;
                        $e['due'] = $now; // the sweep at once
                    } else {
                        $e['due'] = 0;
                    }
                    break;
                case 'called_off':
                    // Closed for good; one run withdraws what is still unsent about it, then nothing more.
                    $e['closed'] = true;
                    $e['due'] = $now;
                    $e['pulled_since'] = 0;
                    break;
                case 'cant_make':
                    // The take-back window: no run decides this night before it ends (run_locked()),
                    // whatever else asks for a run meanwhile (a join, a game added, a resume).
                    $e['due'] = max($now + self::delay_for('cant_make', $start_local, $now_local), (int) $e['not_before']);
                    $e['cant_until'] = max((int) $e['cant_until'], (int) $e['due']);
                    break;
                case 'type':
                    $e['due'] = max($now + self::CHANGE_DELAY, (int) $e['not_before']);
                    break;
                default: // games
                    // A game added close to the start is decided before the night starts (once it has,
                    // only can't-make-it emails go), so the Game off email's promise holds.
                    $at = $now + self::CHANGE_DELAY;
                    if ($start_local !== null) {
                        $at = max($now, min($at, (int) $start_local - ($now_local - $now) - 60));
                    }
                    $e['due'] = self::sooner_due($e, max($at, (int) $e['not_before']));
            }
            $e['touched'] = $now;
            return $e;
        });
        if ($e !== null) {
            self::schedule($night_id, $e['due']);
        }
    }

    /** An earlier due at or after not_before still pending stands; else the new one. */
    private static function sooner_due($e, $candidate) {
        $due = (int) $e['due'];
        return $due > 0 && $due >= (int) $e['not_before'] && $due <= $candidate ? $due : $candidate;
    }

    /** rsl_night_deleted: the night is gone; the run sends the off emails from the state, then forgets it. */
    public static function on_night_deleted($night) {
        $id = is_object($night) ? intval($night->id) : intval($night);
        if (!$id) {
            return;
        }
        if (self::emailed($id) && RSL_Mail_Texts::enabled('fixtures')) {
            self::$deleted_told = true;
        }
        $now = time();
        $e = self::ask_update($id, function ($e) use ($now) {
            if ($e === null) {
                return null;
            }
            $e['gone'] = true;
            $e['due'] = $now;
            $e['touched'] = $now;
            return $e;
        });
        if ($e !== null) {
            self::schedule($id, $e['due']);
        }
    }

    /** rsl_member_added: someone joined an active team. */
    public static function on_member_added($team_id, $user_id = 0, $how = '') {
        $team = RSL_Teams::get($team_id);
        if ($team && $team->status === 'active') {
            self::join_ask($team->season);
        }
    }

    /** rsl_team_activated: a team approved, added by an admin or made by placement. */
    public static function on_team_activated($team_id) {
        $team = RSL_Teams::get($team_id);
        if ($team && $team->status === 'active') {
            self::join_ask($team->season);
        }
    }

    /**
     * A run for every published night of the season that hasn't started, emailed or not (a run
     * between its snapshot and its save would read a team approved meanwhile as never emailed).
     */
    private static function join_ask($season) {
        $now = time();
        foreach (self::asks() as $id => $e) {
            if ($e['season'] !== $season) {
                continue;
            }
            $night = RSL_Courts::get_night($id);
            if (!$night || !RSL_Fixtures::is_published($night) || RSL_Fixtures::has_started($night)) {
                continue;
            }
            $after = self::ask_update($id, function ($e) use ($now) {
                if ($e === null) {
                    return null;
                }
                $e['due'] = self::sooner_due($e, max($now + self::JOIN_DELAY, (int) $e['not_before']));
                $e['touched'] = $now;
                return $e;
            });
            if ($after !== null) {
                self::schedule($id, $after['due']);
            }
        }
    }

    /** Was anyone emailed about this night: a team told v or redoing with a version that isn't quiet. */
    public static function emailed($night_id) {
        $s = self::state($night_id);
        if (!$s || empty($s['teams'])) {
            return false;
        }
        foreach ($s['teams'] as $t) {
            if (!in_array($t['told'], array('v', 'redoing'), true)) {
                continue;
            }
            foreach ((array) $t['hist'] as $h) {
                if (empty($h['quiet'])) {
                    return true;
                }
            }
        }
        return false;
    }

    // ------------------------------------------------------------------
    // The run
    // ------------------------------------------------------------------

    /** The cron handler. $force runs under the test hold (tests only). */
    public static function run($night_id, $force = false) {
        global $wpdb;
        $night_id = intval($night_id);
        if (!$night_id || (!$force && self::held())) {
            return;
        }
        $start = microtime(true);
        // WP-cron runs every due event in one request: after a quiet evening one page view can run
        // several of these, the send run, the hourly job and the avatar job back to back.
        if (function_exists('wp_doing_cron') && wp_doing_cron() && RSL_Mail::time_left($start, self::seconds()) < 5) {
            self::schedule($night_id, time() + self::RESUME_DELAY);
            return;
        }
        $lock = self::lock_name('run');
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== '1') {
            self::schedule($night_id, time() + self::RESUME_DELAY);
            return;
        }
        self::$busy = true;
        $run = array('start' => $start, 'urgent' => false, 'due_set' => false, 'offer' => null, 'started_due' => null);
        try {
            self::run_locked($night_id, $force, $run);
        } finally {
            self::$busy = false;
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        // Urgent rows go in this same cron request (it is one already; time_left() keeps the drain in its budget).
        if ($run['urgent'] && !$force && !self::held()) {
            RSL_Mail::run_outbox();
        }
    }

    private static function run_locked($night_id, $force, &$run) {
        $e = self::ask($night_id);
        $state = self::state($night_id);
        $night = RSL_Courts::get_night($night_id);
        if ($e === null) {
            if (!$night && $state !== null) {
                delete_option(self::STATE_PREFIX . $night_id); // left over
            }
            return;
        }
        $started_due = (int) $e['due'];
        $run['started_due'] = $started_due;
        if (!$force && $started_due > time() + 30) {
            self::schedule($night_id, $started_due);
            return;
        }

        if (!$night || $e['gone']) {
            // Deleted: the off emails from the state (the label and date it was emailed under), then
            // forget it. Only for a night still to come that wasn't called off: a night already past
            // or started (removed with a season's dates later) is only cleared of unsent rows.
            $done = true;
            if ($state && !$e['closed'] && !self::state_started($state)) {
                $ninfo = self::night_info(null, $state);
                $done = self::off_pass($night_id, $state, $ninfo, $run);
            } elseif (self::withdraw_night($night_id, 30) === false) {
                self::set_due($night_id, time() + 60, $run);
                $done = false;
            }
            if ($done) {
                self::forget($night_id);
            }
            return;
        }
        if ($e['closed']) {
            // Called off after it started: whatever is still unsent about it is withdrawn (a weekly
            // email, a can't-make-it email, a ref jobs email), and nothing more is ever sent.
            if (self::withdraw_night($night_id, 30) === false) {
                self::set_due($night_id, time() + 60, $run);
                return;
            }
            self::finish($night_id, $started_due, $run);
            return;
        }
        // A can't-make-it's take-back window: whatever asked for this run (a join, a game added, a
        // resume, the catch-up), nothing is decided until it ends.
        $cant_wait = !$force && (int) $e['cant_until'] > time() && RSL_Fixtures::is_published($night) && $night->type !== 'bye';
        if (RSL_Fixtures::has_started($night)) {
            if ($cant_wait && $state) {
                self::set_due($night_id, (int) $e['cant_until'], $run);
            } elseif (RSL_Fixtures::is_published($night) && $state) {
                self::started_pass($night, $state, $run);
            }
            self::finish($night_id, $started_due, $run);
            return;
        }
        if ($night->type === 'bye') {
            if ($state) {
                self::off_pass($night_id, $state, self::night_info($night, $state), $run);
            }
            self::finish($night_id, $started_due, $run);
            return;
        }
        if (!RSL_Fixtures::is_published($night)) {
            self::down_pass($night, $e, $state, $run);
            self::finish($night_id, $started_due, $run);
            return;
        }
        if ((int) $e['not_before'] > time()) {
            self::set_due($night_id, (int) $e['not_before'], $run);
            self::finish($night_id, $started_due, $run);
            return;
        }
        if ($cant_wait) {
            self::set_due($night_id, (int) $e['cant_until'], $run);
            self::finish($night_id, $started_due, $run);
            return;
        }
        self::published_pass($night, $state, $run);
        self::finish($night_id, $started_due, $run);
    }

    /** Has the night a state was saved for started (or passed)? From the state alone (the night may be gone): its date, and its earliest game today. */
    private static function state_started($state) {
        $date = isset($state['date']) ? (string) $state['date'] : '';
        $today = current_time('Y-m-d');
        if ($date === '' || $date < $today) {
            return true;
        }
        if ($date > $today) {
            return false;
        }
        $first = null;
        foreach ((array) $state['teams'] as $t) {
            foreach ((array) (isset($t['games']) ? $t['games'] : array()) as $g) {
                $first = $first === null || (string) $g['start'] < $first ? (string) $g['start'] : $first;
            }
        }
        return $first !== null && strtotime($date . ' ' . $first) <= current_time('timestamp');
    }

    /** Step 11: the due this run started from is cleared (a newer ask stands; a due this run set stands). */
    private static function finish($night_id, $started_due, &$run) {
        if ($run['due_set']) {
            return;
        }
        $after = self::ask_update($night_id, function ($e) use ($started_due) {
            if ($e === null) {
                return null;
            }
            if ((int) $e['due'] === (int) $started_due) {
                $e['due'] = 0;
            }
            return $e;
        });
        if ($after !== null && (int) $after['due'] === 0) {
            wp_clear_scheduled_hook(self::HOOK, array(intval($night_id)));
        }
    }

    /**
     * The run's next due. A due a handler wrote while this run was going (it differs from the one
     * the run started from) stands when it is sooner: an Unpublish, a bye or a join asked for a run
     * then, and this run must not put it off (a can't-make-it's window holds in run_locked()).
     */
    private static function set_due($night_id, $at, &$run) {
        $started_due = $run['started_due'];
        $after = self::ask_update($night_id, function ($e) use ($at, $started_due) {
            if ($e === null) {
                return null;
            }
            $at = (int) $at;
            $stored = (int) $e['due'];
            if ($started_due !== null && $stored !== (int) $started_due && $stored > 0) {
                $at = min($at, $stored);
            }
            $e['due'] = $at;
            return $e;
        });
        if ($after !== null) {
            self::schedule($night_id, $after['due']);
        }
        $run['due_set'] = true;
    }

    /** The night as the emails name it: the stored label and date when $state says so (a bye or a removed night), else the night's. */
    private static function night_info($night, $state) {
        $labels = $night ? RSL_Fixtures::round_labels($night->season) : array();
        $round = $night && isset($labels[$night->id]) && $night->type !== 'bye' ? $labels[$night->id] : ($state && isset($state['label']) ? $state['label'] : '');
        if ($state && isset($state['label']) && $state['label'] !== '' && (!$night || $night->type === 'bye' || !RSL_Fixtures::is_published($night))) {
            $round = $state['label'];
        }
        return array(
            'id' => $night ? intval($night->id) : 0,
            'season' => $night ? $night->season : ($state ? $state['season'] : ''),
            'date' => $night ? $night->night_date : ($state ? $state['date'] : ''),
            'type' => $night ? $night->type : 'regular',
            'note' => $night ? (string) $night->note : '',
            'round' => $round,
        );
    }

    /** Step 8: a night not published. The sweep once a pull; after the hour, the redoing versions. */
    private static function down_pass($night, $e, $state, &$run) {
        $id = intval($night->id);
        $pulled = (int) $e['pulled_since'];
        if ($pulled <= 0) {
            return;
        }
        if ((int) $e['swept'] !== $pulled) {
            // Every unsent row about the night: the players' emails and the ref jobs emails (those
            // go again when it is published again: jobs_redo).
            $n = self::withdraw_night($id, 30);
            if ($n === false) {
                self::set_due($id, time() + 60, $run);
                return;
            }
            self::ask_update($id, function ($e) use ($pulled, $n) {
                if ($e === null) {
                    return null;
                }
                $e['swept'] = $pulled;
                $e['swept_rows'] = (int) $e['swept_rows'] + (int) $n['fx'];
                $e['jobs_redo'] = $e['jobs_redo'] || $n['jobs'] > 0;
                return $e;
            });
        }
        if ($pulled + self::PULLED_DELAY > time()) {
            self::set_due($id, $pulled + self::PULLED_DELAY, $run);
            return;
        }
        if (!$state) {
            return;
        }
        $made = array();
        foreach ($state['teams'] as $tid => $t) {
            if ($t['told'] !== 'v') {
                continue;
            }
            $loud = false;
            foreach ((array) $t['hist'] as $h) {
                if (empty($h['quiet'])) {
                    $loud = true;
                }
            }
            if ($loud) {
                $made[$tid] = 'redoing';
            }
        }
        self::night_versions($id, $state, $made, self::night_info($night, $state), $run);
    }

    /** The off pass (a bye, or a removed night): an off version for every team told v or redoing. True when every row is queued. */
    private static function off_pass($night_id, &$state, $ninfo, &$run) {
        $made = array();
        foreach ($state['teams'] as $tid => $t) {
            if (in_array($t['told'], array('v', 'redoing'), true)) {
                $made[$tid] = 'off';
            }
        }
        return self::night_versions($night_id, $state, $made, $ninfo, $run);
    }

    /** A night-level pass's versions (redoing, off) recorded, their teams' unsent rows withdrawn, then the queue loop. */
    private static function night_versions($night_id, &$state, $made, $ninfo, &$run) {
        // The night's unsent ref jobs emails go too (it is off, or down): they go again if it is published again.
        $jobs_n = 0;
        $keys = RSL_Mail::with_lock(function () use ($night_id, $made, &$jobs_n) {
            foreach (array_keys($made) as $tid) {
                RSL_Mail::delete_unsent('fx:' . intval($night_id) . ':' . intval($tid) . ':');
            }
            $jobs_n = (int) RSL_Mail::delete_unsent('jobs:' . intval($night_id) . ':');
            return RSL_Mail::keys_like('fx:' . intval($night_id) . ':');
        }, 30);
        if ($keys === false) {
            self::set_due($night_id, time() + 60, $run);
            return false;
        }
        if ($jobs_n > 0) {
            self::ask_update($night_id, function ($e) {
                if ($e === null) {
                    return null;
                }
                $e['jobs_redo'] = true;
                return $e;
            });
        }
        foreach ($made as $tid => $kind) {
            $t = $state['teams'][$tid];
            $v = intval($t['v']) + 1;
            $h = self::hist_entry($kind, array('base' => $kind === 'off' ? 'off' : $t['base'], 'games' => $kind === 'off' ? array() : $t['games']),
                !RSL_Mail_Texts::enabled('fixtures'), array());
            $t['hist'][$v] = $h;
            $t['v'] = $v;
            $t['told'] = $kind;
            $state['teams'][$tid] = $t;
        }
        self::save_state($night_id, $state);
        $teams = self::light_teams($state['season']);
        $done = self::queue_loop($night_id, $state, $teams, $ninfo, null, $keys, $run, 'down');
        if (!$done) {
            self::set_due($night_id, time() + self::RESUME_DELAY, $run);
        }
        return $done;
    }

    /**
     * Withdraw every unsent row about a night, its fixtures emails and its ref jobs emails, under
     * the outbox lock: array(fx, jobs) counts, or false when the lock couldn't be had in $wait s.
     */
    private static function withdraw_night($night_id, $wait = 30) {
        $id = intval($night_id);
        return RSL_Mail::with_lock(function () use ($id) {
            return array('fx' => (int) RSL_Mail::delete_unsent('fx:' . $id . ':'), 'jobs' => (int) RSL_Mail::delete_unsent('jobs:' . $id . ':'));
        }, $wait);
    }

    /** Withdraw the given teams' unsent rows and read the night's rows, under the outbox lock (false when it couldn't be had). */
    private static function withdraw_and_read($night_id, $team_ids) {
        if (!$team_ids) {
            return RSL_Mail::keys_like('fx:' . intval($night_id) . ':');
        }
        return RSL_Mail::with_lock(function () use ($night_id, $team_ids) {
            foreach ($team_ids as $tid) {
                RSL_Mail::delete_unsent('fx:' . intval($night_id) . ':' . intval($tid) . ':');
            }
            return RSL_Mail::keys_like('fx:' . intval($night_id) . ':');
        }, 30);
    }

    /** One version's history entry. */
    private static function hist_entry($kind, $t, $quiet, $d) {
        return array(
            'kind' => $kind,
            'base' => isset($t['base']) ? $t['base'] : '',
            'games' => isset($t['games']) ? $t['games'] : array(),
            'quiet' => (bool) $quiet,
            'at' => time(),
            'lead' => isset($d['lead']) ? $d['lead'] : '',
            'back' => isset($d['back']) ? $d['back'] : '',
            'moved' => isset($d['moved']) ? array_values($d['moved']) : array(),
            'late' => 0,
            'late_fee' => 0.0,
            'told' => array(),
            'started' => false,
        );
    }

    /** Step 10: a published night that hasn't started. */
    private static function published_pass($night, $state, &$run) {
        $id = intval($night->id);
        $run_start = (int) floor($run['start']);
        $e = self::ask_update($id, function ($e) use ($run_start) {
            if ($e === null) {
                return null;
            }
            if ((int) $e['pulled_since'] < $run_start) { // an Unpublish since this run began stands
                $e['pulled_since'] = 0;
                $e['swept'] = 0;
            }
            return $e;
        });
        $snap = self::snapshot($night);
        if (!$state) {
            $state = array('season' => $night->season, 'date' => $night->night_date, 'label' => '', 'jobs' => '', 'teams' => array());
        }
        $state['season'] = $night->season;
        $state['date'] = $night->night_date;
        $state['label'] = $snap['label'];
        $redo = $e && !empty($e['jobs_redo']);
        if ($redo && $state['jobs'] === 'done') {
            $state['jobs'] = ''; // ref jobs emails withdrawn unsent when the night was taken down: they go again
        }
        $decisions = array();
        foreach ($snap['teams'] as $tid => $t) {
            $prev = isset($state['teams'][$tid]) ? $state['teams'][$tid] : null;
            $d = self::decide($prev, $t);
            if ($d) {
                $decisions[$tid] = $d;
            }
        }
        // Unpublished (or unpublished and published again) while this run read it: nothing is
        // recorded or queued from what it read; the run the handler asked for takes it from here.
        $fresh = RSL_Courts::get_night($id);
        if (!$fresh || !RSL_Fixtures::is_published($fresh) || (string) $fresh->published_at !== (string) $night->published_at) {
            return;
        }
        $keys = self::withdraw_and_read($id, array_keys($decisions));
        if ($keys === false) {
            self::set_due($id, time() + 60, $run);
            return;
        }
        if ($decisions) {
            self::record($state, $snap, $decisions, false);
            do_action('rsl_fixtures_out', $id);
        }
        self::save_state($id, $state);
        if ($redo) {
            // Cleared only now the state says the ref jobs emails are to go again (an Unpublish
            // after this point sets it afresh, for the rows it withdraws then).
            self::ask_update($id, function ($e) {
                if ($e === null) {
                    return null;
                }
                $e['jobs_redo'] = false;
                return $e;
            });
        }
        $done = self::queue_loop($id, $state, $snap['teams'], self::night_info($night, $state), $snap, $keys, $run, 'published');
        if (!$done) {
            self::set_due($id, time() + self::RESUME_DELAY, $run);
            return;
        }
        if (in_array($state['jobs'], array('', 'wait'), true)) {
            self::jobs_pass($night, $state, $snap, $run);
        }
        self::ask_update($id, function ($e) {
            if ($e === null) {
                return null;
            }
            $e['swept_rows'] = 0;
            return $e;
        });
    }

    /**
     * A night that has started: only the can't-make-it versions (game_off, pulled_out, back_on) for
     * games whose start is still ahead; every other decision is skipped and not recorded.
     */
    private static function started_pass($night, $state, &$run) {
        $id = intval($night->id);
        $snap = self::snapshot($night);
        $now_local = current_time('timestamp');
        $decisions = array();
        foreach ($snap['teams'] as $tid => $t) {
            $prev = isset($state['teams'][$tid]) ? $state['teams'][$tid] : null;
            if (!$prev || $prev['told'] !== 'v') {
                continue;
            }
            $d = self::decide($prev, $t);
            if (!$d || !in_array($d['kind'], array('game_off', 'pulled_out', 'back_on'), true)) {
                continue;
            }
            if (!self::moved_ahead($t['games'], $d['moved'], $night->night_date, $now_local)) {
                continue;
            }
            $decisions[$tid] = $d;
        }
        $keys = self::withdraw_and_read($id, array_keys($decisions));
        if ($keys === false) {
            self::set_due($id, time() + 60, $run);
            return;
        }
        if ($decisions) {
            self::record($state, $snap, $decisions, true);
            self::save_state($id, $state);
        }
        $done = self::queue_loop($id, $state, $snap['teams'], self::night_info($night, $state), $snap, $keys, $run, 'started');
        if (!$done) {
            self::set_due($id, time() + self::RESUME_DELAY, $run);
        }
    }

    /** Does any of the games named by $moved start after $now_local? */
    private static function moved_ahead($games, $moved, $date, $now_local) {
        foreach ((array) $games as $g) {
            if (in_array(self::game_key($g), (array) $moved, true) && strtotime($date . ' ' . $g['start']) > $now_local) {
                return true;
            }
        }
        return false;
    }

    /** New versions for the decided teams, then each pulled-out version's told list (opponents given a game-off version that isn't quiet in this pass). */
    private static function record(&$state, $snap, $decisions, $started) {
        foreach ($decisions as $tid => $d) {
            $t = $snap['teams'][$tid];
            $prev = isset($state['teams'][$tid]) ? $state['teams'][$tid] : array('v' => 0, 'hist' => array());
            $v = intval($prev['v']) + 1;
            $h = self::hist_entry($d['kind'], $t, !RSL_Mail_Texts::enabled(self::switch_for($d['kind'], $t['base'])), $d);
            $h['started'] = (bool) $started;
            if ($t['base'] === 'pulled_out' && $t['cant']) {
                $h['late'] = (int) $t['cant']->late;
                $h['late_fee'] = (float) RSL_Payments::late_fees_for_request($t['cant']->id);
            }
            $hist = isset($prev['hist']) && is_array($prev['hist']) ? $prev['hist'] : array();
            $hist[$v] = $h;
            $state['teams'][$tid] = array('v' => $v, 'fp' => $t['fp'], 'base' => $t['base'], 'told' => 'v', 'games' => $t['games'], 'hist' => $hist);
        }
        foreach ($decisions as $tid => $d) {
            $t = $snap['teams'][$tid];
            if ($t['base'] !== 'pulled_out') {
                continue;
            }
            $v = $state['teams'][$tid]['v'];
            $told = array();
            foreach ($t['games'] as $g) {
                $opp = intval($g['opp']);
                if (!isset($decisions[$opp]) || !isset($state['teams'][$opp])) {
                    continue;
                }
                $oh = $state['teams'][$opp]['hist'][$state['teams'][$opp]['v']];
                if (empty($oh['quiet']) && $oh['base'] === 'game_off' && !in_array($g['opp_name'], $told, true)) {
                    $told[] = $g['opp_name'];
                }
            }
            $state['teams'][$tid]['hist'][$v]['told'] = $told;
        }
    }

    // ------------------------------------------------------------------
    // The snapshot (a fixed number of queries)
    // ------------------------------------------------------------------

    /** Every active team of the night's season as the emails see it now. */
    public static function snapshot($night) {
        $season = $night->season;
        $nights = RSL_Courts::nights($season);
        $labels = RSL_Fixtures::round_labels($season);
        $rows = RSL_Fixtures::games_for_night($night->id);
        $teams = RSL_Teams::list_for_season($season);
        $members = RSL_Teams::members_for_season($season);
        $off = RSL_Requests::for_night($night->id, 'off', array('active'));
        $double = RSL_Requests::for_night($night->id, 'double', array('active'));
        $unpaid = RSL_Requests::for_night($night->id, 'unpaid', array('handled'));
        $cant = RSL_Requests::for_night($night->id, 'cant_make', array('active', 'handled'));
        $ids = array();
        foreach ($teams as $t) {
            $ids[] = intval($t->id);
        }
        $balances = RSL_Payments::balances($ids);
        $settings = RSL_Payments::settings();

        $first = null;
        $made = '';
        $divisions = array();
        $by_team = array();
        foreach ($rows as $i => $g) {
            $start = RSL_Courts::hm($g->start_time);
            $first = $first === null || $start < $first ? $start : $first;
            if ($made === '' || (string) $g->created_at < $made) {
                $made = (string) $g->created_at;
            }
            $divisions[$g->division] = true;
            foreach (array(array(intval($g->home_team_id), intval($g->away_team_id), $g->away_name), array(intval($g->away_team_id), intval($g->home_team_id), $g->home_name)) as $side) {
                list($me, $opp, $opp_name) = $side;
                $by_team[$me][] = array('i' => $i, 'start' => $start, 'court_id' => intval($g->court_id), 'court' => (string) $g->court_name,
                    'venue_id' => intval($g->venue_id), 'venue' => (string) $g->venue_name, 'opp' => $opp, 'opp_name' => (string) $opp_name,
                    'off' => isset($cant[$me]) ? 'mine' : (isset($cant[$opp]) ? 'theirs' : ''));
            }
        }
        $start_local = $first ? strtotime($night->night_date . ' ' . $first) : null;

        $out = array();
        $order = array();
        foreach ($teams as $team) {
            $tid = intval($team->id);
            $games = isset($by_team[$tid]) ? $by_team[$tid] : array();
            usort($games, function ($a, $b) {
                return array($a['start'], $a['i']) <=> array($b['start'], $b['i']);
            });
            foreach ($games as $k => $g) {
                unset($games[$k]['i']);
            }
            $games = array_values($games);
            $late = RSL_Pairing::joined_after(RSL_Stats::joined_date($team), (string) (!empty($team->decided_at) ? $team->decided_at : $team->created_at),
                $night->night_date, $made);
            $base = self::base_kind($games, array(
                'finals' => $night->type === 'finals',
                'cant' => isset($cant[$tid]),
                'week_off' => isset($off[$tid]),
                'unpaid' => isset($unpaid[$tid]),
                'late' => $late,
                'no_games' => empty($divisions[$team->division]),
            ));
            $out[$tid] = array(
                'id' => $tid, 'row' => $team, 'name' => $team->name, 'division' => $team->division,
                'games' => $games, 'base' => $base, 'fp' => self::fingerprint($night->type, $games, $base),
                'members' => isset($members[$tid]) ? $members[$tid] : array(),
                'balance' => isset($balances[$tid]) ? (float) $balances[$tid] : 0.0,
                'double' => isset($double[$tid]), 'cant' => isset($cant[$tid]) ? $cant[$tid] : null,
            );
            $order[] = $tid;
        }
        $sit = array();
        foreach ($out as $t) {
            $div = $t['division'];
            if (!isset($sit[$div])) {
                $sit[$div] = array('in_draw' => 0, 'playing' => 0);
            }
            if (!in_array($t['base'], array('week_off', 'owing', 'late', 'out'), true)) {
                $sit[$div]['in_draw']++;
            }
            if ($t['games']) {
                $sit[$div]['playing']++;
            }
        }
        $next = self::next_draw($nights, $night->id, current_time('Y-m-d'));
        if ($next) {
            $next['round'] = isset($labels[$next['night_id']]) ? $labels[$next['night_id']] : '';
        }
        return array(
            'night' => $night, 'label' => isset($labels[$night->id]) ? $labels[$night->id] : '', 'rows' => $rows,
            'teams' => $out, 'order' => $order, 'sit' => $sit, 'settings' => $settings, 'start' => $start_local,
            'until' => $start_local ? $start_local - $settings['free_cancel_hours'] * HOUR_IN_SECONDS : null,
            'next' => $next,
        );
    }

    /** The season's active teams and current members only (the off and redoing passes). */
    private static function light_teams($season) {
        $members = RSL_Teams::members_for_season($season);
        $out = array();
        foreach (RSL_Teams::list_for_season($season) as $team) {
            $tid = intval($team->id);
            $out[$tid] = array('id' => $tid, 'row' => $team, 'name' => $team->name, 'division' => $team->division,
                'members' => isset($members[$tid]) ? $members[$tid] : array());
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // The queue loop
    // ------------------------------------------------------------------

    /**
     * Captains first (every team), then players team by team: for every team whose latest version
     * isn't quiet, each current member without a row for that version gets wording_for()'s email
     * ('' skips them). One loop for new versions, late joiners and readers whose rows were swept.
     * $mode: published, started (only versions a started-night pass made, for a game still
     * ahead) or down (only off and redoing versions). Checked after each team: false when the
     * run's time is nearly up (the next run picks up the rows still missing).
     */
    private static function queue_loop($night_id, &$state, $teams, $ninfo, $snap, &$keys, &$run, $mode) {
        $idx = array();
        foreach ((array) $keys as $key => $sent) {
            $p = explode(':', (string) $key);
            if (count($p) === 5 && $p[0] === 'fx') {
                $idx[intval($p[2])][intval($p[3])][intval($p[4])] = (bool) $sent;
            }
        }
        $order = $snap ? $snap['order'] : array_keys($teams);
        $now_local = current_time('timestamp');
        foreach (array('captain', 'player') as $phase) {
            foreach ($order as $tid) {
                if (!isset($teams[$tid]) || !isset($state['teams'][$tid])) {
                    continue;
                }
                $entry = $state['teams'][$tid];
                $v = intval($entry['v']);
                $h = isset($entry['hist'][$v]) ? $entry['hist'][$v] : null;
                if (!$h || !empty($h['quiet'])) {
                    continue;
                }
                if ($mode === 'down' && !in_array($h['kind'], array('off', 'redoing'), true)) {
                    continue;
                }
                if ($mode === 'started' && (empty($h['started']) || !self::moved_ahead($h['games'], $h['moved'], $ninfo['date'], $now_local))) {
                    continue;
                }
                $queued = self::queue_team($night_id, $tid, $entry, $h, $teams[$tid], $ninfo, $snap, $phase, $idx, $run);
                if ($queued && RSL_Mail::time_left($run['start'], self::seconds()) < 2) {
                    return false;
                }
            }
        }
        return true;
    }

    /** One team's readers in one phase. Returns how many were queued. */
    private static function queue_team($night_id, $tid, $entry, $h, $team, $ninfo, $snap, $phase, &$idx, &$run) {
        $v = intval($entry['v']);
        $readers = array();
        foreach ($team['members'] as $m) {
            if (($m->role === 'captain') === ($phase === 'captain')) {
                $uid = intval($m->user_id);
                if (!isset($idx[$tid][$v][$uid])) {
                    $readers[] = $m;
                }
            }
        }
        if (!$readers) {
            return 0;
        }
        $team_emailed = false;
        foreach (isset($idx[$tid]) ? $idx[$tid] : array() as $w => $uids) {
            if ($w < $v && in_array(true, $uids, true)) {
                $team_emailed = true;
            }
        }
        $ids = array();
        foreach ($readers as $m) {
            $ids[] = intval($m->user_id);
        }
        $weekly_off = RSL_Players::weekly_off_map($ids);
        $clear = null;
        $n = 0;
        foreach ($readers as $m) {
            $uid = intval($m->user_id);
            $captain = $m->role === 'captain';
            $had = false;
            $was_v = 0;
            for ($w = $v - 1; $w >= 1; $w--) {
                if (isset($idx[$tid][$w][$uid])) {
                    $was_v = $was_v ?: $w;
                    if ($idx[$tid][$w][$uid] === true) {
                        $had = true;
                    }
                }
            }
            $opted = !$captain && !empty($weekly_off[$uid]);
            $key = self::wording_for($h['kind'], $h['base'], $had, $opted, $team_emailed);
            if ($key === '') {
                continue;
            }
            $needs_clear = in_array($key, self::REGO_KEYS, true) || ($captain && in_array($key, self::CAPTAIN_KEYS, true));
            if ($needs_clear && $clear === null && $snap) {
                $clear = array();
                foreach ($team['members'] as $mm) {
                    $clear[intval($mm->user_id)] = RSL_Rego::clearance_for(intval($mm->user_id), $ninfo['season']);
                }
            }
            $c = self::reader_context($key, $ninfo, $team, $entry, $v, $snap, $m, array(
                'had_earlier' => $had, 'opted_out' => $opted, 'was_v' => $was_v ?: $v - 1, 'clear' => $clear,
            ), $run);
            $mail = self::compose($key, $c);
            $priority = in_array($key, self::URGENT, true) ? RSL_Mail::PRIORITY_URGENT
                : ($key === 'fx_owing' || $captain ? RSL_Mail::PRIORITY_NORMAL : RSL_Mail::PRIORITY_BULK);
            $dedupe = 'fx:' . intval($night_id) . ':' . intval($tid) . ':' . $v . ':' . $uid;
            foreach (self::recipients_for($uid) as $i => $to) {
                RSL_Mail::letter($to, $mail['subject'], $mail['body'], $i === 0 ? $dedupe : $dedupe . ':' . $i, $priority);
            }
            $idx[$tid][$v][$uid] = false;
            if ($priority === RSL_Mail::PRIORITY_URGENT) {
                $run['urgent'] = true;
            }
            $n++;
        }
        return $n;
    }

    /** Everything one reader's email is made from. */
    private static function reader_context($key, $ninfo, $team, $entry, $v, $snap, $member, $flags, &$run) {
        $uid = intval($member->user_id);
        $captain = $member->role === 'captain';
        $row = $team['row'];
        $h = $entry['hist'][$v];
        $settings = $snap ? $snap['settings'] : RSL_Payments::settings();
        $current = RSL_Seasons::current();
        $league = RSL_Portal::url();
        $c = array(
            'first_name' => RSL_Free_Agents::first_name($uid),
            'captain' => $captain,
            'opted_out' => $flags['opted_out'],
            'had_earlier' => $flags['had_earlier'],
            'team' => array('name' => $team['name'], 'division' => $team['division'], 'url' => RSL_Public::team_url($row)),
            'night' => $ninfo,
            'games' => isset($team['games']) ? $team['games'] : $entry['games'],
            'base' => isset($team['base']) ? $team['base'] : $entry['base'],
            'version' => $h,
            'hist' => $entry['hist'],
            'was_games' => null,
            'was_base' => '',
            'money' => array('balance' => isset($team['balance']) ? $team['balance'] : 0.0, 'max' => (float) $settings['max_owing'],
                'fee' => (float) $settings['game_fee'], 'online' => RSL_Payments::product_id() > 0, 'next' => $snap ? $snap['next'] : null),
            'cutoff' => array('now' => current_time('timestamp'), 'until' => $snap ? $snap['until'] : null),
            'sit' => $snap && isset($snap['sit'][$team['division']]) ? $snap['sit'][$team['division']] : array('in_draw' => 0, 'playing' => 0),
            'rego' => '', 'rego_cost' => '',
            'names' => array(),
            'double_asked' => !empty($team['double']),
            'take_back' => false,
            'links' => array(
                'league' => $league,
                'settings' => $league . '#rsl-emails',
                'fixtures' => $ninfo['season'] === $current && $ninfo['id'] ? RSL_Public_Fixtures::fixtures_url((object) array('night_date' => $ninfo['date'])) : '',
                'about' => RSL_Public::about_url(),
            ),
            'fixtures_on' => RSL_Mail_Texts::enabled('fixtures'),
            // Once the night has started only can't-make-it emails go, so a game added then is never emailed.
            // (RSL_Fixtures::has_started() from the snapshot's first start: no query per reader.)
            'started' => !empty($h['started']) || ($snap && ($snap['night']->night_date < current_time('Y-m-d')
                || ($snap['start'] && current_time('timestamp') >= $snap['start']))),
        );
        if ($key === 'fx_changed') {
            $w = isset($entry['hist'][$flags['was_v']]) ? $entry['hist'][$flags['was_v']] : null;
            $c['was_games'] = $w ? $w['games'] : array();
            $c['was_base'] = $w ? $w['base'] : '';
        }
        $clear = $flags['clear'];
        if ($clear !== null && in_array($key, self::REGO_KEYS, true) && isset($clear[$uid]) && !$clear[$uid]['cleared'] && empty($clear[$uid]['unknown'])) {
            if ($run['offer'] === null) {
                $run['offer'] = RSL_Rego::offer_for($ninfo['season']);
            }
            $c['rego'] = $run['offer']['kind'] === 'none' ? 'rego_none' : 'rego';
            $c['rego_cost'] = $run['offer']['words'];
        }
        if ($captain && $clear !== null) {
            foreach ($team['members'] as $mm) {
                $id = intval($mm->user_id);
                if ($id !== $uid && isset($clear[$id]) && !$clear[$id]['cleared'] && empty($clear[$id]['unknown'])) {
                    $c['names'][] = RSL_Free_Agents::first_name($id, '');
                }
            }
        }
        if ($captain && $key === 'cm_pulled_out' && !empty($team['cant']) && $team['cant']->status === 'active' && $snap && !RSL_Fixtures::has_started($snap['night'])) {
            $c['take_back'] = true;
        }
        return $c;
    }

    // ------------------------------------------------------------------
    // Putting an email together (from a context: the run's, or the screen's sample)
    // ------------------------------------------------------------------

    /** First names, sorted, those without one counted as "1 more" / "2 more". */
    private static function names_words($names) {
        $named = array();
        $more = 0;
        foreach ((array) $names as $n) {
            if (trim((string) $n) === '') {
                $more++;
            } else {
                $named[] = (string) $n;
            }
        }
        sort($named, SORT_NATURAL | SORT_FLAG_CASE);
        if ($more) {
            $named[] = $more . ' more';
        }
        return self::join_words($named);
    }

    /** A game's own values (the game lines and the first-game placeholders). */
    private static function game_values($g) {
        return array('opponent' => (string) $g['opp_name'], 'time' => RSL_Courts::pretty_time($g['start']), 'court' => (string) $g['court'], 'venue' => (string) $g['venue']);
    }

    /** One game as a line: on, off (the other team can't make it), or pulled (the reader's team can't). */
    private static function game_line($g, $values) {
        $key = $g['off'] === 'theirs' ? 'game_line_off' : ($g['off'] === 'mine' ? 'game_line_pulled' : 'game_line');
        return RSL_Mail_Texts::line($key, array_merge($values, self::game_values($g)));
    }

    /**
     * An email from its context: array(subject, body), no greeting or sign-off (RSL_Mail::letter()
     * adds them). The run and the Emails screen's samples both come here.
     */
    public static function compose($key, $c) {
        if ($key === 'ref_jobs_open') {
            return self::compose_jobs($c);
        }
        $money = function ($x) { return RSL_Payments::money($x); };
        $games = (array) $c['games'];
        $on = array_values(array_filter($games, function ($g) { return $g['off'] === ''; }));
        $fee = (float) $c['money']['fee'];
        $night = $c['night'];
        $ts = strtotime($night['date']);
        $h = $c['version'];
        $values = array(
            'first_name' => $c['first_name'],
            'team' => $c['team']['name'],
            'team_page' => (string) $c['team']['url'],
            'league_page' => $c['links']['league'],
            'email_settings' => $c['links']['settings'],
            'fixtures_page' => (string) $c['links']['fixtures'],
            'about_page' => (string) $c['links']['about'],
            'round' => (string) $night['round'],
            'date' => $ts ? date_i18n('l j F', $ts) : '',
            'short_date' => $ts ? date_i18n('D j M', $ts) : '',
            'season' => RSL_Seasons::short_label($night['season']),
            'division' => isset(RSL_Teams::DIVISIONS[$c['team']['division']]) ? RSL_Teams::DIVISIONS[$c['team']['division']] : '',
            'fee' => $money($fee),
            'late_fee' => $money(2 * $fee),
            'game_count' => (string) count($games),
            'games_fees' => $money($fee * count($on)),
            'points' => (string) RSL_Stats::POINTS['played'],
            'note' => (string) $night['note'],
            'teams_in_draw' => (string) $c['sit']['in_draw'],
            'teams_playing' => (string) $c['sit']['playing'],
            'rego_cost' => (string) $c['rego_cost'],
            'names' => self::names_words($c['names']),
        );
        // The first game (in start order): what most emails name.
        $first = $games ? $games[0] : null;
        $values = array_merge($values, $first ? self::game_values($first) : array('opponent' => '', 'time' => '', 'court' => '', 'venue' => ''));
        // The cut-off.
        $until = $c['cutoff']['until'];
        $values['cutoff'] = $until ? RSL_Courts::pretty_time(date('H:i', $until)) . ' ' . date_i18n('l j F', $until) : '';
        // Money.
        $owing = max(0.0, -1 * (float) $c['money']['balance']);
        $next = $c['money']['next'];
        $values['owing'] = $money($owing);
        $values['max_owing'] = $money($c['money']['max']);
        $values['pay_needed'] = $money(self::pay_needed($owing, $c['money']['max']));
        $values['next_round'] = $next ? (string) $next['round'] : '';
        $values['next_date'] = $next ? date_i18n('l j F', strtotime($next['date'])) : '';
        $values['draw_date'] = $next && $next['draw_date'] !== '' ? date_i18n('l j F', strtotime($next['draw_date'])) : '';
        $values['next_draw'] = $next ? RSL_Mail_Texts::line($next['draw_date'] !== '' ? 'next_draw_dated' : 'next_draw_undated', $values) : '';
        // How to pay: never in Left out for owing once the team owes nothing (it stands on its own line there).
        $values['pay_how'] = $key === 'fx_owing' && $owing < 0.005 ? '' : RSL_Mail_Texts::line($c['money']['online'] ? 'pay_online' : 'pay_direct', $values);
        // Lists of games.
        $lines_of = function ($list) use ($values) {
            $out = array();
            foreach ((array) $list as $g) {
                $out[] = self::game_line($g, $values);
            }
            return $out;
        };
        $values['games'] = implode("\n", $lines_of($games));
        $values['still_on'] = self::join_words($lines_of($on));
        $values['off_list'] = self::or_words(array_map(function ($g) { return $g['opp_name'] . ' at ' . RSL_Courts::pretty_time($g['start']); }, $games));
        $values['told_teams'] = self::join_words(isset($h['told']) ? $h['told'] : array());
        $values['late_fee_total'] = $money(isset($h['late_fee']) ? $h['late_fee'] : 0);
        $values['was'] = $c['was_games'] ? implode(' and ', $lines_of($c['was_games'])) : RSL_Mail_Texts::line('was_no_game', $values);
        $values['also_off'] = '';
        $values['back_fees'] = '';
        $values['back_team'] = '';
        $values['now'] = RSL_Mail_Texts::line(self::now_choice($c['base'], $games), $values);

        // What the email is about: the games that went off (game off), or came back (back on).
        $moved = isset($h['moved']) ? (array) $h['moved'] : array();
        if ($key === 'cm_game_off') {
            $went = array();
            foreach ($games as $g) {
                if ($g['off'] === 'theirs' && ($h['kind'] !== 'game_off' || in_array(self::game_key($g), $moved, true))) {
                    $went[] = $g;
                }
            }
            if (!$went) {
                $went = array_values(array_filter($games, function ($g) { return $g['off'] === 'theirs'; }));
            }
            if ($went) {
                $values = array_merge($values, self::game_values($went[0]));
                $also = array();
                foreach (array_slice($went, 1) as $g) {
                    $also[] = RSL_Mail_Texts::line('game_line_off', array_merge($values, self::game_values($g)));
                }
                $values['also_off'] = self::join_words($also);
            }
        }
        if ($key === 'cm_back_on') {
            $back = array();
            foreach ($games as $g) {
                if (in_array(self::game_key($g), $moved, true)) {
                    $back[] = $g;
                }
            }
            if ($back) {
                $values = array_merge($values, self::game_values($back[0]));
            }
            $values['back_fees'] = $money($fee * max(1, count($back)));
            $values['back_team'] = $h['back'] === 'us' ? $c['team']['name'] : ($back ? (string) $back[0]['opp_name'] : '');
            $values['late_fee_total'] = $money(self::announced_late_fee($c['hist'], $h));
        }

        // The lines.
        $L = array();
        $captain = !empty($c['captain']);
        $cut = self::cutoff_choice($c['cutoff']['now'], $until, $night['type'], $captain, (bool) $on);
        if ($cut !== '' && in_array($key, array('fx_game', 'fx_double', 'fx_changed', 'cm_back_on'), true)) {
            $L['cutoff_line'] = RSL_Mail_Texts::line($cut, $values);
        }
        if (in_array($key, self::MONEY_KEYS, true)) {
            $m = self::money_choice($c['money']['balance'], $c['money']['max'], (bool) $next);
            $L['money_line'] = $m !== '' ? RSL_Mail_Texts::line($m, $values) : '';
        }
        if ($key === 'fx_owing') {
            $o = self::owing_choice($owing, $c['money']['max'], (bool) $next);
            $L['owing_line'] = $o !== '' ? RSL_Mail_Texts::line($o, $values) : '';
        }
        if ($key === 'fx_late') {
            $L['next_line'] = RSL_Mail_Texts::line($next ? 'late_next' : 'late_last', $values);
        }
        if (in_array($key, self::REGO_KEYS, true) && $c['rego'] !== '') {
            $L['rego_line'] = RSL_Mail_Texts::line($c['rego'], $values);
        }
        if ($captain && in_array($key, self::CAPTAIN_KEYS, true)) {
            $parts = array();
            if ($c['names']) {
                $parts[] = RSL_Mail_Texts::line('not_cleared', $values);
            }
            if (!empty($c['double_asked']) && count($games) === 1) {
                $parts[] = RSL_Mail_Texts::line('two_asked_one', $values);
            }
            $L['captain_lines'] = implode("\n\n", array_filter($parts, 'strlen'));
        }
        if (in_array($key, array('fx_game', 'fx_double', 'fx_sit'), true) && $values['fixtures_page'] !== '') {
            $L['fixtures_line'] = RSL_Mail_Texts::line('fixtures_line', $values);
        }
        if ($key === 'fx_sit' && $values['about_page'] !== '') {
            $L['about_line'] = RSL_Mail_Texts::line('about_line', $values);
        }
        if (!$captain && in_array($key, self::OPT_OUT_KEYS, true)) {
            $L['opt_out_line'] = RSL_Mail_Texts::line('opt_out', $values);
        }
        if ($key === 'fx_changed') {
            $lead = $h['lead'] === 'back' ? 'back_lead' : ($c['had_earlier'] ? 'changed_lead' : 'changed_lead_opted');
            $L['lead_line'] = RSL_Mail_Texts::line($lead, $values);
            $L['was_line'] = RSL_Mail_Texts::line('was', $values);
        }
        if ($key === 'fx_off' && $values['note'] !== '') {
            $L['note_line'] = RSL_Mail_Texts::line('night_note', $values);
        }
        if ($key === 'cm_game_off') {
            $L['also_off_line'] = $values['also_off'] !== '' ? RSL_Mail_Texts::line('also_off', $values) : '';
            $L['still_on_line'] = $on ? RSL_Mail_Texts::line('still_on', $values) : '';
            $L['another_game_line'] = !empty($c['fixtures_on']) && empty($c['started']) ? RSL_Mail_Texts::line('another_game', $values) : '';
        }
        if ($key === 'cm_pulled_out') {
            $L['told_line'] = !empty($h['told']) ? RSL_Mail_Texts::line('told', $values) : '';
            $late_fee = isset($h['late_fee']) ? (float) $h['late_fee'] : 0.0;
            $L['fee_line'] = RSL_Mail_Texts::line(empty($h['late']) ? 'fee_free' : ($late_fee > 0.001 ? 'fee_late' : (count($games) > 1 ? 'fee_others_first' : 'fee_other_first')), $values);
            $L['take_back_line'] = $captain && !empty($c['take_back']) ? RSL_Mail_Texts::line('take_back', $values) : '';
        }
        if ($key === 'cm_back_on') {
            $L['back_line'] = RSL_Mail_Texts::line($h['back'] === 'us' ? 'back_us' : 'back_them', $values);
            $L['fee_line'] = RSL_Mail_Texts::line($h['back'] === 'us' && self::announced_late_fee($c['hist'], $h) > 0.001 ? 'fee_back_late' : 'fee_back', $values);
        }
        return RSL_Mail_Texts::render($key, $values, $L);
    }

    /** The late fee the latest earlier can't-play version announced (its rows are gone once the can't-make-it is withdrawn). */
    private static function announced_late_fee($hist, $h) {
        $best = 0;
        $fee = 0.0;
        foreach ((array) $hist as $w => $x) {
            if (!is_array($x) || !isset($x['base']) || $x['base'] !== 'pulled_out') {
                continue;
            }
            if ((int) $w >= $best) {
                $best = (int) $w;
                $fee = isset($x['late_fee']) ? (float) $x['late_fee'] : 0.0;
            }
        }
        return $fee;
    }

    /** The ref jobs email from its context. */
    private static function compose_jobs($c) {
        $ts = strtotime($c['date']);
        $values = array(
            'first_name' => $c['first_name'],
            'round' => (string) $c['round'],
            'date' => $ts ? date_i18n('l j F', $ts) : '',
            'short_date' => $ts ? date_i18n('D j M', $ts) : '',
            'season' => RSL_Seasons::short_label($c['season']),
            'ref_jobs_page' => (string) $c['page'],
            'league_page' => (string) $c['league'],
            'email_settings' => (string) $c['league'] . '#rsl-emails',
            'ref_rate' => RSL_Officials::money($c['ref_rate']),
            'supervisor_rate' => RSL_Officials::money($c['supervisor_rate']),
            'max_games' => (string) $c['max_games'],
            'open_count' => (string) $c['open_count'],
            'sup_venues' => self::join_words($c['sup_venues']),
        );
        $venue_lines = array();
        foreach ((array) $c['venues'] as $v) {
            $times = $v['first'] === $v['last'] ? 'at ' . RSL_Courts::pretty_time($v['first'])
                : 'between ' . RSL_Courts::pretty_time($v['first']) . ' and ' . RSL_Courts::pretty_time($v['last']);
            $venue_lines[] = RSL_Mail_Texts::line('jobs_venue', array_merge($values, array('venue' => $v['venue'],
                'games_words' => $v['count'] . ' game' . ($v['count'] === 1 ? '' : 's'), 'times' => $times)));
        }
        $values['venue_lines'] = implode("\n", $venue_lines);
        $L = array();
        $ref = !empty($c['is_ref']) && $c['open_count'] > 0;
        $sup = !empty($c['is_sup']) && $c['sup_venues'];
        $L['ref_jobs_line'] = $ref ? RSL_Mail_Texts::line('jobs_ref', $values) : '';
        $L['supervisor_jobs_line'] = $sup ? RSL_Mail_Texts::line('jobs_supervisor', $values) : '';
        $L['jobs_none_line'] = !$ref && !$sup ? RSL_Mail_Texts::line('jobs_none', $values) : '';
        $L['jobs_opt_out_line'] = RSL_Mail_Texts::line('jobs_opt_out', $values);
        return RSL_Mail_Texts::render('ref_jobs_open', $values, $L);
    }

    // ------------------------------------------------------------------
    // Ref jobs open
    // ------------------------------------------------------------------

    /**
     * Every approved referee and every supervisor (club decision 5), once a night, when the night's
     * season is the current one (the Ref Jobs page shows the current season only; until then it
     * waits, jobs_wait). Someone with nothing open for them is told so, never that jobs are open.
     */
    private static function jobs_pass($night, &$state, $snap, &$run) {
        $id = intval($night->id);
        if (!RSL_Mail_Texts::enabled('ref_jobs')) {
            $state['jobs'] = 'off';
            self::save_state($id, $state);
            self::ask_update($id, function ($e) {
                if ($e === null) {
                    return null;
                }
                $e['jobs_wait'] = false; // never sent for this night now: the catch-up stops looking at it
                $e['jobs_redo'] = false;
                return $e;
            });
            return;
        }
        if ($night->season !== RSL_Seasons::current()) {
            $state['jobs'] = 'wait';
            self::save_state($id, $state);
            self::ask_update($id, function ($e) {
                if ($e === null) {
                    return null;
                }
                $e['jobs_wait'] = true;
                return $e;
            });
            return;
        }
        $jobs = RSL_Officials::jobs_for_night($id);
        $venues = array();
        $open = 0;
        $sup = array();
        foreach ($snap['rows'] as $g) {
            $vid = intval($g->venue_id);
            if (!isset($venues[$vid])) {
                $venues[$vid] = array('venue' => (string) $g->venue_name, 'count' => 0, 'first' => '', 'last' => '');
                if (!isset($jobs['supervisor'][$vid])) {
                    $sup[] = (string) $g->venue_name;
                }
            }
            if (!isset($jobs['ref'][intval($g->id)]) && RSL_Officials::open_to_refs($g)) {
                $start = RSL_Courts::hm($g->start_time);
                $open++;
                $venues[$vid]['count']++;
                $venues[$vid]['first'] = $venues[$vid]['first'] === '' || $start < $venues[$vid]['first'] ? $start : $venues[$vid]['first'];
                $venues[$vid]['last'] = $start > $venues[$vid]['last'] ? $start : $venues[$vid]['last'];
            }
        }
        $venues = array_values(array_filter($venues, function ($v) { return $v['count'] > 0; }));
        $people = array();
        foreach (RSL_Officials::people() as $p) {
            if ($p->ref === 'approved' || intval($p->supervisor) === 1) {
                $people[intval($p->user_id)] = $p;
            }
        }
        $off = RSL_Players::jobs_off_map(array_keys($people));
        $s = RSL_Officials::settings();
        $labels = RSL_Fixtures::round_labels($night->season);
        foreach ($people as $uid => $p) {
            if (!empty($off[$uid])) {
                continue;
            }
            $mail = self::compose_jobs(array(
                'first_name' => RSL_Free_Agents::first_name($uid), 'round' => isset($labels[$id]) ? $labels[$id] : $state['label'],
                'date' => $night->night_date, 'season' => $night->season, 'page' => RSL_Ref_Page::url($night), 'league' => RSL_Portal::url(),
                'ref_rate' => $s['ref_rate'], 'supervisor_rate' => $s['supervisor_rate'], 'max_games' => $s['max_games'],
                'open_count' => $open, 'venues' => $venues, 'sup_venues' => $sup,
                'is_ref' => $p->ref === 'approved', 'is_sup' => intval($p->supervisor) === 1,
            ));
            RSL_Mail::letter($uid, $mail['subject'], $mail['body'], 'jobs:' . $id . ':' . $uid, RSL_Mail::PRIORITY_BULK);
        }
        $state['jobs'] = 'done';
        self::save_state($id, $state);
        self::ask_update($id, function ($e) {
            if ($e === null) {
                return null;
            }
            $e['jobs_wait'] = false;
            return $e;
        });
    }

    // ------------------------------------------------------------------
    // The catch-up and pruning
    // ------------------------------------------------------------------

    /**
     * From every outbox run and the hourly job: a night whose run is overdue by a minute with no
     * event scheduled (an event lost when another request saved the cron option from an older
     * copy), and a night whose ref jobs email waits for its season to become the current one.
     * Never inside a run, never while held; stops when the request's time is nearly up.
     */
    public static function catch_up() {
        if (self::$busy || self::$catching || self::held()) {
            return;
        }
        self::$catching = true;
        try {
            $start = microtime(true);
            $current = RSL_Seasons::current();
            // A test lifts the hold for a moment and narrows this to its own nights (never another night's run).
            $asks = (array) apply_filters('rsl_fixture_mail_catch_up', self::asks());
            foreach ($asks as $id => $e) {
                $e = self::entry($e);
                if (RSL_Mail::time_left($start, self::RUN_SECONDS) < 5) {
                    break;
                }
                $go = false;
                if ((int) $e['due'] > 0 && (int) $e['due'] <= time() - 60 && !wp_next_scheduled(self::HOOK, array(intval($id)))) {
                    $go = true;
                } elseif (!empty($e['jobs_wait']) && $e['season'] === $current) {
                    $night = RSL_Courts::get_night($id);
                    $go = $night && RSL_Fixtures::is_published($night) && !RSL_Fixtures::has_started($night);
                }
                if ($go) {
                    self::run($id);
                }
            }
        } finally {
            self::$catching = false;
        }
    }

    /** The hourly job: the catch-up, then nights more than KEEP_DAYS gone are forgotten. */
    public static function hourly() {
        self::catch_up();
        $before = date('Y-m-d', strtotime(current_time('Y-m-d') . ' -' . self::KEEP_DAYS . ' days'));
        foreach (self::asks() as $id => $e) {
            if ($e['date'] !== '' && $e['date'] < $before) {
                self::forget($id);
            }
        }
    }

    // ------------------------------------------------------------------
    // Can't make it: what will happen, in words (the league contacts' notice, the team page, the flash)
    // ------------------------------------------------------------------

    /**
     * What a can't-make-it pressed now leads to: on (the emails are switched on and the night is
     * followed), wait (the take-back window in seconds: to not_before in the 15 minutes after
     * Publish), told (the opponents a run would email that the game is off: their game with the
     * team is on, their own can't-make-it isn't live, and it starts after the window ends) and own
     * (the team has a game starting after the window ends, so its players are emailed).
     */
    public static function cant_make_plan($night, $team_id) {
        $out = array('on' => false, 'wait' => 0, 'told' => array(), 'own' => false);
        if (!$night || !RSL_Mail_Texts::enabled('cant_make')) {
            return $out;
        }
        $e = self::ask($night->id);
        if ($e === null) {
            return $out;
        }
        $games = RSL_Fixtures::games_for_night($night->id);
        $first = null;
        foreach ($games as $g) {
            $t = RSL_Courts::hm($g->start_time);
            $first = $first === null || $t < $first ? $t : $first;
        }
        $start_local = $first ? strtotime($night->night_date . ' ' . $first) : null;
        $now = time();
        $now_local = current_time('timestamp');
        $wait = max($now + self::delay_for('cant_make', $start_local, $now_local), (int) $e['not_before']) - $now;
        $ends_local = $now_local + $wait;
        // A night that has started by the end of the wait gets the started-night pass, which emails
        // only teams already emailed about the night (told v in its state): a night whose first
        // emails never went (published just before the start, or no page views to run them) emails
        // nobody, and the league contacts' notice keeps its old line.
        $started = $night->night_date < current_time('Y-m-d') || ($start_local !== null && $start_local <= $ends_local);
        $state = $started ? self::state($night->id) : null;
        $told_v = function ($tid) use ($state) {
            return $state && isset($state['teams'][$tid]) && $state['teams'][$tid]['told'] === 'v';
        };
        if ($started && !$told_v(intval($team_id))) {
            return $out;
        }
        $cant = RSL_Requests::for_night($night->id, 'cant_make', array('active', 'handled'));
        $told = array();
        $own = false;
        foreach ($games as $g) {
            $home = intval($g->home_team_id);
            $away = intval($g->away_team_id);
            if (intval($team_id) !== $home && intval($team_id) !== $away) {
                continue;
            }
            if (strtotime($night->night_date . ' ' . RSL_Courts::hm($g->start_time)) <= $ends_local) {
                continue;
            }
            $own = true;
            $opp = intval($team_id) === $home ? $away : $home;
            $name = intval($team_id) === $home ? $g->away_name : $g->home_name;
            if (!isset($cant[$opp]) && !in_array($name, $told, true) && (!$started || $told_v($opp))) {
                $told[] = (string) $name;
            }
        }
        return array('on' => true, 'wait' => $wait, 'told' => $told, 'own' => $own);
    }

    /** The take-back window in seconds (0 when the emails don't follow this night). */
    public static function cant_make_wait($night) {
        return self::cant_make_plan($night, 0)['wait'];
    }

    /** The opponents a can't-make-it pressed now would have emailed that the game is off. */
    public static function cant_make_told($night, $team_id) {
        return self::cant_make_plan($night, $team_id)['told'];
    }

    /** The team page's confirm sentence: who is emailed unless the captain takes it back, or ''. */
    public static function cant_make_confirm_words($night, $team_id) {
        $p = self::cant_make_plan($night, $team_id);
        if (!$p['on'] || !$p['told']) {
            return '';
        }
        return self::join_words($p['told']) . (count($p['told']) === 1 ? ' is' : ' are') . ' emailed that the game is off unless you press We can make it after all within '
            . self::wait_words($p['wait']) . '.';
    }

    /** The captain's flash after the press, before the fee sentence ('' with the emails off, or nothing to email). */
    public static function cant_make_flash_words($night, $team_id) {
        $p = self::cant_make_plan($night, $team_id);
        if (!$p['on'] || !$p['own']) {
            return '';
        }
        return 'Unless you press We can make it after all within ' . self::wait_words($p['wait']) . ', your players are emailed that the team can\'t play'
            . ($p['told'] ? ', and ' . self::join_words($p['told']) . (count($p['told']) === 1 ? ' is' : ' are') . ' emailed that the game is off' : '') . '.';
    }

    /** The league contacts' notice line ('' keeps the old line). */
    public static function cant_make_notice_words($night, $team) {
        $p = self::cant_make_plan($night, $team->id);
        if (!$p['on'] || !$p['own']) {
            return '';
        }
        return 'Unless ' . $team->name . ' takes it back within ' . self::wait_words($p['wait']) . ', its players are emailed that it can\'t play'
            . ($p['told'] ? ', and ' . self::join_words($p['told']) . (count($p['told']) === 1 ? ' is' : ' are') . ' emailed that the game is off' : '')
            . '. Mark it handled on Social League > Fixtures once it\'s sorted:';
    }

    // ------------------------------------------------------------------
    // Admin notices and status lines
    // ------------------------------------------------------------------

    /** Appended to the Fixtures screen's publish / unpublish notice. */
    public static function publish_notice($night, $publish, $called_off = false) {
        $night = RSL_Courts::get_night(is_object($night) ? $night->id : $night);
        if (!$night) {
            return '';
        }
        $e = self::ask($night->id);
        $fx_on = RSL_Mail_Texts::enabled('fixtures');
        $words = array();
        if ($publish) {
            if ($e === null) {
                return '';
            }
            $due = (int) ($e['due'] ?: $e['not_before']);
            $time = wp_date('g:ia', $due);
            $start_local = RSL_Officials::night_start($night);
            if ($start_local !== null && $start_local <= $due + (current_time('timestamp') - time())) {
                return 'The night starts before the emails would go, so nobody is emailed about it.';
            }
            $state = self::state($night->id);
            if (!$fx_on) {
                $words[] = 'Weekly fixtures emails are switched off (Social League > Emails), so players aren\'t emailed.';
            } elseif (self::emailed($night->id)) {
                $words[] = 'From ' . $time . ' (15 minutes from now), teams whose games changed since their last email are told what changed.';
                $redoing = false;
                foreach ($state['teams'] as $t) {
                    $redoing = $redoing || $t['told'] === 'redoing';
                }
                if ($redoing) {
                    $words[] = 'Teams told the fixtures were being changed hear whether theirs did.';
                }
                if ((int) $e['swept_rows'] > 0) {
                    $words[] = 'Players who hadn\'t been sent the first email before Unpublish get it then.';
                }
            } else {
                $words[] = 'Players\' emails are made from ' . $time . ' (15 minutes from now) and sent in batches after that. Unpublish before then and nobody is emailed.';
            }
            $labels = RSL_Fixtures::round_labels($night->season);
            foreach (RSL_Courts::nights($night->season) as $n) {
                if (intval($n->id) !== intval($night->id) && $n->type === 'regular' && RSL_Fixtures::is_published($n) && !RSL_Fixtures::has_started($n)) {
                    $words[] = $labels[$n->id] . ' is published too, so each player gets an email for each night.';
                    break;
                }
            }
            if ((!$state || in_array($state['jobs'], array('', 'wait'), true)) && RSL_Mail_Texts::enabled('ref_jobs')) {
                $words[] = $night->season === RSL_Seasons::current()
                    ? 'Refs and court supervisors get their email at the same time.'
                    : 'The ref jobs email waits until ' . RSL_Seasons::short_label($night->season) . ' is the current season (Social League > Teams), because the Ref Jobs page shows the current season only.';
            }
            return implode(' ', $words);
        }
        if ($called_off && RSL_Fixtures::has_started($night)) {
            return 'Nobody is emailed about a night that has started.';
        }
        $sent = 0;
        foreach (RSL_Mail::keys_like('fx:' . intval($night->id) . ':') as $was_sent) {
            $sent += $was_sent ? 1 : 0;
        }
        $emails = $sent === 1 ? '1 email about this night has gone out.' : $sent . ' emails about this night have gone out.';
        if (!self::emailed($night->id)) {
            return $sent > 0 ? $emails : 'Nobody had been emailed yet, so nobody is.';
        }
        if ($sent === 0) {
            return 'The emails about this night hadn\'t gone yet. They are taken out of the queue (a few may go before that happens), and they go again only if the night is published again.';
        }
        if (!$fx_on) {
            return $emails . ' Weekly fixtures emails are switched off now, so those players aren\'t told it was taken down.';
        }
        $at = $e && (int) $e['pulled_since'] > 0 ? (int) $e['pulled_since'] + self::PULLED_DELAY : time() + self::PULLED_DELAY;
        return $emails . ' The rest are taken out of the queue; a few may go before that happens. If the night isn\'t published again by ' . wp_date('g:ia', $at)
            . ' (an hour from now), the players already emailed are told the fixtures are being changed. If it won\'t go ahead, clear it and make it a bye in Courts & Nights: they\'re then told it\'s off.';
    }

    /** One line under the Fixtures screen's night heading ('' when there's nothing to say). */
    public static function status_line($night) {
        if (!$night) {
            return '';
        }
        $e = self::ask($night->id);
        if ($e === null) {
            return '';
        }
        $published = RSL_Fixtures::is_published($night);
        $fx_on = RSL_Mail_Texts::enabled('fixtures');
        $state = self::state($night->id);
        if (!$published && (int) $e['pulled_since'] > 0 && $fx_on && $night->type !== 'bye') {
            $redoing = false;
            foreach ($state ? $state['teams'] : array() as $t) {
                $redoing = $redoing || $t['told'] === 'redoing';
            }
            if (!$redoing) {
                return 'Players emailed about this night are told from ' . wp_date('g:ia', (int) $e['pulled_since'] + self::PULLED_DELAY)
                    . ' that the fixtures are being changed, unless it\'s published again first.';
            }
        }
        $people = array();
        $rows = 0;
        $sent = 0;
        foreach (RSL_Mail::keys_like('fx:' . intval($night->id) . ':') as $key => $was_sent) {
            $p = explode(':', $key);
            if (count($p) === 5) {
                $people[intval($p[4])] = true;
            }
            $rows++;
            $sent += $was_sent ? 1 : 0;
        }
        if ($people) {
            $when = 0;
            foreach ($state ? $state['teams'] : array() as $t) {
                foreach ((array) $t['hist'] as $h) {
                    if (empty($h['quiet']) && $h['kind'] !== 'first' && (int) $h['at'] > $when) {
                        $when = (int) $h['at'];
                    }
                }
            }
            // Each count says what it counts: after a change someone has two emails about the night.
            return 'Emails about this night: ' . $rows . ' to ' . count($people) . ' ' . (count($people) === 1 ? 'person' : 'people') . ', ' . $sent . ' sent so far'
                . ($when ? ', last change emailed ' . wp_date('j M g:ia', $when) : '') . '.';
        }
        if ($published && !$fx_on) {
            return 'Weekly fixtures emails are switched off (Social League > Emails).';
        }
        if ($published && (int) $e['due'] > 0 && (!$state || empty($state['teams']))) {
            return 'Players\' emails are made from ' . wp_date('g:ia', (int) $e['due']) . '.';
        }
        return '';
    }

    /** Courts & Nights' notice after a night's type changed ('' unless it is now a bye that was emailed). */
    public static function type_notice($night_id) {
        $night = RSL_Courts::get_night($night_id);
        $e = self::ask($night_id);
        if (!$night || $night->type !== 'bye' || $e === null || !self::emailed($night_id) || !RSL_Mail_Texts::enabled('fixtures')) {
            return '';
        }
        return 'Teams already emailed about this night are emailed that it\'s off. Change it back before ' . wp_date('g:ia', (int) $e['due'])
            . ' (5 minutes from now) and nobody is.';
    }

    /** Courts & Nights' notice after saving the season's dates, when a removed night had been emailed. */
    public static function deleted_words() {
        return self::$deleted_told ? 'Teams emailed about a removed night are emailed that there are no games that night.' : '';
    }

    // ------------------------------------------------------------------
    // Samples (the Emails screen's previews and test sends): made-up data, no member, no real team
    // ------------------------------------------------------------------

    /** One sample email: array(subject, body) without the greeting, or null for an unknown key or shape. */
    public static function sample_email($key, $shape) {
        $c = self::sample_context($key, $shape);
        return $c === null ? null : self::compose($key, $c);
    }

    /**
     * The made-up context of one sample (compose()'s input): team Block Party, opponents Dig Deep
     * and Set Point, Court 2 and Court 4 at Example Sports Centre, 7pm and 8pm, the next Sunday,
     * Round 3, Ranked, the current season; money and the cut-off from the live settings (owing
     * twice the game fee, so the over-the-limit line shows). The Player shape isn't cleared and
     * owes over the limit; the Captain shape has a teammate not cleared and asked for two games.
     */
    public static function sample_context($key, $shape) {
        $shapes = RSL_Mail_Texts::shapes($key);
        if (!isset($shapes[$shape])) {
            return null;
        }
        $season = RSL_Seasons::current();
        $settings = RSL_Payments::settings();
        $fee = (float) $settings['game_fee'];
        $today = current_time('Y-m-d');
        $date = date('Y-m-d', strtotime($today . ' +' . ((7 - intval(date('w', strtotime($today)))) % 7 ?: 7) . ' days'));
        $next = date('Y-m-d', strtotime($date . ' +7 days'));
        $league = RSL_Portal::url();
        if ($key === 'ref_jobs_open') {
            $s = RSL_Officials::settings();
            return array(
                'first_name' => 'Alex', 'round' => 'Round 3', 'date' => $date, 'season' => $season,
                'page' => RSL_Ref_Page::url(), 'league' => $league,
                'ref_rate' => $s['ref_rate'], 'supervisor_rate' => $s['supervisor_rate'], 'max_games' => $s['max_games'],
                'open_count' => $shape === 'none' ? 0 : 3,
                'venues' => $shape === 'none' ? array() : array(array('venue' => 'Example Sports Centre', 'count' => 3, 'first' => '19:00', 'last' => '21:00')),
                'sup_venues' => $shape === 'both' ? array('Example Sports Centre') : array(),
                'is_ref' => true, 'is_sup' => $shape === 'both',
            );
        }
        $g1 = array('start' => '19:00', 'court_id' => 2, 'court' => 'Court 2', 'venue_id' => 1, 'venue' => 'Example Sports Centre', 'opp' => 2, 'opp_name' => 'Dig Deep', 'off' => '');
        $g2 = array('start' => '20:00', 'court_id' => 4, 'court' => 'Court 4', 'venue_id' => 1, 'venue' => 'Example Sports Centre', 'opp' => 3, 'opp_name' => 'Set Point', 'off' => '');
        $bases = array('fx_game' => 'game', 'fx_double' => 'double', 'fx_sit' => 'sit', 'fx_week_off' => 'week_off', 'fx_owing' => 'owing', 'fx_late' => 'late',
            'fx_no_games' => 'no_games', 'cm_out' => 'out', 'fx_changed' => 'game', 'fx_redoing' => 'game', 'fx_back_same' => 'game', 'fx_off' => 'game',
            'cm_game_off' => 'game_off', 'cm_pulled_out' => 'pulled_out', 'cm_back_on' => 'game');
        $base = isset($bases[$key]) ? $bases[$key] : 'game';
        $games = array();
        if ($base === 'game') {
            $games = array($g1);
        } elseif ($base === 'double') {
            $games = array($g1, $g2);
        } elseif ($base === 'game_off') {
            $g1['off'] = 'theirs';
            $games = array($g1, $g2);
        } elseif ($base === 'pulled_out') {
            $g1['off'] = 'mine';
            $games = array($g1);
        }
        $h = self::hist_entry('first', array('base' => $base, 'games' => $games), false, array());
        $hist = array(1 => $h);
        if ($key === 'cm_game_off') {
            $h['kind'] = 'game_off';
            $h['moved'] = array(self::game_key($g1));
        } elseif ($key === 'cm_pulled_out') {
            $h['late'] = 1;
            $h['late_fee'] = 2 * $fee;
            $h['told'] = array('Dig Deep');
        } elseif ($key === 'cm_back_on') {
            $h['kind'] = 'back_on';
            $h['back'] = $shape === 'us' ? 'us' : 'them';
            $h['moved'] = array(self::game_key($g1));
            if ($shape === 'us') {
                $hist[1] = array_merge($h, array('kind' => 'pulled_out', 'base' => 'pulled_out', 'late' => 1, 'late_fee' => 2 * $fee));
            }
        } elseif ($key === 'fx_changed') {
            $h['kind'] = 'changed';
            $h['lead'] = 'changed';
        }
        $hist[2] = $h;
        $captain = $shape === 'captain';
        $offer = RSL_Rego::offer_for($season);
        $c = array(
            'first_name' => 'Alex', 'captain' => $captain, 'opted_out' => false, 'had_earlier' => true,
            'team' => array('name' => 'Block Party', 'division' => 'ranked', 'url' => RSL_Public::team_url((object) array('slug' => 'block-party', 'season' => $season))),
            'night' => array('id' => 0, 'season' => $season, 'date' => $date, 'type' => 'regular', 'note' => $key === 'fx_off' ? 'Courts closed for a school event' : '', 'round' => 'Round 3'),
            'games' => $games, 'base' => $base, 'version' => $h, 'hist' => $hist,
            'was_games' => $key === 'fx_changed' ? array($g2) : null, 'was_base' => 'game',
            'money' => array('balance' => -2 * $fee, 'max' => (float) $settings['max_owing'], 'fee' => $fee, 'online' => RSL_Payments::product_id() > 0,
                'next' => array('night_id' => 0, 'date' => $next, 'draw_date' => date('Y-m-d', strtotime($next . ' -6 days')), 'round' => 'Round 4')),
            'cutoff' => array('now' => current_time('timestamp'), 'until' => strtotime($date . ' 19:00') - $settings['free_cancel_hours'] * HOUR_IN_SECONDS),
            'sit' => array('in_draw' => 9, 'playing' => 8),
            'rego' => $captain ? '' : ($offer['kind'] === 'none' ? 'rego_none' : 'rego'),
            'rego_cost' => $offer['words'] !== '' ? $offer['words'] : '$15 for 2026 Post-season or $40 for 12 months',
            'names' => $captain ? array('Sam', 'Priya') : array(),
            'double_asked' => $captain, 'take_back' => $captain,
            'links' => array('league' => $league, 'settings' => $league . '#rsl-emails',
                'fixtures' => RSL_Public_Fixtures::fixtures_url((object) array('night_date' => $date)), 'about' => RSL_Public::about_url()),
            'fixtures_on' => true,
        );
        return $c;
    }
}
