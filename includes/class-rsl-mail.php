<?php
/**
 * Queued email. Anything that can go to many people at once (placement
 * confirmations, request and invite updates, the fixtures emails) is queued
 * here and sent in small batches by cron, so one click never tries to send a
 * hundred emails inside a page load. Each message has a dedupe key (UNIQUE):
 * queueing the same message twice does nothing, so actions are safe to repeat.
 *
 * Stored as plain text. Sent in the club's email look (the Club Manager's
 * TeamOversight_Email) when it's there, else as plain text; send_now() is
 * the one send path, also used by the few emails sent straight away, which
 * send_logged() keeps here too (0.27.0). Sent rows are pruned after KEEP_DAYS.
 *
 * The sent emails log (0.27.0, club request 16 Nov 2026: league admins can't
 * see the club's sent mail, and copying them into every email would bury
 * them): every league email is a row here, so Social League → Sent emails
 * (RSL_Admin_Email_Log) can list them. log() is its query, kind_of() names
 * each row's kind from the start of its dedupe key (KINDS).
 *
 * Sending order (0.24.0, schema 15): a row's priority (PRIORITY_URGENT for an
 * email that changes what a team was told, PRIORITY_BULK for players' weekly
 * fixtures emails and the ref jobs email, PRIORITY_NORMAL for the rest) goes
 * first, then the order queued. One drain at a time per site (lock_name(),
 * which withdraw_unsent() shares, so a row being sent is never withdrawn), and
 * every drain keeps to a time budget, capped under WP-cron by the request's
 * age (time_left()): one WP-cron request runs every due event back to back.
 *
 * Copies to a member's extra addresses (0.28.0, club request, 7 Dec 2026): the club look's headers
 * carry COPIES_HEADER on mail to a player or captain, never on the league contacts' mail or an
 * Emails screen test, and the Club Manager (2.0.5) sends each extra address on that account its
 * own copy. The plain wp_mail() path asks for none. Only mail to an account asks (copies_allowed():
 * a row queued to an account whose email it still is; never one queued by address alone), and
 * never an email with another person's contact details (club decision, 7 Dec 2026: queue(),
 * letter() and send_logged() take $copies false, kept on the row as outbox.copies, schema 17).
 */

if (!defined('ABSPATH')) {
    exit;
}

class RSL_Mail {

    const BATCH = 25;
    const MAX_ATTEMPTS = 3;
    /** Sent rows are kept this long (0.27.0: a whole season for the log, the longest being 12 weeks; 30 before). */
    const KEEP_DAYS = 90;
    const SEND_HOOK = 'rsl_send_outbox';

    /**
     * The log's kinds (0.27.0): kind => array(label, the dedupe key starts that make it). A key
     * with none of these starts is KIND_OTHER. A new email's key starts with one of these, or a
     * new kind goes here.
     */
    const KINDS = array(
        'fixtures' => array('Fixtures', array('fx:')),
        'jobs' => array('Ref jobs', array('jobs:')),
        'applications' => array('Team applications', array('sent:approval:')),
        'joining' => array('Invites, joining and leaving', array('inv:', 'inv-ok:', 'rollinv:', 'req:', 'req-ok:', 'req-no:', 'req-exp:', 'admin-place:', 'removed:', 'sent:invite:')),
        'free_agents' => array('Free agents and placement', array('fa-joined:', 'optout:', 'deadline:', 'placed:', 'placed-team:', 'newcap:', 'unplaced:')),
        'cant_make' => array('Can\'t make it, to the league contacts', array('sent:cant_make:')),
    );
    const KIND_OTHER = 'other';
    /** The log's statuses (log(): status). */
    const STATUSES = array('waiting' => 'Waiting to send', 'sent' => 'Sent', 'failed' => 'Failed');
    const LOG_PER_PAGE = 50;
    /** The longest search the log takes (characters). */
    const SEARCH_MAX = 100;

    /** Sending order (schema 15's outbox.priority): higher first, then the order queued. */
    const PRIORITY_BULK = -1;
    const PRIORITY_NORMAL = 0;
    const PRIORITY_URGENT = 1;
    /** A drain's own budget in seconds (filter rsl_mail_drain_seconds, for the tests). */
    const DRAIN_SECONDS = 20;
    /** Under WP-cron, no job here works past this many seconds of the request's age. */
    const REQUEST_SECONDS = 20;
    /** The most a send run (run_outbox()) sends. */
    const RUN_MAX = 100;
    /** The outbox lock's name starts with this; the site hash follows (lock_name()). */
    const LOCK_PREFIX = 'rsl_outbox_';
    /**
     * A mail outage (0.24.0 review): two failed sends in a row stop the drain, and no drain sends
     * until this option's 'until' (n: outages in a row), BACKOFF_FIRST seconds after the first,
     * doubling up to BACKOFF_MAX; a send that works clears it. So an outage while a night's emails
     * go costs each waiting row at most one attempt per wait, not all of MAX_ATTEMPTS in a minute.
     */
    const BACKOFF_OPTION = 'rsl_mail_backoff';
    const BACKOFF_FIRST = 120;
    const BACKOFF_MAX = 3600;

    /** Shown above the heading in the club look. */
    const PROGRAM = 'Reds Social League';
    /** Dropped from the start of a subject for the heading. */
    const SUBJECT_PREFIX = '[Social League] ';
    /** A "Label:" line longer than this stays as text above the button. */
    const BUTTON_LABEL_MAX = 40;
    const PREHEADER_MAX = 120;
    /**
     * Asks the Club Manager's TeamOversight_Email::send() to copy the email to the extra addresses
     * of the account it goes to (0.28.0). send() strips it before the email goes.
     */
    const COPIES_HEADER = 'X-MURVC-Copies: member';

    /** The last send_now() failure message, for the outbox row ('' after a success). */
    private static $last_error = '';
    /** The send_now() call's own recipients, lower-cased: note_failure() records only their failures, never a copy's. */
    private static $main_to = array();

    /**
     * Queue one email. $to is a user id or an email address. Returns the row
     * id, 0 when it was already queued (same dedupe key), or WP_Error.
     * $priority (PRIORITY_*) and $copies (0.28.0: false for an email with
     * another person's contact details, which is never copied) are written
     * only once the schema has their columns; a row without copies is never
     * copied. Only a row queued to an account (a user id) is ever copied.
     */
    public static function queue($to, $subject, $body, $dedupe, $priority = self::PRIORITY_NORMAL, $copies = true) {
        global $wpdb;
        $user_id = null;
        if (is_numeric($to)) {
            $user = get_userdata(intval($to));
            if (!$user) {
                return new WP_Error('rsl_mail_user', 'No account to email.');
            }
            $user_id = (int) $user->ID;
            $email = $user->user_email;
        } else {
            $email = sanitize_email($to);
        }
        if (!$email || !is_email($email)) {
            return new WP_Error('rsl_mail_email', 'No email address to send to.');
        }
        $dedupe = (string) $dedupe;
        if ($dedupe === '') {
            $dedupe = 'once:' . wp_generate_uuid4();
        }
        if (strlen($dedupe) > 120) {
            $dedupe = substr($dedupe, 0, 80) . ':' . md5($dedupe);
        }
        if (RSL_Database::schema_current()) {
            $done = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO " . RSL_Database::table('outbox') . " (user_id, to_email, subject, body, dedupe, priority, copies, created_at) VALUES (%d, %s, %s, %s, %s, %d, %d, %s)",
                (int) $user_id, $email, wp_strip_all_tags(substr($subject, 0, 255)), $body, $dedupe, max(-1, min(1, intval($priority))), $copies ? 1 : 0, current_time('mysql')
            ));
        } else {
            $done = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO " . RSL_Database::table('outbox') . " (user_id, to_email, subject, body, dedupe, created_at) VALUES (%d, %s, %s, %s, %s, %s)",
                (int) $user_id, $email, wp_strip_all_tags(substr($subject, 0, 255)), $body, $dedupe, current_time('mysql')
            ));
        }
        if (!$done) {
            return 0;
        }
        self::schedule_send();
        return (int) $wpdb->insert_id;
    }

    /** Make sure a send run is on its way (soon, not inside this request). */
    public static function schedule_send($delay = 0) {
        if (!wp_next_scheduled(self::SEND_HOOK)) {
            wp_schedule_single_event(time() + max(0, intval($delay)), self::SEND_HOOK);
        }
    }

    /**
     * Send up to $limit waiting emails, highest priority first, then oldest. One drain at a time
     * per site: one that finds the outbox lock taken (another drain sending, or a fixtures run
     * withdrawing rows) sends nothing and schedules the send run 30 s on (WP-cron removed this
     * event before running it, and nothing else would put it back before the hourly job). Each row
     * is claimed (attempts + 1) before sending. It stops claiming once its time budget
     * (DRAIN_SECONDS, capped under WP-cron by the request's age: time_left()) is under a second,
     * checked after each send, so a drain that starts sends at least one row; one started in a
     * WP-cron request whose budget is already spent claims nothing. Two failed sends in a row stop
     * it and start an outage wait (BACKOFF_OPTION), during which no drain claims anything. Returns
     * array(sent, failed). Schedules another run 30 s on while mail waits (at the wait's end in an
     * outage).
     */
    public static function drain($limit = self::BATCH) {
        global $wpdb;
        $start = microtime(true);
        $budget = (float) apply_filters('rsl_mail_drain_seconds', self::DRAIN_SECONDS);
        if (function_exists('wp_doing_cron') && wp_doing_cron() && self::time_left($start, $budget) < 1) {
            self::schedule_send(30);
            return array(0, 0);
        }
        $backoff = self::backoff();
        if ($backoff['until'] > time()) {
            // An outage: nothing is tried until the wait is over.
            self::schedule_send($backoff['until'] - time());
            return array(0, 0);
        }
        $lock = self::lock_name();
        $got = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock));
        if ($got === '0') {
            self::schedule_send(30);
            return array(0, 0);
        }
        // (A database without locks returns NULL: carry on, the claims still stop doubles.)
        $table = RSL_Database::table('outbox');
        $sent = 0;
        $failed = 0;
        $in_a_row = 0;
        $outage = false;
        try {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM $table WHERE sent_at IS NULL AND attempts < %d ORDER BY " . (RSL_Database::schema_current() ? 'priority DESC, id' : 'id') . " LIMIT %d",
                self::MAX_ATTEMPTS, max(1, intval($limit))
            ));
            foreach ($rows as $row) {
                $claimed = $wpdb->query($wpdb->prepare(
                    "UPDATE $table SET attempts = attempts + 1 WHERE id = %d AND sent_at IS NULL AND attempts = %d",
                    $row->id, $row->attempts
                ));
                if (!$claimed) {
                    continue;
                }
                // Copies (0.28.0) only for a row marked for them, queued to an account whose email it still is.
                $copies = !empty($row->copies) && self::copies_allowed($row->to_email, isset($row->user_id) ? $row->user_id : 0);
                if (self::send_now($row->to_email, $row->subject, $row->body, $copies)) {
                    $wpdb->update($table, array('sent_at' => current_time('mysql'), 'last_error' => ''), array('id' => $row->id));
                    $sent++;
                    $in_a_row = 0;
                } else {
                    $wpdb->update($table, array('last_error' => substr(self::$last_error !== '' ? self::$last_error : 'wp_mail returned false', 0, 255)), array('id' => $row->id));
                    $failed++;
                    $in_a_row++;
                    if ($in_a_row >= 2) {
                        $outage = true; // one bad address fails alone; two in a row look like the mail service
                        break;
                    }
                }
                if (self::time_left($start, $budget) < 1) {
                    break;
                }
            }
        } finally {
            if ($got === '1') {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
        if ($outage) {
            $n = $backoff['n'] + 1;
            $wait = (int) min(self::BACKOFF_MAX, self::BACKOFF_FIRST * pow(2, min(10, $n - 1)));
            update_option(self::BACKOFF_OPTION, array('until' => time() + $wait, 'n' => $n), false);
            self::schedule_send($wait);
        } elseif ($sent > 0 && $backoff['n'] > 0) {
            delete_option(self::BACKOFF_OPTION);
        }
        if (self::counts()['queued'] > 0) {
            self::schedule_send(30);
        }
        return array($sent, $failed);
    }

    /** The outage wait as stored: array(until, n); none is until 0, n 0. */
    public static function backoff() {
        $b = get_option(self::BACKOFF_OPTION, array());
        return array('until' => is_array($b) && isset($b['until']) ? (int) $b['until'] : 0, 'n' => is_array($b) && isset($b['n']) ? (int) $b['n'] : 0);
    }

    /**
     * The send run (SEND_HOOK) and the hourly job's send: up to RUN_MAX emails, then the fixtures
     * emails' catch-up (RSL_Fixture_Mail::catch_up(): a night's run whose event was lost).
     */
    public static function run_outbox() {
        $result = self::drain(self::RUN_MAX);
        if (class_exists('RSL_Fixture_Mail')) {
            RSL_Fixture_Mail::catch_up();
        }
        return $result;
    }

    /**
     * Seconds left of a job's own budget ($seconds from $start, microtime(true)); in a WP-cron
     * request never more than REQUEST_SECONDS less the request's age, as WP-cron runs every due
     * event in one request with no time check between them (each job's own budget alone would add
     * up past PHP's time limit and kill a send half way). The request's age counts only under
     * WP-cron: in WP-CLI REQUEST_TIME_FLOAT is when the whole command began.
     */
    public static function time_left($start, $seconds) {
        $now = microtime(true);
        $left = (float) $seconds - ($now - (float) $start);
        if (function_exists('wp_doing_cron') && wp_doing_cron() && isset($_SERVER['REQUEST_TIME_FLOAT'])) {
            $left = min($left, self::REQUEST_SECONDS - ($now - (float) $_SERVER['REQUEST_TIME_FLOAT']));
        }
        return $left;
    }

    /** The outbox lock's name for this site (GET_LOCK names are server-wide: another site on the same database server never shares it). */
    public static function lock_name() {
        global $wpdb;
        return self::LOCK_PREFIX . substr(md5((defined('DB_NAME') ? DB_NAME : '') . '|' . $wpdb->prefix), 0, 16);
    }

    /**
     * Run $fn under the outbox lock (waiting up to $wait seconds): its result, or false when the
     * lock couldn't be had (a drain is sending). The fixtures run withdraws rows and reads what is
     * left this way, so a row being sent is never withdrawn and never missed.
     */
    public static function with_lock($fn, $wait = 30) {
        global $wpdb;
        $lock = self::lock_name();
        $got = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, max(0, intval($wait))));
        if ($got === '0') {
            return false;
        }
        try {
            return $fn();
        } finally {
            if ($got === '1') {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
    }

    /**
     * Delete the unsent rows whose dedupe key starts with $prefix, under the outbox lock: how many,
     * or false when the lock couldn't be had in $wait seconds (nothing changed).
     */
    public static function withdraw_unsent($prefix, $wait = 30) {
        return self::with_lock(function () use ($prefix) {
            return self::delete_unsent($prefix);
        }, $wait);
    }

    /** The delete itself, for a caller already holding the lock (with_lock()). */
    public static function delete_unsent($prefix) {
        global $wpdb;
        if ((string) $prefix === '') {
            return 0;
        }
        return (int) $wpdb->query($wpdb->prepare(
            "DELETE FROM " . RSL_Database::table('outbox') . " WHERE sent_at IS NULL AND dedupe LIKE %s",
            $wpdb->esc_like((string) $prefix) . '%'
        ));
    }

    /** Rows whose dedupe key starts with $prefix: dedupe => sent (bool). One query. */
    public static function keys_like($prefix) {
        global $wpdb;
        $out = array();
        if ((string) $prefix === '') {
            return $out;
        }
        foreach ((array) $wpdb->get_results($wpdb->prepare(
            "SELECT dedupe, sent_at FROM " . RSL_Database::table('outbox') . " WHERE dedupe LIKE %s",
            $wpdb->esc_like((string) $prefix) . '%'
        )) as $r) {
            $out[(string) $r->dedupe] = $r->sent_at !== null;
        }
        return $out;
    }

    /**
     * Queue one letter to an account: "Hi {first name}," above the text and "— Reds Social League"
     * below it (the ONE home of the league's greeting and sign-off). $copies as queue(). Returns as
     * queue().
     */
    public static function letter($user_id, $subject, $text, $dedupe, $priority = self::PRIORITY_NORMAL, $copies = true) {
        return self::queue($user_id, $subject, self::letter_text(RSL_Free_Agents::greeting_name($user_id), $text), $dedupe, $priority, $copies);
    }

    /** A letter's whole text for a first name (pure). */
    public static function letter_text($first_name, $text) {
        return 'Hi ' . $first_name . ",\n\n" . $text . "\n\n— Reds Social League\n";
    }

    /**
     * wp_mail_failed during send_now(): kept only when the failed message's 'to' holds one of the
     * call's own recipients (0.28.0), so a copy to an extra address that fails never becomes the
     * row's error (nor shows that address in the log).
     */
    public static function note_failure($error) {
        if (!is_wp_error($error)) {
            return;
        }
        $data = $error->get_error_data();
        if (is_array($data) && isset($data['to'])) {
            if (!array_intersect(array_map('strtolower', self::recipients($data['to'])), self::$main_to)) {
                return; // a copy to an extra address, not this email
            }
        } elseif (self::$last_error !== '') {
            return; // no recipients named (some mailers): keep the first reason only
        }
        self::$last_error = $error->get_error_message();
    }

    /**
     * May an email to $to ask for copies (0.28.0)? Only when it goes to one address that is still
     * the email of account $user_id: mail by address alone, or to an address that has since become
     * someone else's, never is.
     */
    public static function copies_allowed($to, $user_id) {
        $user_id = intval($user_id);
        $recipients = self::recipients($to);
        if ($user_id <= 0 || count($recipients) !== 1) {
            return false;
        }
        $user = get_user_by('email', $recipients[0]);
        return $user && intval($user->ID) === $user_id;
    }

    // ------------------------------------------------------------------
    // Sending (the club look)
    // ------------------------------------------------------------------

    /**
     * Can mail go out in the club look? The Club Manager's email class must
     * be there; the filter can only switch it off (tests use it for the
     * plain path).
     */
    public static function club_look_available() {
        return class_exists('TeamOversight_Email')
            && method_exists('TeamOversight_Email', 'render')
            && method_exists('TeamOversight_Email', 'send')
            && (bool) apply_filters('rsl_mail_club_look', true);
    }

    /**
     * Send one email now: the club look when available, else wp_mail()
     * plain text exactly as before. $to is an address or an array of them.
     * $copies false asks for no copies to extra addresses (0.28.0: the
     * Emails screen's test send; drain() and send_logged() pass what
     * copies_allowed() and the row say). Never throws: false on failure,
     * with the reason in last_error(), which is only ever this email's own
     * failure, never a copy's (note_failure()).
     */
    public static function send_now($to, $subject, $body, $copies = true) {
        self::$last_error = '';
        $was_main = self::$main_to;
        self::$main_to = array_map('strtolower', self::recipients($to));
        add_action('wp_mail_failed', array(__CLASS__, 'note_failure'));
        try {
            if (self::club_look_available()) {
                $email = TeamOversight_Email::render(self::club_email($subject, $body, array(
                    'labels' => self::button_labels(),
                    'why' => self::why($to),
                )));
                $ok = TeamOversight_Email::send($to, $subject, $email, self::club_headers($to, $copies));
            } else {
                $ok = wp_mail($to, $subject, $body);
            }
        } catch (Throwable $t) {
            $ok = false;
            self::$last_error = 'Mail failed: ' . $t->getMessage();
        }
        remove_action('wp_mail_failed', array(__CLASS__, 'note_failure'));
        self::$main_to = $was_main;
        if (!$ok && self::$last_error === '') {
            self::$last_error = 'wp_mail returned false';
        }
        if ($ok) {
            self::$last_error = '';
        }
        return (bool) $ok;
    }

    /**
     * An email as a player would get it, for an admin preview (0.24.0, Social League > Emails): the
     * club look's HTML, built as send_now() builds it (the same button labels, the registered
     * player's footer line, or for $to as send_now() would word it: the sent emails log, 0.27.0),
     * or '' without the club look (the screen then shows the plain text). Sends nothing; never throws.
     */
    public static function preview_html($subject, $body, $to = array()) {
        if (!self::club_look_available()) {
            return '';
        }
        try {
            $email = TeamOversight_Email::render(self::club_email($subject, $body, array(
                'labels' => self::button_labels(),
                'why' => self::why($to), // the sent emails log passes the row's address: a league contact's footer line
            )));
        } catch (Throwable $t) {
            return '';
        }
        return is_array($email) && isset($email['html']) ? (string) $email['html'] : '';
    }

    /** The last send_now() failure message, '' after a success. */
    public static function last_error() {
        return self::$last_error;
    }

    /**
     * Pure: one plain league email (paragraphs at blank lines, addresses on
     * their own lines) as TeamOversight_Email::render() arguments. The
     * first address alone on its line becomes the one button (never an
     * invite link: it's for sharing, so it stays visible), named by a short
     * "Label:" line just above it, else by $args['labels'][address], else
     * "Open". The heading is the subject without the [Social League]
     * prefix. No escaping here: render() does it all.
     *
     * $args: labels (address => button label), why (the footer line).
     */
    public static function club_email($subject, $body, $args = array()) {
        $args = array_merge(array('labels' => array(), 'why' => ''), is_array($args) ? $args : array());
        $labels = is_array($args['labels']) ? $args['labels'] : array();

        $text = trim(str_replace(array("\r\n", "\r"), "\n", (string) $body));
        $lines = $text === '' ? array() : explode("\n", $text);
        $button = null;
        foreach ($lines as $i => $line) {
            $address = trim($line);
            if (!preg_match('/^https?:\/\/\S+$/i', $address) || preg_match('/[?&]join=/i', $address)) {
                continue;
            }
            $label = '';
            $label_line = -1;
            if ($i > 0 && trim($lines[$i - 1]) !== '') {
                $before = trim($lines[$i - 1]);
                if (substr($before, -1) === ':') {
                    $words = trim(substr($before, 0, -1));
                    if ($words !== '' && self::length($words) <= self::BUTTON_LABEL_MAX) {
                        $label = $words;
                        $label_line = $i - 1;
                    }
                }
            }
            if ($label === '') {
                $label = isset($labels[$address]) && trim((string) $labels[$address]) !== '' ? (string) $labels[$address] : 'Open';
            }
            $lines[$i] = '{button}';
            if ($label_line >= 0) {
                unset($lines[$label_line]);
            }
            $button = array('url' => $address, 'label' => $label);
            break;
        }
        $text = implode("\n", $lines);

        $subject = (string) $subject;
        $heading = strpos($subject, self::SUBJECT_PREFIX) === 0 ? substr($subject, strlen(self::SUBJECT_PREFIX)) : $subject;

        return array(
            'program' => self::PROGRAM,
            'heading' => trim($heading),
            'body' => $text,
            'vars' => array(),
            'blocks' => array(),
            'button' => $button,
            'preheader' => self::preheader($text),
            'why' => (string) $args['why'],
        );
    }

    /**
     * The line inboxes show after the subject: the first paragraph that
     * isn't the greeting ("Hi Alex,"), the button or an address, on one
     * line, cut at a space.
     */
    private static function preheader($text) {
        foreach (preg_split('/\n[ \t]*\n/', $text) as $paragraph) {
            $lines = array();
            foreach (explode("\n", trim($paragraph)) as $line) {
                if (trim($line) !== '' && trim($line) !== '{button}') {
                    $lines[] = trim($line);
                }
            }
            if (!$lines || stripos($lines[0], 'http') === 0) {
                continue;
            }
            if (count($lines) === 1 && strpos($lines[0], 'Hi ') === 0 && substr($lines[0], -1) === ',') {
                continue;
            }
            $words = trim(preg_replace('/\s+/u', ' ', implode(' ', $lines)));
            if (self::length($words) <= self::PREHEADER_MAX) {
                return $words;
            }
            $cut = function_exists('mb_substr') ? mb_substr($words, 0, self::PREHEADER_MAX - 1, 'UTF-8') : substr($words, 0, self::PREHEADER_MAX - 1);
            $space = strrpos($cut, ' ');
            if ($space !== false && $space > 0) {
                $cut = substr($cut, 0, $space);
            }
            return rtrim($cut, " ,;:-") . '…';
        }
        return '';
    }

    private static function length($text) {
        return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
    }

    /** The league's own addresses and what their button says. */
    private static function button_labels() {
        $labels = array();
        if (class_exists('RSL_Portal')) {
            $labels[(string) RSL_Portal::url()] = 'Open your league page';
        }
        if (class_exists('RSL_Ref_Page')) {
            $labels[(string) RSL_Ref_Page::url()] = 'Open Ref Jobs';
        }
        if (class_exists('RSL_Rego') && method_exists('RSL_Rego', 'pay_url')) {
            // The yearly link only while it's the one product on offer (emails never pick a season).
            $pay = (string) RSL_Rego::pay_url();
            if ($pay !== '') {
                $labels[$pay] = 'Pay your rego';
            }
        }
        unset($labels['']);
        return $labels;
    }

    /** The footer's "why you're getting this" line. */
    private static function why($to) {
        return self::all_contacts($to)
            ? 'You\'re getting this as a Reds Social League contact.'
            : 'You\'re getting this because you\'re registered for the Reds Social League.';
    }

    /** Is every recipient a league contact (as RSL_Free_Agents::league_contacts() says)? */
    private static function all_contacts($to) {
        $recipients = self::recipients($to);
        if (!$recipients || !class_exists('RSL_Free_Agents')) {
            return false;
        }
        $contacts = array_map('strtolower', array_map('trim', RSL_Free_Agents::league_contacts()));
        foreach ($recipients as $address) {
            if (!in_array(strtolower($address), $contacts, true)) {
                return false;
            }
        }
        return true;
    }

    /** The bare addresses in a wp_mail() $to (a string with commas, or an array). */
    private static function recipients($to) {
        $out = array();
        foreach (is_array($to) ? $to : explode(',', (string) $to) as $one) {
            $one = trim((string) $one);
            if (preg_match('/<([^<>]+)>\s*$/', $one, $m)) {
                $one = trim($m[1]);
            }
            if ($one !== '') {
                $out[] = $one;
            }
        }
        return $out;
    }

    /**
     * The club look's headers: the Club Manager's From line (never its
     * Reply-To; the league names no sender of its own), then Reply-To the
     * league contact emails as set on Team Balances → Rules (not the site
     * admin fallback), left off when every recipient is a league contact.
     * Then COPIES_HEADER (0.28.0) unless every recipient is a league
     * contact or $copies is false: a player's or captain's email is copied
     * to their extra addresses, the league contacts' mail never is.
     */
    private static function club_headers($to, $copies = true) {
        $headers = array();
        if (class_exists('TeamOversight_Payments') && method_exists('TeamOversight_Payments', 'get_email_headers')) {
            foreach ((array) TeamOversight_Payments::get_email_headers() as $header) {
                if (stripos((string) $header, 'From:') === 0) {
                    $headers[] = (string) $header;
                }
            }
        }
        $reply_to = array();
        if (class_exists('RSL_Payments')) {
            foreach (explode(',', (string) RSL_Payments::settings()['contact_emails']) as $email) {
                $email = sanitize_email(trim($email));
                if ($email !== '' && is_email($email)) {
                    $reply_to[] = $email;
                }
            }
        }
        $reply_to = array_values(array_unique($reply_to));
        $contacts = self::all_contacts($to);
        if ($reply_to && !$contacts) {
            $headers[] = 'Reply-To: ' . implode(', ', $reply_to);
        }
        if ($copies && !$contacts) {
            $headers[] = self::COPIES_HEADER;
        }
        return $headers;
    }

    /** Delete sent emails older than KEEP_DAYS (they hold names and emails; the log shows what's left). */
    public static function prune() {
        global $wpdb;
        return (int) $wpdb->query($wpdb->prepare(
            "DELETE FROM " . RSL_Database::table('outbox') . " WHERE sent_at IS NOT NULL AND sent_at < %s",
            date('Y-m-d H:i:s', current_time('timestamp') - self::KEEP_DAYS * DAY_IN_SECONDS)
        ));
    }

    /** queued (still to try), failed (gave up), sent (kept for KEEP_DAYS). */
    public static function counts() {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT SUM(sent_at IS NULL AND attempts < %d) AS queued, SUM(sent_at IS NULL AND attempts >= %d) AS failed, SUM(sent_at IS NOT NULL) AS sent FROM " . RSL_Database::table('outbox'),
            self::MAX_ATTEMPTS, self::MAX_ATTEMPTS
        ));
        return array('queued' => (int) ($row ? $row->queued : 0), 'failed' => (int) ($row ? $row->failed : 0), 'sent' => (int) ($row ? $row->sent : 0));
    }

    /** Emails that gave up, newest first (admin outbox panel). */
    public static function failed($limit = 20) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT id, to_email, subject, attempts, last_error, created_at FROM " . RSL_Database::table('outbox') . " WHERE sent_at IS NULL AND attempts >= %d ORDER BY id DESC LIMIT %d",
            self::MAX_ATTEMPTS, max(1, intval($limit))
        ));
    }

    /** Give failed emails another go. */
    public static function retry_failed() {
        global $wpdb;
        $n = (int) $wpdb->query($wpdb->prepare(
            "UPDATE " . RSL_Database::table('outbox') . " SET attempts = 0 WHERE sent_at IS NULL AND attempts >= %d",
            self::MAX_ATTEMPTS
        ));
        if ($n) {
            self::schedule_send();
        }
        return $n;
    }

    // ------------------------------------------------------------------
    // The sent emails log (0.27.0)
    // ------------------------------------------------------------------

    /**
     * Send one email now and keep it in the outbox, so the log has the few emails sent straight
     * away (a captain's application decided, an email invite, the league contacts' can't-make-it
     * notice): kept as sent, or as failed with its reason, which Retry failed sends again. $kind
     * ends its key's 'sent:' start (KINDS). Copies (0.28.0) only when $copies and the email goes to
     * account $user_id's own address (copies_allowed()); pass $copies false for an email with another
     * person's contact details. The row keeps that, so Retry failed sends it the same way. Returns as
     * send_now(); keeping the row never changes whether the email went.
     */
    public static function send_logged($to, $subject, $body, $user_id, $kind, $copies = true) {
        $copies = $copies && self::copies_allowed($to, $user_id);
        $ok = self::send_now($to, $subject, $body, $copies);
        try {
            self::record($to, $subject, $body, $user_id, 'sent:' . sanitize_key($kind) . ':' . wp_generate_uuid4(), $ok, $copies);
        } catch (Throwable $t) {
            // The email went (or didn't) either way.
        }
        return $ok;
    }

    /** One row for an email already tried (send_logged()): its id, or 0. */
    private static function record($to, $subject, $body, $user_id, $dedupe, $ok, $copies = false) {
        global $wpdb;
        $address = implode(', ', self::recipients($to));
        if ($address === '') {
            return 0;
        }
        $now = current_time('mysql');
        $row = array(
            'user_id' => (int) $user_id,
            'to_email' => function_exists('mb_strcut') ? mb_strcut($address, 0, 255, 'UTF-8') : substr($address, 0, 255),
            'subject' => wp_strip_all_tags(substr((string) $subject, 0, 255)),
            'body' => (string) $body,
            'dedupe' => $dedupe,
            'created_at' => $now,
            'sent_at' => $ok ? $now : null,
            'attempts' => $ok ? 1 : self::MAX_ATTEMPTS,
            'last_error' => $ok ? '' : substr(self::$last_error !== '' ? self::$last_error : 'wp_mail returned false', 0, 255),
        );
        if (RSL_Database::schema_current()) {
            $row['copies'] = $copies ? 1 : 0; // the column is there (schema 17)
        }
        $done = $wpdb->insert(RSL_Database::table('outbox'), $row);
        return $done ? (int) $wpdb->insert_id : 0;
    }

    /** A row's kind from its dedupe key (pure): a KINDS key, or KIND_OTHER. */
    public static function kind_of($dedupe) {
        $dedupe = (string) $dedupe;
        foreach (self::KINDS as $kind => $k) {
            foreach ($k[1] as $start) {
                if (strpos($dedupe, $start) === 0) {
                    return $kind;
                }
            }
        }
        return self::KIND_OTHER;
    }

    /** kind => label, Other last (pure). */
    public static function kinds() {
        $out = array();
        foreach (self::KINDS as $kind => $k) {
            $out[$kind] = $k[0];
        }
        $out[self::KIND_OTHER] = 'Other';
        return $out;
    }

    /** A row's status (pure): waiting, sent or failed (STATUSES). */
    public static function status_of($row) {
        if (isset($row->sent_at) && $row->sent_at !== null && $row->sent_at !== '') {
            return 'sent';
        }
        return isset($row->attempts) && intval($row->attempts) >= self::MAX_ATTEMPTS ? 'failed' : 'waiting';
    }

    /**
     * The log's filters, checked (pure): status (a STATUSES key or ''), kind (a kinds() key or ''),
     * q (the search: spaces run together, trimmed, at most SEARCH_MAX characters), user (an account
     * id, 0 for anyone), night (a night id, 0 for any), page (from 1). Anything else is dropped.
     */
    public static function log_filters($args) {
        $args = is_array($args) ? $args : array();
        $get = function ($k) use ($args) {
            return isset($args[$k]) && is_scalar($args[$k]) ? (string) $args[$k] : '';
        };
        $status = $get('status');
        $kind = $get('kind');
        $q = trim((string) preg_replace('/\s+/u', ' ', $get('q')));
        $q = function_exists('mb_substr') ? mb_substr($q, 0, self::SEARCH_MAX, 'UTF-8') : substr($q, 0, self::SEARCH_MAX);
        $kinds = self::kinds();
        return array(
            'status' => $status !== '' && array_key_exists($status, self::STATUSES) ? $status : '',
            'kind' => $kind !== '' && isset($kinds[$kind]) ? $kind : '',
            'q' => $q,
            'user' => max(0, intval($get('user'))),
            'night' => max(0, intval($get('night'))),
            'page' => max(1, intval($get('page'))),
        );
    }

    /**
     * One page of the log, newest first by the time the screen shows (when it went, or when it was
     * queued for one not sent; then the newest row): array(rows, total, page, pages,
     * per_page, filters). Rows hold everything but the body (log_row() has it). The search looks
     * in the address, the subject and the text, and at accounts: one whose name, login or email
     * holds it brings its emails (the first 200 such accounts). Two queries, three with a search.
     */
    public static function log($args = array(), $per_page = self::LOG_PER_PAGE) {
        global $wpdb;
        $f = self::log_filters($args);
        $table = RSL_Database::table('outbox');
        list($where, $params) = self::log_where($f);
        $count = "SELECT COUNT(*) FROM $table WHERE $where";
        $total = (int) $wpdb->get_var($params ? $wpdb->prepare($count, $params) : $count);
        $per = max(1, min(200, intval($per_page)));
        $pages = max(1, (int) ceil($total / $per));
        $f['page'] = min($f['page'], $pages);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, user_id, to_email, subject, dedupe, created_at, sent_at, attempts, last_error FROM $table WHERE $where ORDER BY COALESCE(sent_at, created_at) DESC, id DESC LIMIT %d OFFSET %d",
            array_merge($params, array($per, ($f['page'] - 1) * $per))
        ));
        return array('rows' => $rows ? $rows : array(), 'total' => $total, 'page' => $f['page'], 'pages' => $pages, 'per_page' => $per, 'filters' => $f);
    }

    /** log()'s WHERE (every value a placeholder) and its values, in order. */
    private static function log_where($f) {
        global $wpdb;
        $where = array('1=1');
        $params = array();
        if ($f['status'] === 'sent') {
            $where[] = 'sent_at IS NOT NULL';
        } elseif ($f['status'] === 'waiting') {
            $where[] = 'sent_at IS NULL AND attempts < %d';
            $params[] = self::MAX_ATTEMPTS;
        } elseif ($f['status'] === 'failed') {
            $where[] = 'sent_at IS NULL AND attempts >= %d';
            $params[] = self::MAX_ATTEMPTS;
        }
        if ($f['kind'] === self::KIND_OTHER) {
            foreach (self::KINDS as $k) {
                foreach ($k[1] as $start) {
                    $where[] = 'dedupe NOT LIKE %s';
                    $params[] = $wpdb->esc_like($start) . '%';
                }
            }
        } elseif ($f['kind'] !== '') {
            $or = array();
            foreach (self::KINDS[$f['kind']][1] as $start) {
                $or[] = 'dedupe LIKE %s';
                $params[] = $wpdb->esc_like($start) . '%';
            }
            $where[] = '(' . implode(' OR ', $or) . ')';
        }
        if ($f['user'] > 0) {
            $where[] = 'user_id = %d';
            $params[] = $f['user'];
        }
        if ($f['night'] > 0) {
            $where[] = '(dedupe LIKE %s OR dedupe LIKE %s)';
            $params[] = 'fx:' . $f['night'] . ':%';
            $params[] = 'jobs:' . $f['night'] . ':%';
        }
        if ($f['q'] !== '') {
            $like = '%' . $wpdb->esc_like($f['q']) . '%';
            $or = array('to_email LIKE %s', 'subject LIKE %s', 'body LIKE %s');
            array_push($params, $like, $like, $like);
            $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->users} WHERE display_name LIKE %s OR user_email LIKE %s OR user_login LIKE %s ORDER BY ID LIMIT 200",
                $like, $like, $like
            )));
            if ($ids) {
                $or[] = 'user_id IN (' . implode(',', $ids) . ')';
            }
            $where[] = '(' . implode(' OR ', $or) . ')';
        }
        return array(implode(' AND ', $where), $params);
    }

    /** One row of the log, its body included, or null. */
    public static function log_row($id) {
        global $wpdb;
        $id = intval($id);
        if ($id <= 0) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . RSL_Database::table('outbox') . " WHERE id = %d", $id));
        return $row ? $row : null;
    }

    /** How many rows a night's fixtures and ref jobs emails have (the Fixtures screen's link to the log). */
    public static function night_count($night_id) {
        global $wpdb;
        $id = intval($night_id);
        if ($id <= 0) {
            return 0;
        }
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . RSL_Database::table('outbox') . " WHERE dedupe LIKE %s OR dedupe LIKE %s",
            'fx:' . $id . ':%', 'jobs:' . $id . ':%'
        ));
    }
}
