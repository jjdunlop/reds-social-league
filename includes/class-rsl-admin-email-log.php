<?php
/**
 * Admin: Social League → Sent emails (0.27.0). Club request, 16 Nov 2026: the league admins
 * can't see the sent mail of the club's email account, and copying them into every email would
 * bury them. Every league email is a row in the outbox (RSL_Mail: the queued ones, and since
 * 0.27.0 the few sent straight away, through RSL_Mail::send_logged()), kept RSL_Mail::KEEP_DAYS
 * after it goes, so this screen lists them: newest first, RSL_Mail::LOG_PER_PAGE a page, with a
 * search (the address, the subject, the text, or an account's name), the kind, the status, one
 * person (a name's link) and one night (the Fixtures screen's link). Each opens as the person got
 * it, rebuilt from the stored text (RSL_Mail::preview_html() in the Club Manager's preview frame,
 * else the plain text). Send waiting emails now and Retry failed, as on the Free Agents overview.
 *
 * Menu capability RSL_Access::CAP, so Social League admins use it (club decision 6 Nov 2026: they
 * are trusted with the league, Team Balances included): every league email's text is theirs to
 * read. Reading is a GET; the two buttons are one admin-post action, rsl_email_log_action →
 * process() (RSL_Access::can() and the nonce first), Post/Redirect/Get with the Teams screen's
 * notice transient. The query is RSL_Mail::log(), in the data class.
 */

if (!defined('ABSPATH')) {
    exit;
}

class RSL_Admin_Email_Log {

    const PAGE = 'rsl-email-log';
    const ACTION = 'rsl_email_log_action';

    public function __construct() {
        // After Emails (28), before League admins (30).
        add_action('admin_menu', array($this, 'menu'), 29);
        add_action('admin_post_' . self::ACTION, array($this, 'handle'));
    }

    public function menu() {
        add_submenu_page(RSL_Admin::PAGE, 'Sent emails', 'Sent emails', RSL_Access::CAP, self::PAGE, array($this, 'render'));
    }

    public function handle() {
        wp_safe_redirect(self::process($_POST));
        exit;
    }

    /**
     * The screen's address with these filters (q, kind, status, user, night, paged, email; empty
     * values and page 1 left out).
     */
    public static function url($args = array()) {
        $q = array('page' => self::PAGE);
        foreach (array('q', 'kind', 'status', 'user', 'night', 'paged', 'email') as $k) {
            if (isset($args[$k]) && is_scalar($args[$k]) && (string) $args[$k] !== '' && (string) $args[$k] !== '0') {
                $q[$k] = (string) $args[$k];
            }
        }
        if (isset($q['paged']) && $q['paged'] === '1') {
            unset($q['paged']);
        }
        return add_query_arg(array_map('rawurlencode', $q), admin_url('admin.php'));
    }

    /** The filters in a request ($_GET as it comes: slashed), checked by RSL_Mail::log_filters(). */
    public static function filters_from($get) {
        $get = is_array($get) ? wp_unslash($get) : array();
        $one = function ($k) use ($get) {
            return isset($get[$k]) && is_scalar($get[$k]) ? (string) $get[$k] : '';
        };
        return RSL_Mail::log_filters(array(
            'q' => sanitize_text_field($one('q')),
            'kind' => sanitize_key($one('kind')),
            'status' => sanitize_key($one('status')),
            'user' => $one('user'),
            'night' => $one('night'),
            'page' => $one('paged') !== '' ? $one('paged') : '1',
        ));
    }

    /** The filters as url() takes them. */
    private static function args_of($f) {
        return array('q' => $f['q'], 'kind' => $f['kind'], 'status' => $f['status'], 'user' => $f['user'], 'night' => $f['night'], 'paged' => $f['page']);
    }

    // ------------------------------------------------------------------
    // Actions
    // ------------------------------------------------------------------

    /** Send waiting emails now (do=send) or Retry failed (do=retry); returns where to go back to. Testable (no exit). */
    public static function process($post) {
        $post = is_array($post) ? $post : array();
        if (!RSL_Access::can() || !isset($post['rsl_nonce']) || !is_string($post['rsl_nonce']) || !wp_verify_nonce($post['rsl_nonce'], self::ACTION)) {
            self::notice('error', 'Security check failed — please try again.');
            return self::url();
        }
        $do = isset($post['do']) && is_string($post['do']) ? sanitize_key($post['do']) : '';
        if ($do === 'retry') {
            $n = RSL_Mail::retry_failed();
            if (!$n) {
                self::notice('success', 'There are no failed emails to retry.');
                return self::url();
            }
            $words = 'Trying ' . self::plural($n, 'failed email') . ' again. ';
        } elseif ($do === 'send') {
            $words = '';
        } else {
            self::notice('error', 'Nothing was done. Please try again.');
            return self::url();
        }
        $paused = self::paused_words();
        if ($paused !== '') {
            self::notice('error', $words . 'Nothing was sent: ' . lcfirst($paused));
            return self::url();
        }
        list($sent, $failed) = RSL_Mail::drain();
        $words .= 'Sent ' . self::plural($sent, 'email') . '.';
        if ($failed) {
            $words .= ' ' . self::plural($failed, 'email') . ' didn\'t go. Each is tried up to ' . RSL_Mail::MAX_ATTEMPTS . ' times.';
        }
        $left = RSL_Mail::counts()['queued'];
        if ($left) {
            $words .= ' ' . intval($left) . ' still waiting: they go in batches over the next few minutes.';
        }
        self::notice($failed ? 'error' : 'success', $words);
        return self::url();
    }

    private static function plural($n, $word) {
        return intval($n) . ' ' . $word . (intval($n) === 1 ? '' : 's');
    }

    private static function notice($type, $message) {
        set_transient(RSL_Admin::NOTICE_PREFIX . get_current_user_id(), array('type' => $type, 'message' => $message), 60);
    }

    private static function take_notice() {
        $key = RSL_Admin::NOTICE_PREFIX . get_current_user_id();
        $n = get_transient($key);
        delete_transient($key);
        return is_array($n) && isset($n['type'], $n['message'])
            ? '<div class="notice notice-' . ($n['type'] === 'error' ? 'error' : 'success') . ' is-dismissible"><p>' . esc_html($n['message']) . '</p></div>'
            : '';
    }

    /** While an outage wait is on (RSL_Mail::backoff()): the sentence, else ''. */
    private static function paused_words() {
        $b = RSL_Mail::backoff();
        if ($b['until'] <= time()) {
            return '';
        }
        return 'Sending is paused until ' . wp_date('g:ia', $b['until']) . ', as two emails in a row failed (the mail service may be down). It tries again then by itself.';
    }

    private static function button($do, $label, $disabled = false) {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="rsl_nonce" value="' . esc_attr(wp_create_nonce(self::ACTION)) . '">'
            . '<input type="hidden" name="do" value="' . esc_attr($do) . '">'
            . '<button type="submit" class="button"' . ($disabled ? ' disabled' : '') . '>' . esc_html($label) . '</button></form>';
    }

    // ------------------------------------------------------------------
    // The screen
    // ------------------------------------------------------------------

    public function render() {
        if (!RSL_Access::can()) {
            return;
        }
        echo self::page_html($_GET); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped below
    }

    /** The whole screen for a request's $_GET (testable). Empty for anyone without RSL_Access::can(). */
    public static function page_html($get = array()) {
        if (!RSL_Access::can()) {
            return '';
        }
        $get = is_array($get) ? $get : array();
        $email = isset($get['email']) && is_scalar($get['email']) ? intval($get['email']) : 0;
        $html = '<div class="wrap rsl-log"><h1>Sent emails</h1>' . self::take_notice();
        $html .= $email > 0 ? self::one($email, self::filters_from($get)) : self::listing(self::filters_from($get));
        return $html . '<style>' . self::styles() . '</style></div>';
    }

    private static function listing($f) {
        $log = RSL_Mail::log($f);
        $f = $log['filters'];
        $c = RSL_Mail::counts();
        $html = '<p class="rsl-log-intro">Every league email is listed here, from the ones waiting to go back to those sent '
            . intval(RSL_Mail::KEEP_DAYS) . ' days ago. Open one to see it as the person got it.</p>';
        $html .= '<p class="rsl-log-counts"><strong>' . intval($c['queued']) . '</strong> waiting · <strong' . ($c['failed'] ? ' class="rsl-log-bad"' : '') . '>'
            . intval($c['failed']) . '</strong> failed · <strong>' . intval($c['sent']) . '</strong> sent in the last ' . intval(RSL_Mail::KEEP_DAYS) . ' days</p>';
        $paused = self::paused_words();
        if ($paused !== '') {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html($paused) . '</p></div>';
        }
        $html .= '<div class="rsl-log-actions">' . self::button('send', 'Send waiting emails now', !$c['queued'])
            . ($c['failed'] ? self::button('retry', 'Retry failed') : '') . '</div>';
        $html .= self::filter_form($f);
        $html .= self::narrowed($f);

        $total = (int) $log['total'];
        $filtered = $f['q'] !== '' || $f['kind'] !== '' || $f['status'] !== '' || $f['user'] || $f['night'];
        if (!$log['rows']) {
            return $html . '<p class="rsl-log-none">' . ($filtered ? 'No emails match.' : 'The league hasn\'t sent any emails in the last ' . intval(RSL_Mail::KEEP_DAYS) . ' days.') . '</p>';
        }
        $first = ($log['page'] - 1) * $log['per_page'] + 1;
        $last = $first + count($log['rows']) - 1;
        $html .= '<p class="rsl-log-showing">' . ($total > count($log['rows']) ? 'Showing ' . $first . ' to ' . $last . ' of ' . $total : 'Showing ' . self::plural($total, 'email')) . ', newest first.</p>';

        $names = self::names(array_map(function ($r) { return $r->user_id; }, $log['rows']));
        $kinds = RSL_Mail::kinds();
        $back = self::args_of($f);
        $html .= '<table class="widefat striped rsl-log-table"><thead><tr><th>When</th><th>To</th><th>Subject</th><th>Kind</th><th>Status</th></tr></thead><tbody>';
        foreach ($log['rows'] as $r) {
            $when = $r->sent_at !== null ? $r->sent_at : $r->created_at;
            $uid = intval($r->user_id);
            $who = $uid && isset($names[$uid])
                ? '<a href="' . esc_url(self::url(array('user' => $uid))) . '" title="Only the emails to this person">' . esc_html($names[$uid]) . '</a><br><span class="rsl-log-sub">' . esc_html($r->to_email) . '</span>'
                : esc_html($r->to_email);
            $html .= '<tr><td data-sort="' . esc_attr((string) $when) . '">' . esc_html(self::when($when)) . '</td>'
                . '<td>' . $who . '</td>'
                . '<td><a href="' . esc_url(self::url(array_merge($back, array('email' => intval($r->id))))) . '">' . esc_html($r->subject !== '' ? $r->subject : '(no subject)') . '</a></td>'
                . '<td>' . esc_html($kinds[RSL_Mail::kind_of($r->dedupe)]) . '</td>'
                . '<td>' . self::status_html($r) . '</td></tr>';
        }
        $html .= '</tbody></table>';
        if ($log['pages'] > 1) {
            $html .= '<p class="rsl-log-pages">'
                . ($log['page'] > 1 ? '<a class="button" href="' . esc_url(self::url(array_merge($back, array('paged' => $log['page'] - 1)))) . '">Newer</a> ' : '')
                . '<span>Page ' . intval($log['page']) . ' of ' . intval($log['pages']) . '</span>'
                . ($log['page'] < $log['pages'] ? ' <a class="button" href="' . esc_url(self::url(array_merge($back, array('paged' => $log['page'] + 1)))) . '">Older</a>' : '')
                . '</p>';
        }
        return $html;
    }

    private static function filter_form($f) {
        $html = '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="rsl-log-filter">'
            . '<input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '">';
        foreach (array('user', 'night') as $k) {
            if ($f[$k]) {
                $html .= '<input type="hidden" name="' . $k . '" value="' . intval($f[$k]) . '">';
            }
        }
        $html .= '<label>Search <input type="search" name="q" value="' . esc_attr($f['q']) . '" maxlength="' . intval(RSL_Mail::SEARCH_MAX) . '" placeholder="Name, email, team or words"></label> '
            . '<label>Kind <select name="kind"><option value="">Every kind</option>';
        foreach (RSL_Mail::kinds() as $k => $label) {
            $html .= '<option value="' . esc_attr($k) . '"' . selected($f['kind'], $k, false) . '>' . esc_html($label) . '</option>';
        }
        $html .= '</select></label> <label>Status <select name="status"><option value="">Any</option>';
        foreach (RSL_Mail::STATUSES as $k => $label) {
            $html .= '<option value="' . esc_attr($k) . '"' . selected($f['status'], $k, false) . '>' . esc_html($label) . '</option>';
        }
        $html .= '</select></label> <button type="submit" class="button">Show</button>';
        if ($f['q'] !== '' || $f['kind'] !== '' || $f['status'] !== '' || $f['user'] || $f['night']) {
            $html .= ' <a href="' . esc_url(self::url()) . '">Show every email</a>';
        }
        return $html . '</form>';
    }

    /** The person or night the list is narrowed to, with a way back ('' when neither). */
    private static function narrowed($f) {
        $bits = array();
        if ($f['user']) {
            $names = self::names(array($f['user']));
            $without = self::args_of($f);
            $without['user'] = 0;
            $without['paged'] = 1;
            $bits[] = 'Only the emails to ' . esc_html(isset($names[$f['user']]) ? $names[$f['user']] : 'an account that has been deleted')
                . ' (<a href="' . esc_url(self::url($without)) . '">everyone</a>)';
        }
        if ($f['night']) {
            $without = self::args_of($f);
            $without['night'] = 0;
            $without['paged'] = 1;
            $bits[] = 'Only the fixtures and ref jobs emails about ' . esc_html(self::night_words($f['night']))
                . ' (<a href="' . esc_url(self::url($without)) . '">every night</a>)';
        }
        return $bits ? '<p class="rsl-log-narrow">' . implode('<br>', $bits) . '.</p>' : '';
    }

    /** "Round 3, Sunday 7 February" for a night id, or words for a night that's gone. */
    private static function night_words($night_id) {
        $night = RSL_Courts::get_night($night_id);
        if (!$night) {
            return 'a night that has since been removed';
        }
        $labels = RSL_Fixtures::round_labels($night->season);
        $label = isset($labels[$night->id]) ? $labels[$night->id] : 'the night';
        return $label . ', ' . date_i18n('l j F', strtotime($night->night_date));
    }

    private static function status_html($r) {
        $status = RSL_Mail::status_of($r);
        if ($status === 'sent') {
            return 'Sent';
        }
        if ($status === 'failed') {
            return '<span class="rsl-log-bad">Failed</span>' . ($r->last_error !== '' ? '<br><span class="rsl-log-sub">' . esc_html($r->last_error) . '</span>' : '');
        }
        return 'Waiting' . (intval($r->attempts) > 0 ? '<br><span class="rsl-log-sub">Tried ' . intval($r->attempts) . ' of ' . intval(RSL_Mail::MAX_ATTEMPTS) . ' times</span>' : '');
    }

    /** One email: who, when, how it went, then as the person got it. */
    private static function one($id, $f) {
        $back = self::args_of($f);
        $html = '<p><a href="' . esc_url(self::url($back)) . '">← Back to the list</a></p>';
        $row = RSL_Mail::log_row($id);
        if (!$row) {
            return $html . '<p>That email isn\'t here any more. Sent emails are kept ' . intval(RSL_Mail::KEEP_DAYS) . ' days.</p>';
        }
        $status = RSL_Mail::status_of($row);
        $uid = intval($row->user_id);
        $names = self::names(array($uid));
        $to = $uid && isset($names[$uid])
            ? '<a href="' . esc_url(self::url(array('user' => $uid))) . '">' . esc_html($names[$uid]) . '</a> · ' . esc_html($row->to_email)
            : esc_html($row->to_email);
        $kinds = RSL_Mail::kinds();
        $html .= '<table class="form-table rsl-log-one" role="presentation"><tbody>'
            . '<tr><th scope="row">To</th><td>' . $to . '</td></tr>'
            . '<tr><th scope="row">Subject</th><td>' . esc_html($row->subject) . '</td></tr>'
            . '<tr><th scope="row">Kind</th><td>' . esc_html($kinds[RSL_Mail::kind_of($row->dedupe)]) . '</td></tr>'
            . '<tr><th scope="row">Queued</th><td>' . esc_html(self::when($row->created_at)) . '</td></tr>';
        if ($status === 'sent') {
            $html .= '<tr><th scope="row">Sent</th><td>' . esc_html(self::when($row->sent_at)) . '</td></tr>';
        } elseif ($status === 'failed') {
            $html .= '<tr><th scope="row">Status</th><td><span class="rsl-log-bad">Failed</span> after ' . intval($row->attempts) . (intval($row->attempts) === 1 ? ' try' : ' tries') . ($row->last_error !== '' ? ': ' . esc_html($row->last_error) : '')
                . '. Retry failed on the list sends it again.</td></tr>';
        } else {
            $html .= '<tr><th scope="row">Status</th><td>Waiting to send' . (intval($row->attempts) > 0 ? ' (tried ' . intval($row->attempts) . ' of ' . intval(RSL_Mail::MAX_ATTEMPTS) . ' times'
                . ($row->last_error !== '' ? ': ' . esc_html($row->last_error) : '') . ')' : '') . '</td></tr>';
        }
        $html .= '</tbody></table>';
        $html .= '<h2>' . ($status === 'sent' ? 'As they got it' : 'As it will look') . '</h2>'
            . '<p class="description">Rebuilt from the text that was ' . ($status === 'sent' ? 'sent' : 'queued') . ', in the club\'s email look as it is today. Its links work: an invite link opened here offers you the team.</p>';
        $frame = RSL_Mail::preview_html($row->subject, $row->body, $row->to_email);
        if ($frame !== '' && class_exists('TeamOversight_Email') && method_exists('TeamOversight_Email', 'preview_frame')) {
            $html .= TeamOversight_Email::preview_frame($frame, 560)
                . '<details class="rsl-log-plain"><summary>Plain text</summary><pre>' . esc_html($row->body) . '</pre></details>';
        } else {
            $html .= '<pre class="rsl-log-text">' . esc_html($row->body) . '</pre>';
        }
        return $html;
    }

    /** Account id => display name, one query ('' ids and accounts that are gone left out). */
    private static function names($ids) {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $ids))));
        if (!$ids) {
            return array(); // never get_users() with an empty include: that is every account
        }
        $out = array();
        foreach (get_users(array('include' => $ids, 'fields' => array('ID', 'display_name'), 'count_total' => false)) as $u) {
            $out[(int) $u->ID] = (string) $u->display_name;
        }
        return $out;
    }

    /** "Sun 24 Jan 2027, 7:05pm" from a site-time database date. */
    private static function when($mysql) {
        if (!$mysql) {
            return '';
        }
        return mysql2date('D j M Y, g:ia', $mysql);
    }

    /** Single-quoted: no apostrophes in it. */
    public static function styles() {
        return '
.rsl-log .rsl-log-intro { max-width: 760px; }
.rsl-log .rsl-log-bad { color: #b32d2e; }
.rsl-log .rsl-log-sub { color: #646970; font-size: 12px; }
.rsl-log .rsl-log-actions { display: flex; flex-wrap: wrap; gap: 8px; margin: 8px 0 16px; }
.rsl-log .rsl-log-actions form { margin: 0; }
.rsl-log .rsl-log-filter { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; margin: 0 0 12px; }
.rsl-log .rsl-log-filter input[type=search] { width: 240px; max-width: 100%; }
.rsl-log .rsl-log-table td { vertical-align: top; }
.rsl-log .rsl-log-table td:first-child { white-space: nowrap; }
.rsl-log .rsl-log-pages { display: flex; align-items: center; gap: 8px; }
.rsl-log .rsl-log-one { max-width: 760px; }
.rsl-log .rsl-log-one th { width: 120px; padding: 8px 10px 8px 0; }
.rsl-log .rsl-log-one td { padding: 8px 10px; }
.rsl-log pre { white-space: pre-wrap; max-width: 640px; background: #fff; border: 1px solid #dcdcde; padding: 12px; }
.rsl-log .rsl-log-plain { margin-top: 12px; }
';
    }
}
