<?php
/**
 * Admin: Social League → Emails (0.24.0). Club decision, 8 Nov 2026: the league's emails must be
 * easy to change in the admin. Every email in RSL_Mail_Texts (the fixtures emails, the
 * can't-make-it emails to the teams, the ref jobs email) and every line they are put together
 * from: subject and message (or the line's text), the placeholders each can use, the built-in
 * wording (a box left empty, or Reset, uses it), the switches, a preview with made-up data, and
 * Send me a test (to the signed-in admin's own address only, through RSL_Mail::send_now(),
 * never queued). The Club Manager's Emails page was the model (copied, not shared).
 *
 * Menu capability RSL_Access::CAP, so Social League admins can use it. One admin-post action,
 * rsl_emails_action → process() (nonce + RSL_Access::can() first), Post/Redirect/Get back to
 * the card. Saving, checking and resetting are RSL_Mail_Texts' (the data class); a refused save
 * or a preview keeps what was typed in a draft transient for five minutes, shown in its card on
 * the next view. The league's other emails aren't in the registry yet: the screen says so.
 */

if (!defined('ABSPATH')) {
    exit;
}

class RSL_Admin_Emails {

    const PAGE = 'rsl-emails';
    const ACTION = 'rsl_emails_action';
    /** + user id: a refused save or a preview (what was typed, the problems), for the next view. */
    const DRAFT_PREFIX = 'rsl_emails_draft_';
    const DRAFT_SECONDS = 300;

    public function __construct() {
        // After Team Balances (27), before League admins (30).
        add_action('admin_menu', array($this, 'menu'), 28);
        add_action('admin_post_' . self::ACTION, array($this, 'handle'));
    }

    public function menu() {
        add_submenu_page(RSL_Admin::PAGE, 'Emails', 'Emails', RSL_Access::CAP, self::PAGE, array($this, 'render'));
    }

    public function handle() {
        wp_safe_redirect(self::process($_POST));
        exit;
    }

    public static function url($anchor = '') {
        return admin_url('admin.php?page=' . self::PAGE) . ($anchor !== '' ? '#' . $anchor : '');
    }

    // ------------------------------------------------------------------
    // Actions
    // ------------------------------------------------------------------

    /** One action; returns where to go back to. Testable (no exit). */
    public static function process($post) {
        $post = is_array($post) ? $post : array();
        if (!RSL_Access::can() || !isset($post['rsl_nonce']) || !wp_verify_nonce($post['rsl_nonce'], self::ACTION)) {
            self::notice('error', 'Security check failed — please try again.');
            return self::url();
        }
        $do = isset($post['do']) ? sanitize_key($post['do']) : '';
        $key = isset($post['key']) ? sanitize_key($post['key']) : '';
        $kind = isset($post['kind']) && $post['kind'] === 'line' ? 'line' : 'email';
        $emails = RSL_Mail_Texts::emails();
        $lines = RSL_Mail_Texts::lines();
        // Plain text only: unslashed, then sanitised (tags stripped; the message and lines keep their line breaks).
        $subject = isset($post['subject']) && is_string($post['subject']) ? sanitize_text_field(wp_unslash($post['subject'])) : '';
        $body = isset($post['body']) && is_string($post['body']) ? sanitize_textarea_field(wp_unslash($post['body'])) : '';
        $text = isset($post['text']) && is_string($post['text']) ? sanitize_textarea_field(wp_unslash($post['text'])) : '';

        switch ($do) {
            case 'switches':
                $on = isset($post['switch']) && is_array($post['switch']) ? $post['switch'] : array();
                $now = RSL_Mail_Texts::save_switches($on);
                $parts = array();
                foreach (RSL_Mail_Texts::switches() as $k => $s) {
                    $parts[] = $s['label'] . ': ' . (!empty($now[$k]) ? 'on' : 'off');
                }
                self::notice('success', 'Switches saved. ' . implode('. ', $parts) . '.');
                return self::url('switches');

            case 'save_email':
                if (!isset($emails[$key])) {
                    self::notice('error', 'That email no longer exists. Reload the page.');
                    return self::url();
                }
                $r = RSL_Mail_Texts::save_email($key, $subject, $body);
                if (is_wp_error($r)) {
                    $data = $r->get_error_data();
                    self::keep_draft(array('kind' => 'email', 'key' => $key, 'subject' => $subject, 'body' => $body,
                        'problems' => isset($data['problems']) ? (array) $data['problems'] : array(), 'preview' => false));
                    self::notice('error', 'The ' . self::quoted($emails[$key]['label']) . ' email wasn\'t saved. The reason is in red on its card.');
                    return self::url('email-' . $key);
                }
                self::notice('success', RSL_Mail_Texts::is_customised($key)
                    ? 'The ' . self::quoted($emails[$key]['label']) . ' email is saved.'
                    : 'The ' . self::quoted($emails[$key]['label']) . ' email is the same as the built-in wording, so the built-in wording is used.');
                return self::url('email-' . $key);

            case 'reset_email':
                if (!isset($emails[$key])) {
                    self::notice('error', 'That email no longer exists. Reload the page.');
                    return self::url();
                }
                RSL_Mail_Texts::reset_email($key);
                self::notice('success', 'The ' . self::quoted($emails[$key]['label']) . ' email is back to the built-in wording.');
                return self::url('email-' . $key);

            case 'save_line':
                if (!isset($lines[$key])) {
                    self::notice('error', 'That line no longer exists. Reload the page.');
                    return self::url('lines');
                }
                $r = RSL_Mail_Texts::save_line($key, $text);
                if (is_wp_error($r)) {
                    $data = $r->get_error_data();
                    self::keep_draft(array('kind' => 'line', 'key' => $key, 'text' => $text,
                        'problems' => isset($data['problems']) ? (array) $data['problems'] : array(), 'preview' => false));
                    self::notice('error', 'The line ' . self::quoted($lines[$key]['label']) . ' wasn\'t saved. The reason is in red on its card.');
                    return self::url('line-' . $key);
                }
                self::notice('success', RSL_Mail_Texts::line_customised($key)
                    ? 'The line ' . self::quoted($lines[$key]['label']) . ' is saved.'
                    : 'The line ' . self::quoted($lines[$key]['label']) . ' uses the built-in wording.');
                return self::url('line-' . $key);

            case 'reset_line':
                if (!isset($lines[$key])) {
                    self::notice('error', 'That line no longer exists. Reload the page.');
                    return self::url('lines');
                }
                RSL_Mail_Texts::reset_line($key);
                self::notice('success', 'The line ' . self::quoted($lines[$key]['label']) . ' is back to the built-in wording.');
                return self::url('line-' . $key);

            case 'preview':
                // Checks and shows the typed text without saving; the next view puts it back in the boxes.
                if ($kind === 'line') {
                    if (!isset($lines[$key])) {
                        self::notice('error', 'That line no longer exists. Reload the page.');
                        return self::url('lines');
                    }
                    self::keep_draft(array('kind' => 'line', 'key' => $key, 'text' => $text,
                        'problems' => RSL_Mail_Texts::line_problems($key, $text), 'preview' => true));
                    return self::url('line-' . $key);
                }
                if (!isset($emails[$key])) {
                    self::notice('error', 'That email no longer exists. Reload the page.');
                    return self::url();
                }
                self::keep_draft(array('kind' => 'email', 'key' => $key, 'subject' => $subject, 'body' => $body,
                    'problems' => RSL_Mail_Texts::email_problems($key, $subject, $body), 'preview' => true));
                return self::url('email-' . $key);

            case 'test':
                if (!isset($emails[$key])) {
                    self::notice('error', 'That email no longer exists. Reload the page.');
                    return self::url();
                }
                $words = self::send_test($key);
                // What was typed and not saved stays in the boxes: the test used the saved wording.
                $w = RSL_Mail_Texts::wording($key);
                if (isset($post['subject'], $post['body']) && (RSL_Mail_Texts::normalise($subject) !== RSL_Mail_Texts::normalise($w['subject'])
                    || RSL_Mail_Texts::normalise($body) !== RSL_Mail_Texts::normalise($w['body']))) {
                    self::keep_draft(array('kind' => 'email', 'key' => $key, 'subject' => $subject, 'body' => $body, 'problems' => array(), 'preview' => false));
                    $words['message'] .= ' The test used the saved wording, not what is in the boxes now (that isn\'t saved yet).';
                }
                if ($emails[$key]['switch'] !== '' && !RSL_Mail_Texts::enabled($emails[$key]['switch'])) {
                    $words['message'] .= ' This email is switched off, so nobody else gets it.';
                }
                self::notice($words['type'], $words['message']);
                return self::url('email-' . $key);
        }
        self::notice('error', 'Unknown action.');
        return self::url();
    }

    /**
     * Send me a test: each preview of one email (made-up data, the saved wording, the admin's own
     * first name in the greeting) to the signed-in admin's own address, now, through
     * RSL_Mail::send_now() (never queued). Nothing on the form can change the address. A test is
     * never copied to the admin's extra addresses (0.28.0). Returns array(type, message) for the
     * notice.
     */
    public static function send_test($key) {
        $me = wp_get_current_user();
        $address = $me && $me->exists() ? (string) $me->user_email : '';
        if (!is_email($address)) {
            return array('type' => 'error', 'message' => 'Your account has no email address, so there is nowhere to send the test.');
        }
        $shapes = RSL_Mail_Texts::shapes($key);
        $first = RSL_Free_Agents::greeting_name($me->ID);
        $sent = 0;
        $error = '';
        foreach ($shapes as $shape => $label) {
            $s = RSL_Mail_Texts::sample($key, $shape, $first);
            if ($s['subject'] === '') {
                $error = 'the ' . $label . ' preview came out empty.';
                continue;
            }
            // More than one preview: each test names its own, so they can be told apart.
            $subject = '[Test] ' . $s['subject'] . (count($shapes) > 1 ? ' (' . $label . ')' : '');
            if (RSL_Mail::send_now($address, $subject, $s['body'], false)) {
                $sent++;
            } else {
                $error = RSL_Mail::last_error();
            }
        }
        $total = count($shapes);
        if ($sent === $total) {
            return array('type' => 'success', 'message' => 'Sent ' . $sent . ' test email' . ($sent === 1 ? '' : 's') . ' to ' . $address . '.');
        }
        if ($sent === 0) {
            return array('type' => 'error', 'message' => ($total === 1 ? 'The test email couldn\'t be sent: ' : 'The test emails couldn\'t be sent: ') . $error);
        }
        return array('type' => 'error', 'message' => 'Sent ' . $sent . ' of ' . $total . ' test emails to ' . $address . '. '
            . ($total - $sent === 1 ? 'The other couldn\'t be sent: ' : 'The others couldn\'t be sent: ') . $error);
    }

    private static function quoted($label) {
        return '“' . $label . '”';
    }

    private static function notice($type, $message) {
        set_transient(RSL_Admin::NOTICE_PREFIX . get_current_user_id(), array('type' => $type, 'message' => $message), 60);
    }

    private static function take_notice() {
        $key = RSL_Admin::NOTICE_PREFIX . get_current_user_id();
        $n = get_transient($key);
        delete_transient($key);
        return is_array($n) ? '<div class="notice notice-' . ($n['type'] === 'error' ? 'error' : 'success') . ' is-dismissible"><p>' . esc_html($n['message']) . '</p></div>' : '';
    }

    private static function keep_draft($draft) {
        set_transient(self::DRAFT_PREFIX . get_current_user_id(), $draft, self::DRAFT_SECONDS);
    }

    /** The draft for this view (taken: shown once), or null. */
    private static function take_draft() {
        $key = self::DRAFT_PREFIX . get_current_user_id();
        $d = get_transient($key);
        delete_transient($key);
        return is_array($d) && isset($d['kind'], $d['key']) ? $d : null;
    }

    /** The hidden fields of every form here (the nonce made once a view). */
    private static function fields($extra = array()) {
        static $nonce = null;
        if ($nonce === null) {
            $nonce = wp_create_nonce(self::ACTION);
        }
        $html = '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="rsl_nonce" value="' . esc_attr($nonce) . '">';
        foreach ($extra as $k => $v) {
            $html .= '<input type="hidden" name="' . esc_attr($k) . '" value="' . esc_attr($v) . '">';
        }
        return $html;
    }

    // ------------------------------------------------------------------
    // The screen
    // ------------------------------------------------------------------

    public function render() {
        if (!RSL_Access::can()) {
            return;
        }
        echo self::page_html(); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped below
    }

    /** The whole screen (testable: the tests buffer nothing, they read this). Empty for anyone without RSL_Access::can(). */
    public static function page_html() {
        if (!RSL_Access::can()) {
            return '';
        }
        $draft = self::take_draft();
        $emails = RSL_Mail_Texts::emails();
        $html = '<div class="wrap rsl-emails"><h1>Emails</h1>' . self::take_notice();
        $html .= self::intro();
        $html .= self::switches_box();
        foreach (RSL_Mail_Texts::email_groups() as $group => $heading) {
            $html .= '<h2 class="rsl-em-group-head" id="group-' . esc_attr($group) . '">' . esc_html($heading) . '</h2>';
            foreach ($emails as $key => $e) {
                if ($e['group'] === $group) {
                    $html .= self::email_card($key, $e, $draft);
                }
            }
        }
        $html .= self::lines_section($draft);
        $html .= self::script() . '<style>' . self::styles() . '</style></div>';
        return $html;
    }

    private static function intro() {
        $club = RSL_Mail::club_look_available();
        $html = '<div class="rsl-em-intro">'
            . '<p>These are the emails the league sends about each night\'s fixtures, can\'t-make-its and ref jobs. Change any subject, message or line here. Leave a box empty, or press Reset, to use the built-in wording.</p>'
            . '<p>Each email starts with Hi and the person\'s first name, and ends with — Reds Social League. '
            . ($club
                ? 'The club\'s logo, heading and footer are added for you. The first web address alone on its line, under a short line ending in a colon, becomes the button.'
                : 'They go out as plain text, without the club\'s email look, which comes with the Club Manager plugin. Web addresses show as they are.')
            . '</p>'
            . '<p class="rsl-em-other">The league\'s other emails (free agents, placement, invites, approvals and the league contacts\' can\'t-make-it notice) aren\'t editable here yet.</p>'
            . '<p class="rsl-em-nav"><strong>On this page:</strong> <a href="#switches">Switches</a>';
        foreach (RSL_Mail_Texts::email_groups() as $group => $heading) {
            $html .= ' · <a href="#group-' . esc_attr($group) . '">' . esc_html($heading) . '</a>';
        }
        return $html . ' · <a href="#lines">Lines</a></p></div>';
    }

    private static function switches_box() {
        $html = '<div class="rsl-em-box" id="switches"><h2>Switches</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . self::fields(array('do' => 'switches'));
        foreach (RSL_Mail_Texts::switches() as $k => $s) {
            $html .= '<p class="rsl-em-switch"><label><input type="checkbox" name="switch[' . esc_attr($k) . ']" value="1"' . checked(RSL_Mail_Texts::enabled($k), true, false) . '> <strong>'
                . esc_html($s['label']) . '</strong></label><br><span class="description">' . esc_html($s['words']) . '</span></p>';
        }
        $html .= '<p>Switching one off stops it from then on. Switching it back on doesn\'t send what was missed: it starts with the next change or the next night published.</p>'
            . '<p class="description">The league contacts\' email when a team presses Can\'t make it goes either way.</p>'
            . '<p><button type="submit" class="button button-primary">Save switches</button></p></form></div>';
        return $html;
    }

    /** One email's card. */
    private static function email_card($key, $e, $draft) {
        $mine = $draft && $draft['kind'] === 'email' && $draft['key'] === $key ? $draft : null;
        $w = RSL_Mail_Texts::wording($key);
        $subject = $mine ? (string) $mine['subject'] : $w['subject'];
        $body = $mine ? (string) $mine['body'] : $w['body'];
        $problems = $mine ? (array) $mine['problems'] : array();
        $previewing = $mine && !empty($mine['preview']) && !$problems;
        $switches = RSL_Mail_Texts::switches();
        $on = $e['switch'] === '' || RSL_Mail_Texts::enabled($e['switch']);
        $form_id = 'rsl-em-form-' . $key;

        $html = '<div class="rsl-em-card' . ($on ? '' : ' is-off') . '" id="email-' . esc_attr($key) . '">'
            . '<h3>' . esc_html($e['label'])
            . (RSL_Mail_Texts::is_customised($key) ? ' <span class="rsl-em-tag">customised</span>' : '')
            . ($e['switch'] !== '' && isset($switches[$e['switch']])
                ? ' <span class="rsl-em-part">Part of ' . esc_html($switches[$e['switch']]['label']) . ' (' . ($on ? 'on' : 'off') . ')</span>' : '')
            . '</h3>'
            . '<p class="rsl-em-who"><strong>Who:</strong> ' . esc_html($e['to']) . '</p>'
            . '<p class="rsl-em-who"><strong>When:</strong> ' . esc_html($e['when']) . '</p>';
        $html .= self::problems_html($problems, $mine && !empty($mine['preview']));

        $html .= '<div class="rsl-em-grid"><form method="post" class="rsl-em-form" id="' . esc_attr($form_id) . '" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . self::fields(array('kind' => 'email', 'key' => $key))
            . '<label for="' . esc_attr($form_id) . '-subject">Subject</label>'
            . '<input type="text" id="' . esc_attr($form_id) . '-subject" name="subject" value="' . esc_attr($subject) . '" maxlength="' . intval(RSL_Mail_Texts::SUBJECT_MAX) . '">'
            . '<label for="' . esc_attr($form_id) . '-body">Message</label>'
            . '<textarea id="' . esc_attr($form_id) . '-body" name="body" rows="14">' . esc_textarea($body) . '</textarea>'
            . '<p class="rsl-em-buttons">'
            . '<button type="submit" class="button button-primary" name="do" value="save_email">Save</button>'
            . '<button type="submit" class="button" name="do" value="preview">Preview what I typed</button>'
            . '<button type="submit" class="button" name="do" value="test">Send me a test</button>'
            . '<button type="submit" class="button-link rsl-em-reset" name="do" value="reset_email" data-rsl-confirm="' . esc_attr('Use the built-in wording for this email? Your changes to it are deleted.') . '">Reset to built-in</button>'
            . '</p>'
            . '<p class="description">' . esc_html(self::test_words($key)) . '</p>'
            . '</form>'
            . self::placeholders_html($e['values'], $e['lines'], 'Placeholders this email can use')
            . '</div>';

        // The built-in wording, always there, with a button that puts it in the boxes (nothing saved until Save).
        $html .= '<details class="rsl-em-builtin"><summary>Built-in wording' . (RSL_Mail_Texts::is_customised($key) ? '' : ' (in use)') . '</summary>'
            . '<p class="rsl-em-subject"><strong>Subject:</strong> ' . esc_html($e['subject']) . '</p>'
            . '<pre>' . esc_html($e['body']) . '</pre>'
            . '<p><button type="button" class="button" data-rsl-form="' . esc_attr($form_id) . '" data-rsl-fill="' . esc_attr(wp_json_encode(array('subject' => $e['subject'], 'body' => $e['body']))) . '">Use the built-in wording</button>'
            . ' <span class="description">Puts it in the boxes above. Press Save to keep it.</span></p></details>';

        // The preview: the saved wording, or what was just typed (Preview what I typed).
        $typed = $previewing ? array('emails' => array($key => array('subject' => $subject, 'body' => $body))) : null;
        $html .= '<details class="rsl-em-preview"' . ($previewing ? ' open' : '') . '><summary>' . ($previewing ? 'Preview of what you typed (not saved)' : 'Preview') . '</summary>'
            . '<p class="description">' . esc_html($key === 'ref_jobs_open'
                ? 'Made-up details: games without a ref at Example Sports Centre (none in Nothing open). The pay comes from Refs & Supervisors.'
                : 'Made-up details: Block Party against Dig Deep at Example Sports Centre, owing twice the game fee. The fee, the owing limit and the cut-off come from Team Balances.') . '</p>';
        foreach (RSL_Mail_Texts::shapes($key) as $shape => $label) {
            $s = RSL_Mail_Texts::sample($key, $shape, 'Alex', $typed);
            $html .= '<h4>' . esc_html($label) . '</h4><p class="rsl-em-subject"><strong>Subject:</strong> ' . esc_html($s['subject']) . '</p>' . self::email_html($s['subject'], $s['body']);
        }
        $html .= '</details></div>';
        return $html;
    }

    /** The words under an email's buttons: where Send me a test goes and how many emails. */
    private static function test_words($key) {
        $me = wp_get_current_user();
        $address = $me && $me->exists() ? (string) $me->user_email : '';
        $shapes = array_values(RSL_Mail_Texts::shapes($key));
        if (!is_email($address)) {
            return 'Send me a test needs an email address on your account.';
        }
        return 'Send me a test emails the saved wording, with made-up details, to ' . $address . ': '
            . (count($shapes) === 1 ? 'one email.' : count($shapes) . ' emails, one for each preview (' . RSL_Players::list_words($shapes) . ').');
    }

    /** An email as a player would get it: the club look in a frame, else the plain text. */
    private static function email_html($subject, $body) {
        $html = RSL_Mail::preview_html($subject, $body);
        if ($html !== '' && class_exists('TeamOversight_Email') && method_exists('TeamOversight_Email', 'preview_frame')) {
            return TeamOversight_Email::preview_frame($html, 480);
        }
        return '<pre class="rsl-em-plain">' . esc_html($body) . '</pre>';
    }

    private static function problems_html($problems, $preview) {
        if (!$problems) {
            return '';
        }
        $html = '<div class="rsl-em-problems" role="alert"><p><strong>' . ($preview ? 'This can\'t be previewed yet:' : 'This wasn\'t saved:') . '</strong></p>';
        foreach ($problems as $p) {
            $html .= '<p>' . esc_html($p) . '</p>';
        }
        return $html . '</div>';
    }

    /**
     * What an email or line can use: each value placeholder with its meaning (and, for one filled
     * from lines, links to them), then each whole-line placeholder with links to its lines' cards.
     */
    private static function placeholders_html($values, $line_names, $title) {
        $meanings = RSL_Mail_Texts::placeholders();
        $sources = RSL_Mail_Texts::line_sources();
        $all = RSL_Mail_Texts::lines();
        $links = function ($name) use ($sources, $all) {
            $out = array();
            foreach (isset($sources[$name]) ? $sources[$name] : array() as $k) {
                $out[] = '<a href="#line-' . esc_attr($k) . '">' . esc_html($all[$k]['label']) . '</a>';
            }
            return implode(', ', $out);
        };
        $html = '<div class="rsl-em-ph"><h4>' . esc_html($title) . '</h4><dl>';
        foreach ((array) $values as $name) {
            $more = $links($name);
            $html .= '<dt><code>{' . esc_html($name) . '}</code></dt><dd>' . esc_html(isset($meanings[$name]) ? $meanings[$name] : '')
                . ($more !== '' ? '. Its wording: ' . $more . '.' : '') . '</dd>';
        }
        foreach ((array) $line_names as $name) {
            $html .= '<dt><code>{' . esc_html($name) . '}</code></dt><dd>A whole line, on a line of its own: ' . $links($name) . '. Left out, with its blank line, when it doesn\'t apply.</dd>';
        }
        return $html . '</dl></div>';
    }

    private static function lines_section($draft) {
        $lines = RSL_Mail_Texts::lines();
        $emails = RSL_Mail_Texts::emails();
        $html = '<h2 class="rsl-em-group-head" id="lines">Lines</h2>'
            . '<p class="rsl-em-intro">Parts of the emails that change with the reader or the night are written here once, and each email uses the one that fits. '
            . 'For example, the money line in a player\'s weekly email is ' . self::quoted($lines['money_owing']['label']) . ' or ' . self::quoted($lines['money_over']['label'])
            . ', and it is left out when the team owes nothing.</p>';
        foreach (RSL_Mail_Texts::line_groups() as $group => $heading) {
            $mine = $draft && $draft['kind'] === 'line' && isset($lines[$draft['key']]) && $lines[$draft['key']]['group'] === $group;
            $html .= '<details class="rsl-em-lines" id="lines-' . esc_attr($group) . '"' . ($mine ? ' open' : '') . '><summary>' . esc_html($heading) . '</summary>';
            foreach ($lines as $key => $l) {
                if ($l['group'] === $group) {
                    $html .= self::line_card($key, $l, $draft, $emails);
                }
            }
            $html .= '</details>';
        }
        return $html;
    }

    private static function line_card($key, $l, $draft, $emails) {
        $mine = $draft && $draft['kind'] === 'line' && $draft['key'] === $key ? $draft : null;
        $text = $mine ? (string) $mine['text'] : RSL_Mail_Texts::line_text($key);
        $problems = $mine ? (array) $mine['problems'] : array();
        $previewing = $mine && !empty($mine['preview']) && !$problems;
        $form_id = 'rsl-em-line-' . $key;
        $used = array();
        foreach (RSL_Mail_Texts::used_in($key) as $ek) {
            $used[] = '<a href="#email-' . esc_attr($ek) . '">' . esc_html($emails[$ek]['label']) . '</a>';
        }
        $fills = array();
        foreach (RSL_Mail_Texts::builds($key) as $name) {
            $fills[] = '<code>{' . esc_html($name) . '}</code>'; // a game line is part of {games}, {still_on} and {was}
        }
        $html = '<div class="rsl-em-card rsl-em-line" id="line-' . esc_attr($key) . '">'
            . '<h4>' . esc_html($l['label']) . (RSL_Mail_Texts::line_customised($key) ? ' <span class="rsl-em-tag">customised</span>' : '') . '</h4>'
            . '<p class="rsl-em-who"><strong>Fills</strong> ' . RSL_Fixture_Mail::join_words($fills) . ' <strong>in:</strong> ' . implode(', ', $used) . '</p>'
            . '<p class="rsl-em-who"><strong>When:</strong> ' . esc_html($l['when']) . '</p>'
            . self::problems_html($problems, $mine && !empty($mine['preview']))
            . '<div class="rsl-em-grid"><form method="post" class="rsl-em-form" id="' . esc_attr($form_id) . '" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . self::fields(array('kind' => 'line', 'key' => $key))
            . '<label class="screen-reader-text" for="' . esc_attr($form_id) . '-text">' . esc_html($l['label']) . '</label>'
            . '<textarea id="' . esc_attr($form_id) . '-text" name="text" rows="4">' . esc_textarea($text) . '</textarea>'
            . '<p class="rsl-em-buttons">'
            . '<button type="submit" class="button button-primary" name="do" value="save_line">Save</button>'
            . '<button type="submit" class="button" name="do" value="preview">Preview what I typed</button>'
            . '<button type="submit" class="button-link rsl-em-reset" name="do" value="reset_line" data-rsl-confirm="' . esc_attr('Use the built-in wording for this line? Your changes to it are deleted.') . '">Reset to built-in</button>'
            . '</p></form>'
            . self::placeholders_html($l['values'], array(), 'Placeholders this line can use')
            . '</div>';
        if (!$problems) {
            $html .= '<p class="rsl-em-reads"><strong>' . ($previewing ? 'What you typed reads like this (not saved):' : 'Reads like this:') . '</strong> '
                . esc_html(RSL_Mail_Texts::line_sample($key, $previewing && trim($text) !== '' ? $text : null)) . '</p>'; // an empty box is the built-in wording
        }
        $html .= '<details class="rsl-em-builtin"><summary>Built-in wording' . (RSL_Mail_Texts::line_customised($key) ? '' : ' (in use)') . '</summary>'
            . '<pre>' . esc_html($l['text']) . '</pre>'
            . '<p><button type="button" class="button" data-rsl-form="' . esc_attr($form_id) . '" data-rsl-fill="' . esc_attr(wp_json_encode(array('text' => $l['text']))) . '">Use the built-in wording</button>'
            . ' <span class="description">Puts it in the box above. Press Save to keep it.</span></p></details>';
        return $html . '</div>';
    }

    /**
     * The one script (printed once a view): Use the built-in wording sets the boxes' value; Reset
     * asks first; the details holding the element named in the address's hash opens (a link to a
     * line's card, or the card a save came back to). It sets value and open only, never markup.
     */
    private static function script() {
        static $done = false;
        if ($done) {
            return '';
        }
        $done = true;
        return <<<'JS'
<script>
(function () {
    document.addEventListener('click', function (e) {
        var b = e.target && e.target.closest ? e.target.closest('[data-rsl-fill],[data-rsl-confirm]') : null;
        if (!b) { return; }
        if (b.hasAttribute('data-rsl-confirm')) {
            if (!window.confirm(b.getAttribute('data-rsl-confirm'))) { e.preventDefault(); }
            return;
        }
        var form = document.getElementById(b.getAttribute('data-rsl-form') || '');
        var fill = {};
        try { fill = JSON.parse(b.getAttribute('data-rsl-fill') || '{}'); } catch (x) { return; }
        if (!form) { return; }
        Object.keys(fill).forEach(function (n) { var el = form.elements[n]; if (el) { el.value = fill[n]; } });
    });
    function openHash() {
        var id = window.location.hash ? decodeURIComponent(window.location.hash.slice(1)) : '';
        var el = id ? document.getElementById(id) : null;
        if (!el) { return; }
        var shut = false;
        for (var d = el; d; d = d.parentNode && d.parentNode.closest ? d.parentNode.closest('details') : null) {
            if (d.tagName === 'DETAILS' && !d.open) { d.open = true; shut = true; }
        }
        if (shut && el.scrollIntoView) { el.scrollIntoView(); }
    }
    openHash();
    window.addEventListener('hashchange', openHash);
})();
</script>
JS;
    }

    /** The screen's styles (a single-quoted string: no apostrophes in it). */
    public static function styles() {
        return '
            .rsl-emails .rsl-em-intro { max-width: 900px; }
            .rsl-emails .rsl-em-other { font-weight: 600; }
            .rsl-emails .rsl-em-box, .rsl-emails .rsl-em-card { background: #fff; border: 1px solid #c3c4c7; border-radius: 4px; padding: 12px 16px; margin: 12px 0; max-width: 1200px; box-sizing: border-box; }
            .rsl-emails .rsl-em-card.is-off { background: #f6f7f7; }
            .rsl-emails .rsl-em-card h3 { margin: 0 0 6px; }
            .rsl-emails .rsl-em-line h4 { margin: 0 0 4px; font-size: 14px; }
            .rsl-emails .rsl-em-group-head { margin-top: 28px; }
            .rsl-emails .rsl-em-tag { display: inline-block; margin-left: 6px; padding: 1px 8px; border-radius: 9px; font-size: 11px; font-weight: 600; background: #fcf9e8; color: #8a6100; vertical-align: middle; }
            .rsl-emails .rsl-em-part { font-size: 12px; font-weight: 400; color: #646970; margin-left: 6px; }
            .rsl-emails .rsl-em-who { margin: 2px 0; }
            .rsl-emails .rsl-em-switch { margin: 10px 0; }
            .rsl-emails .rsl-em-grid { margin-top: 8px; }
            .rsl-emails .rsl-em-ph { margin-top: 10px; }
            @media (min-width: 1100px) {
                .rsl-emails .rsl-em-grid { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: 20px; align-items: start; }
                .rsl-emails .rsl-em-ph { margin-top: 0; }
            }
            .rsl-emails .rsl-em-form label { display: block; font-weight: 600; margin: 8px 0 2px; }
            .rsl-emails .rsl-em-form input[type=text], .rsl-emails .rsl-em-form textarea { width: 100%; max-width: 100%; box-sizing: border-box; }
            .rsl-emails .rsl-em-form textarea { font-family: Consolas, Monaco, monospace; font-size: 13px; }
            .rsl-emails .rsl-em-buttons { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 10px 0 4px; }
            .rsl-emails .rsl-em-reset { color: #b32d2e; }
            .rsl-emails .rsl-em-ph { background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 4px; padding: 8px 12px; font-size: 12px; }
            .rsl-emails .rsl-em-ph h4 { margin: 0 0 4px; font-size: 13px; }
            .rsl-emails .rsl-em-ph dl { margin: 0; }
            .rsl-emails .rsl-em-ph dt { margin-top: 6px; }
            .rsl-emails .rsl-em-ph dd { margin: 0; }
            .rsl-emails .rsl-em-problems { border-left: 4px solid #d63638; background: #fcf0f1; padding: 4px 12px; margin: 8px 0; color: #8a2424; }
            .rsl-emails .rsl-em-problems p { margin: 4px 0; }
            .rsl-emails .rsl-em-card pre { white-space: pre-wrap; word-wrap: break-word; background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 4px; padding: 8px 10px; font-size: 12px; max-width: 640px; }
            .rsl-emails .rsl-em-card details { margin-top: 8px; }
            .rsl-emails details > summary { cursor: pointer; font-weight: 600; }
            .rsl-emails .rsl-em-lines { margin: 8px 0; max-width: 1200px; }
            .rsl-emails .rsl-em-lines > summary { font-size: 14px; padding: 6px 0; }
            .rsl-emails .rsl-em-subject { background: #f0f0f1; padding: 6px 10px; border-radius: 4px; margin: 6px 0; max-width: 620px; }
            .rsl-emails .rsl-em-reads { background: #f0f6fc; border-left: 4px solid #72aee6; padding: 6px 10px; white-space: pre-wrap; max-width: 860px; }
        ';
    }
}
