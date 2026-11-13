<?php
/**
 * The wording registry (0.24.0): every email the league's fixtures emails
 * send, and every line those emails are put together from, with its
 * built-in wording, the placeholders it can use, who gets it and when, and
 * the switch it belongs to. The admin can change any subject, message or
 * line (Social League > Emails, RSL_Admin_Emails); a box left empty uses the
 * built-in wording, and wording saved identical to the built-in is stored as
 * '' so later improvements to the built-in still reach it.
 *
 * Generic on purpose: an entry has group, label, to, when, switch, subject,
 * body, values, lines and shapes, and may have sample (what builds its
 * previews and test sends; the fixtures emails' made-up night when there is
 * none). A later version moves one of the other league emails in by adding
 * its entry (with its own sample when its values aren't the fixtures emails')
 * and building it through render(); nothing about the storage or the screen
 * changes. The greeting and the sign-off are added by RSL_Mail::letter(),
 * never written here.
 *
 * Options (autoload off): TEXT_OPTION array('emails' => key => array(subject,
 * body), 'lines' => key => text), '' = built-in; SWITCH_OPTION switch => 0|1,
 * missing = on. Neither holds an account id (nothing for RSL_Merge).
 *
 * fill(), fill_line(), problems(), email_problems(), line_problems() and the registry itself
 * are pure (no WordPress), so dev/tests/test-fixture-mail.php runs them standalone. For the
 * screen's previews: sample() (typed wording through $draft, for that one call only, never
 * saved) and line_sample().
 */

if (!defined('ABSPATH')) {
    exit;
}

class RSL_Mail_Texts {

    const TEXT_OPTION = 'rsl_mail_texts';
    const SWITCH_OPTION = 'rsl_mail_switches';
    /**
     * 0.26.0 (a team that owes isn't fixtured): the values taken out, and the email and lines whose
     * wording was about the old limit. Saved text holding a removed value is never used (stale()),
     * and the upgrade drops what was saved for those keys once (forget_owing_wording()), so no email
     * goes out naming an amount a team may owe.
     */
    const REMOVED_VALUES = array('{max_owing}', '{pay_needed}');
    const OWING_EMAILS = array('fx_owing');
    const OWING_LINES = array('money_owing', 'money_over', 'owing_pay', 'owing_paid', 'say_owing');
    const SUBJECT_MAX = 150;
    const BODY_MAX = 4000;
    const LINE_MAX = 600;
    /** As RSL_Mail::BUTTON_LABEL_MAX: a "Label:" line no longer than this names the button under it. */
    const LABEL_MAX = 40;

    /**
     * Typed wording being previewed (the Emails screen's Preview what I typed): array('emails' =>
     * key => array(subject, body), 'lines' => key => text), read by wording() and line_text()
     * before the saved wording, only while sample() builds a preview. Never saved.
     */
    private static $draft = null;
    /** While the screen's line previews are gathered: line key => the values it was first filled with; '@' . email key => the email's values. */
    private static $seen = null;

    /** The common value placeholders of every fixtures and can't-make-it email. */
    const COMMON = array('first_name', 'team', 'team_page', 'league_page', 'email_settings', 'round', 'date', 'short_date', 'season', 'division');
    /** The ref jobs email's own common values. */
    const JOBS_COMMON = array('first_name', 'round', 'date', 'short_date', 'season', 'ref_jobs_page', 'league_page', 'email_settings', 'ref_rate', 'supervisor_rate', 'max_games');
    /** Values that may run over several lines: allowed in a message or a line, never in a subject. */
    const MULTI = array('games', 'now', 'venue_lines');
    /** Line placeholders: each stands alone on its line in a message and is filled from the lines. */
    const LINE_PLACEHOLDERS = array('cutoff_line', 'money_line', 'rego_line', 'captain_lines', 'fixtures_line', 'about_line', 'opt_out_line',
        'owing_line', 'next_line', 'lead_line', 'was_line', 'note_line', 'also_off_line', 'still_on_line', 'another_game_line', 'told_line',
        'fee_line', 'take_back_line', 'back_line', 'ref_jobs_line', 'supervisor_jobs_line', 'jobs_none_line', 'jobs_opt_out_line');

    // ------------------------------------------------------------------
    // The registry
    // ------------------------------------------------------------------

    /** The switches: key => label and what it covers. Default on. */
    public static function switches() {
        return array(
            'fixtures' => array('label' => 'Weekly fixtures emails',
                'words' => 'Each player\'s email when a night\'s fixtures are published, and the emails when that night\'s fixtures change or the night is called off.'),
            'cant_make' => array('label' => 'Can\'t make it emails',
                'words' => 'The emails to the teams in its games when a team presses Can\'t make it, and when it takes that back.'),
            'ref_jobs' => array('label' => 'Ref jobs emails',
                'words' => 'One email to each approved referee and court supervisor when a night\'s fixtures are published.'),
        );
    }

    /** The email groups (the screen's headings), in order. */
    public static function email_groups() {
        return array('weekly' => 'Weekly fixtures', 'changes' => 'Changes to a night', 'cant' => 'Can\'t make it', 'jobs' => 'Ref jobs');
    }

    /** The line groups (the screen's headings), in order. */
    public static function line_groups() {
        return array(
            'cutoff' => 'Can\'t make it rule', 'money' => 'Money', 'owing' => 'Left out for owing', 'late' => 'Joined after the draw',
            'rego' => 'Rego', 'captain' => 'Captain\'s lines', 'links' => 'Links', 'game' => 'Game lines', 'change' => 'Change lines',
            'cant' => 'Can\'t make it lines', 'jobs' => 'Ref jobs lines',
        );
    }

    /**
     * Every editable email: key => array(group, label, to, when, switch, subject, body, values, lines, shapes).
     * values: the value placeholders it can use; lines: the line placeholders it can use.
     */
    public static function emails() {
        static $emails = null;
        if ($emails !== null) {
            return $emails;
        }
        $c = self::COMMON;
        $first = array('player' => 'Player', 'captain' => 'Captain');
        $emails = array(
            'fx_game' => array('group' => 'weekly', 'label' => 'One game', 'switch' => 'fixtures',
                'to' => 'Every player on a team with one game that night. Players who turned the weekly email off don\'t get it; the captain always does, as the captain\'s copy.',
                'when' => '15 minutes after the night is published, and when someone joins the team after that.',
                'subject' => '{round}, {short_date}: {team} v {opponent} at {time}',
                'body' => "{team} plays {opponent} at {time} on {date}, on {court} at {venue}.\n\nYour team page:\n{team_page}\n\n{cutoff_line}\n\n{money_line}\n\n{rego_line}\n\n{captain_lines}\n\n{fixtures_line}\n\n{opt_out_line}",
                'values' => array_merge($c, array('opponent', 'time', 'court', 'venue', 'fee', 'late_fee', 'cutoff', 'fixtures_page')),
                'lines' => array('cutoff_line', 'money_line', 'rego_line', 'captain_lines', 'fixtures_line', 'opt_out_line'),
                'shapes' => $first),
            'fx_double' => array('group' => 'weekly', 'label' => 'Two or more games', 'switch' => 'fixtures',
                'to' => 'Every player on a team with two or more games that night, all of them on. Players who turned the weekly email off don\'t get it; the captain always does.',
                'when' => '15 minutes after the night is published, and when someone joins the team after that.',
                'subject' => '{round}, {short_date}: {team} has {game_count} games',
                'body' => "{team} has {game_count} games on {date}:\n{games}\n\nEach game is a game fee, so that's {games_fees} for the night.\n\nYour team page:\n{team_page}\n\n{cutoff_line}\n\n{money_line}\n\n{rego_line}\n\n{captain_lines}\n\n{fixtures_line}\n\n{opt_out_line}",
                'values' => array_merge($c, array('game_count', 'games', 'games_fees', 'fee', 'late_fee', 'cutoff', 'fixtures_page')),
                'lines' => array('cutoff_line', 'money_line', 'rego_line', 'captain_lines', 'fixtures_line', 'opt_out_line'),
                'shapes' => $first),
            'fx_sit' => array('group' => 'weekly', 'label' => 'Sits out', 'switch' => 'fixtures',
                'to' => 'Every player on a team that was in the draw and has no game. Players who turned the weekly email off don\'t get it; the captain always does.',
                'when' => '15 minutes after the night is published, and when someone joins the team after that.',
                'subject' => '{round}, {short_date}: {team} sits out',
                'body' => "{team} has no game in {round} on {date}: it sits out that night.\n\n{teams_in_draw} {division} teams are in the draw for that night and {teams_playing} of them have a game. Teams take turns to sit out over the season. A team that sits out pays no game fee and is given the {points} turn-up Season Points.\n\n{about_line}\n\nYour team page:\n{team_page}\n\n{money_line}\n\n{rego_line}\n\n{captain_lines}\n\n{fixtures_line}\n\n{opt_out_line}",
                'values' => array_merge($c, array('teams_in_draw', 'teams_playing', 'points', 'about_page', 'fixtures_page')),
                'lines' => array('about_line', 'money_line', 'rego_line', 'captain_lines', 'fixtures_line', 'opt_out_line'),
                'shapes' => $first),
            'fx_week_off' => array('group' => 'weekly', 'label' => 'Week off', 'switch' => 'fixtures',
                'to' => 'Every player on a team with a week off that night. Players who turned the weekly email off don\'t get it; the captain always does.',
                'when' => '15 minutes after the night is published, and when someone joins the team after that.',
                'subject' => '{round}, {short_date}: {team} has the week off',
                'body' => "{team} has the week off: no game in {round} on {date}, and no game fee.\n\nYour team page:\n{team_page}\n\n{money_line}\n\n{rego_line}\n\n{captain_lines}\n\n{opt_out_line}",
                'values' => $c,
                'lines' => array('money_line', 'rego_line', 'captain_lines', 'opt_out_line'),
                'shapes' => $first),
            'fx_owing' => array('group' => 'weekly', 'label' => 'Left out for owing', 'switch' => 'fixtures',
                'to' => 'Every player on a team the fixtures left out because it owed money. Players who turned the weekly email off get it too.',
                'when' => '15 minutes after the night is published. Never on a finals night.',
                'subject' => '{round}, {short_date}: {team} isn\'t in the fixtures',
                'body' => "{team} isn't in the {round} fixtures for {date}. When they were made, the team owed money, and a team that owes is left out.\n\n{owing_line}\n\n{pay_how}\n\nYour team page:\n{team_page}\n\n{rego_line}\n\n{captain_lines}",
                'values' => array_merge($c, array('owing', 'pay_how')),
                'lines' => array('owing_line', 'rego_line', 'captain_lines'),
                'shapes' => $first),
            'fx_late' => array('group' => 'weekly', 'label' => 'Joined after the draw', 'switch' => 'fixtures',
                'to' => 'Every player on a team that joined the league after the night\'s fixtures were made. Players who turned the weekly email off don\'t get it; the captain always does.',
                'when' => '15 minutes after the night is published, or a few minutes after the team is approved or added, and when someone joins the team after that.',
                'subject' => '{round}, {short_date}: no game for {team}',
                'body' => "{team} joined the league after the {round} fixtures were made, so it has no game on {date}.\n\n{next_line}\n\nYour team page:\n{team_page}\n\n{money_line}\n\n{rego_line}\n\n{captain_lines}\n\n{opt_out_line}",
                'values' => $c,
                'lines' => array('next_line', 'money_line', 'rego_line', 'captain_lines', 'opt_out_line'),
                'shapes' => $first),
            'fx_no_games' => array('group' => 'weekly', 'label' => 'No games in the division', 'switch' => 'fixtures',
                'to' => 'Every player on a team whose division has no games that night. Players who turned the weekly email off don\'t get it; the captain always does.',
                'when' => '15 minutes after the night is published, and when someone joins the team after that.',
                'subject' => '{round}, {short_date}: no {division} games',
                'body' => "There are no {division} games in {round} on {date}, so {team} has no game and no game fee that night.\n\nYour team page:\n{team_page}\n\n{money_line}\n\n{rego_line}\n\n{captain_lines}\n\n{opt_out_line}",
                'values' => $c,
                'lines' => array('money_line', 'rego_line', 'captain_lines', 'opt_out_line'),
                'shapes' => $first),
            'fx_changed' => array('group' => 'changes', 'label' => 'Changed', 'switch' => 'fixtures',
                'to' => 'Every player on a team whose games changed since its last email. Players who turned the weekly email off get it too.',
                'when' => 'A few minutes after the night is published again with changes, or after a game is added or removed on a published night.',
                'subject' => '{round}, {short_date}: a change for {team}',
                'body' => "{lead_line}\n\n{now}\n\n{was_line}\n\nYour team page:\n{team_page}\n\n{cutoff_line}\n\n{money_line}\n\n{captain_lines}",
                'values' => array_merge($c, array('now', 'was')),
                'lines' => array('lead_line', 'was_line', 'cutoff_line', 'money_line', 'captain_lines'),
                'shapes' => $first),
            'fx_redoing' => array('group' => 'changes', 'label' => 'Being changed', 'switch' => 'fixtures',
                'to' => 'Players who were already emailed about the night.',
                'when' => 'An hour after the night is unpublished, if it hasn\'t been published again.',
                'subject' => '{round}, {short_date}: the fixtures are being changed',
                'body' => "The league has taken the {round} fixtures for {date} off the website, so what we emailed you about {team}'s night may change. Your team page shows the night again once the fixtures are back up.\n\nYour team page:\n{team_page}",
                'values' => $c,
                'lines' => array(),
                'shapes' => array('one' => 'Player')),
            'fx_back_same' => array('group' => 'changes', 'label' => 'Back up, no change', 'switch' => 'fixtures',
                'to' => 'Players who were told the fixtures were being changed, when their team\'s games are the same.',
                'when' => 'A few minutes after the night is published again.',
                'subject' => '{round}, {short_date}: no change for {team}',
                'body' => "The {round} fixtures for {date} are back up, and nothing has changed for {team}.\n\n{now}\n\nYour team page:\n{team_page}",
                'values' => array_merge($c, array('now')),
                'lines' => array(),
                'shapes' => array('one' => 'Player')),
            'fx_off' => array('group' => 'changes', 'label' => 'Night off', 'switch' => 'fixtures',
                'to' => 'Players who were emailed about the night (and players who turned the weekly email off, on a team that was emailed).',
                'when' => 'A few minutes after the night is made a bye, or removed from the season, after its emails went.',
                'subject' => 'No league games on {short_date}',
                'body' => "{round} on {date} is off: there are no league games that night. {team} isn't charged for it.\n\n{note_line}\n\nYour team page:\n{team_page}",
                'values' => array_merge($c, array('note')),
                'lines' => array('note_line'),
                'shapes' => array('one' => 'Player')),
            'cm_game_off' => array('group' => 'cant', 'label' => 'Game off (the other team pulled out)', 'switch' => 'cant_make',
                'to' => 'Every player on the team whose opponent pressed Can\'t make it.',
                'when' => '5 minutes after the press (1 minute when the night starts within 6 hours), never in the 15 minutes after Publish.',
                'subject' => '{round}, {short_date}: your game against {opponent} is off',
                'body' => "{opponent} can't make {round}, so {team}'s {time} game against them on {date} is off. {team} isn't charged for it.\n\n{also_off_line}\n\n{still_on_line}\n\n{another_game_line}\n\nYour team page:\n{team_page}",
                'values' => array_merge($c, array('opponent', 'time', 'court', 'venue')),
                'lines' => array('also_off_line', 'still_on_line', 'another_game_line'),
                'shapes' => array('one' => 'Player')),
            'cm_pulled_out' => array('group' => 'cant', 'label' => 'Can\'t play (the team that pressed it)', 'switch' => 'cant_make',
                'to' => 'Every player on the team that pressed Can\'t make it. The captain\'s copy says how to take it back.',
                'when' => 'With the other team\'s email.',
                'subject' => '{round}, {short_date}: {team} can\'t play',
                'body' => "{team} can't make {round} on {date}, so it won't play {off_list}.\n\n{told_line}\n\n{fee_line}\n\n{take_back_line}\n\nYour team page:\n{team_page}",
                'values' => array_merge($c, array('off_list', 'opponent', 'time', 'late_fee_total')),
                'lines' => array('told_line', 'fee_line', 'take_back_line'),
                'shapes' => $first),
            'cm_back_on' => array('group' => 'cant', 'label' => 'Back on', 'switch' => 'cant_make',
                'to' => 'Every player on both teams.',
                'when' => 'A few minutes after the can\'t-make-it is withdrawn.',
                'subject' => '{round}, {short_date}: your game against {opponent} is back on',
                'body' => "{back_line}\n\n{now}\n\n{fee_line}\n\n{cutoff_line}\n\nYour team page:\n{team_page}",
                'values' => array_merge($c, array('now', 'opponent', 'time', 'court', 'venue', 'fee', 'back_fees', 'back_team', 'late_fee_total')),
                'lines' => array('back_line', 'fee_line', 'cutoff_line'),
                'shapes' => array('them' => 'Other team', 'us' => 'Own team')),
            'cm_out' => array('group' => 'cant', 'label' => 'No game, pulled out', 'switch' => 'cant_make',
                'to' => 'Someone on a team that told the league it can\'t make the night, once the league has taken its game out of the fixtures, who had no earlier email about the night: usually someone new to the team, or the whole team when it comes before the night\'s first emails. Everyone who had an earlier email gets Changed instead, with the line Now: no game, pulled out.',
                'when' => 'A few minutes after the night is published without the team\'s game, and when someone joins the team after that.',
                'subject' => '{round}, {short_date}: no game for {team}',
                'body' => "{team} told the league it can't make {round} on {date}, so it has no game that night.\n\nYour team page:\n{team_page}\n\n{money_line}\n\n{captain_lines}",
                'values' => $c,
                'lines' => array('money_line', 'captain_lines'),
                'shapes' => $first),
            'ref_jobs_open' => array('group' => 'jobs', 'label' => 'Ref jobs', 'switch' => 'ref_jobs',
                'to' => 'Every approved referee and every court supervisor, except anyone who turned it off on their league page.',
                'when' => '15 minutes after the night is published, once a night. A night in a season that isn\'t the current one waits until that season is made current (the Ref Jobs page shows the current season only). If the night is taken down before someone\'s email went, it goes to them when the night is published again.',
                'subject' => 'Ref jobs for {round}, {short_date}',
                'body' => "The {round} fixtures for {date} are out.\n\n{ref_jobs_line}\n\n{supervisor_jobs_line}\n\n{jobs_none_line}\n\nGo to Ref Jobs:\n{ref_jobs_page}\n\n{jobs_opt_out_line}",
                'values' => self::JOBS_COMMON,
                'lines' => array('ref_jobs_line', 'supervisor_jobs_line', 'jobs_none_line', 'jobs_opt_out_line'),
                'shapes' => array('ref' => 'Referee', 'both' => 'Referee and supervisor', 'none' => 'Nothing open')),
        );
        return $emails;
    }

    /**
     * Every editable line: key => array(group, label, when, text, values, fills).
     * fills: the placeholder the line fills ({cutoff_line}, {pay_how}, {games} ...).
     */
    public static function lines() {
        static $lines = null;
        if ($lines !== null) {
            return $lines;
        }
        $c = self::COMMON;
        $j = self::JOBS_COMMON;
        $cut = array_merge($c, array('cutoff', 'late_fee', 'fee'));
        $money = array_merge($c, array('owing', 'pay_how', 'next_draw', 'next_round', 'next_date', 'draw_date'));
        $draw = array_merge($c, array('next_round', 'next_date', 'draw_date'));
        $game = array_merge($c, array('opponent', 'time', 'court', 'venue'));
        $l = function ($group, $label, $fills, $when, $text, $values) {
            return array('group' => $group, 'label' => $label, 'fills' => $fills, 'when' => $when, 'text' => $text, 'values' => $values);
        };
        $lines = array(
            'cutoff_player' => $l('cutoff', 'Before the cut-off, a player', 'cutoff_line', 'A regular night, before the free cut-off, in a player\'s email.',
                'Can\'t make it? Tell your captain. Captains tell the league on the team page, free until {cutoff}. After that, pulling out costs your team both teams\' fees, {late_fee} a game.', $cut),
            'cutoff_captain' => $l('cutoff', 'Before the cut-off, the captain', 'cutoff_line', 'A regular night, before the free cut-off, in the captain\'s email.',
                'Can\'t make it? Tell the league on your team page. It\'s free until {cutoff}. After that, pulling out costs your team both teams\' fees, {late_fee} a game.', $cut),
            'cutoff_passed_player' => $l('cutoff', 'After the cut-off, a player', 'cutoff_line', 'A regular night, an email made after the free cut-off, a player.',
                'Can\'t make it? Tell your captain now. The free cut-off has passed, so pulling out costs your team both teams\' fees, {late_fee} a game.', $cut),
            'cutoff_passed_captain' => $l('cutoff', 'After the cut-off, the captain', 'cutoff_line', 'A regular night, an email made after the free cut-off, the captain.',
                'Can\'t make it? Tell the league on your team page now. The free cut-off has passed, so pulling out costs your team both teams\' fees, {late_fee} a game.', $cut),
            'cutoff_finals_player' => $l('cutoff', 'Finals, a player', 'cutoff_line', 'A finals night, a player.',
                'Can\'t make it? Tell your captain straight away.', $cut),
            'cutoff_finals_captain' => $l('cutoff', 'Finals, the captain', 'cutoff_line', 'A finals night, the captain.',
                'Can\'t make it? Tell the league straight away. The team page\'s Can\'t make it button doesn\'t work for finals.', $cut),

            'money_owing' => $l('money', 'Owes money, no draw to come', 'money_line', 'The team owes money and no later regular night is still to be drawn.',
                '{team} owes {owing}. {pay_how}', $money),
            'money_over' => $l('money', 'Owes money, a draw to come', 'money_line', 'The team owes money and a later regular night is still to be drawn.',
                '{team} owes {owing}. Pay it before {next_draw}: a team that owes money when fixtures are made is left out of them. {pay_how}', $money),
            'pay_online' => $l('money', 'How to pay: online', 'pay_how', 'Online top-ups are set up (the top-up product is chosen on Team Balances).',
                'Anyone on the team can pay on the team page.', $c),
            'pay_direct' => $l('money', 'How to pay: not online', 'pay_how', 'Online top-ups aren\'t set up.',
                'Online payment isn\'t set up yet, so pay the league directly.', $c),
            'next_draw_dated' => $l('money', 'The next draw, with its date', 'next_draw', 'The next draw\'s fixtures come out today or later.',
                'the {next_round} fixtures, which come out on {draw_date}', $draw),
            'next_draw_undated' => $l('money', 'The next draw, no date', 'next_draw', 'The day the next draw\'s fixtures were due has passed.',
                'the {next_round} fixtures', $draw),

            'owing_pay' => $l('owing', 'Still owes', 'owing_line', 'Still owes money, and a later regular night is still to be drawn.',
                'It owes {owing} now. To be in the next draw, pay it before {next_draw}.', $money),
            'owing_paid' => $l('owing', 'Owes nothing now', 'owing_line', 'Owes nothing now, and a later regular night is still to be drawn.',
                'It owes nothing now, so it\'s in line for the next draw: {next_draw}.', $money),
            'owing_last' => $l('owing', 'No more rounds', 'owing_line', 'No later regular night this season, and the team still owes money.',
                'It owes {owing} now. There are no more regular rounds this season.', $money),

            'late_next' => $l('late', 'Into the next draw', 'next_line', 'A later regular night is still to be drawn.',
                'It goes into the next draw: {next_draw}.', array_merge($draw, array('next_draw'))),
            'late_last' => $l('late', 'No more rounds', 'next_line', 'No later regular night is still to be drawn.',
                'There are no more regular rounds this season.', $draw),

            'rego' => $l('rego', 'Not cleared to play', 'rego_line', 'The reader isn\'t cleared to play this season and the shop sells a rego for it.',
                'You\'re not cleared to play yet. Unless you\'re a full or life club member, pay your social rego ({rego_cost}) before you play. Pay on your league page: {league_page}', array_merge($c, array('rego_cost'))),
            'rego_none' => $l('rego', 'Not cleared, nothing on sale', 'rego_line', 'The reader isn\'t cleared to play this season and the shop sells nothing that would clear them.',
                'You\'re not cleared to play yet. Unless you\'re a full or life club member, you need a social rego before you play. Ask the league how to pay it.', $c),

            'not_cleared' => $l('captain', 'Teammates not cleared', 'captain_lines', 'The captain\'s copy, when a teammate isn\'t cleared to play this season.',
                'Not cleared to play yet: {names}. Each of them can see how to get cleared on their own league page.', array_merge($c, array('names'))),
            'two_asked_one' => $l('captain', 'Asked for two games, got one', 'captain_lines', 'The captain\'s copy, when the team asked for two games and the draw gave it one.',
                '{team} asked for two games on {date}. The draw gave it one.', $c),

            'fixtures_line' => $l('links', 'The fixtures page', 'fixtures_line', 'The night is in the current season and the Fixtures & Results page is set up.',
                'Every {round} game: {fixtures_page}', array_merge($c, array('fixtures_page'))),
            'about_line' => $l('links', 'How the league works', 'about_line', 'The How the league works page is set (Social League > Registration).',
                'How the league works: {about_page}', array_merge($c, array('about_page'))),
            'opt_out' => $l('links', 'Turning the weekly email off', 'opt_out_line', 'A player\'s weekly email (never the captain\'s).',
                'Don\'t want this weekly email? Turn it off on your league page: {email_settings}', $c),
            'jobs_opt_out' => $l('links', 'Turning the ref jobs email off', 'jobs_opt_out_line', 'Every ref jobs email.',
                'Don\'t want these emails? Turn them off on your league page: {email_settings}', $j),

            'game_line' => $l('game', 'A game that\'s on', 'games', 'Each game that\'s on, in a list of games.',
                '{time} on {court} at {venue} v {opponent}', $game),
            'game_line_off' => $l('game', 'A game off: the other team can\'t make it', 'games', 'Each game that\'s off because the other team can\'t make it.',
                '{time} on {court} at {venue} v {opponent} (off: {opponent} can\'t make it)', $game),
            'game_line_pulled' => $l('game', 'A game off: your team can\'t make it', 'games', 'Each game that\'s off because the reader\'s team can\'t make it.',
                '{time} on {court} at {venue} v {opponent} (off: {team} can\'t make it)', $game),

            'say_game' => $l('change', 'Now: one game', 'now', 'The team has one game, on.',
                '{team} plays {opponent} at {time} on {date}, on {court} at {venue}.', $game),
            'say_games' => $l('change', 'Now: two or more games', 'now', 'The team has two or more games (any off ones are marked).',
                "{team} has {game_count} games on {date}:\n{games}", array_merge($c, array('game_count', 'games'))),
            'say_game_off' => $l('change', 'Now: its game is off', 'now', 'The team\'s one game is off because the other team can\'t make it.',
                '{team}\'s game against {opponent} on {date} is off: {opponent} can\'t make it.', $game),
            'say_pulled' => $l('change', 'Now: it can\'t play', 'now', 'Every game is off because the team can\'t make it.',
                '{team} can\'t make {round}, so it won\'t play {off_list} on {date}.', array_merge($c, array('off_list'))),
            'say_out' => $l('change', 'Now: no game, pulled out', 'now', 'No game left, and the team told the league it can\'t make it.',
                '{team} has no game on {date}: it told the league it can\'t make that night.', $c),
            'say_sit' => $l('change', 'Now: sits out', 'now', 'The team sits out.',
                '{team} has no game on {date}: it sits out that night.', $c),
            'say_week_off' => $l('change', 'Now: week off', 'now', 'The team has the week off.',
                '{team} has the week off, so it has no game on {date}.', $c),
            'say_owing' => $l('change', 'Now: left out for owing', 'now', 'The team was left out for owing.',
                '{team} isn\'t in the fixtures for {date}: when they were made, it owed money.', array_merge($c, array('owing'))),
            'say_late' => $l('change', 'Now: joined after the draw', 'now', 'The team joined after the fixtures were made.',
                '{team} has no game on {date}: it joined the league after the fixtures were made.', $c),
            'say_no_games' => $l('change', 'Now: no games in the division', 'now', 'The team\'s division has no games that night.',
                'There are no {division} games on {date}, so {team} has no game.', $c),
            'say_none' => $l('change', 'Now: no game', 'now', 'No game (a finals night, or nothing else applies).',
                '{team} has no game on {date}.', $c),
            'changed_lead' => $l('change', 'Changed: first line', 'lead_line', 'A change, to a reader who got an earlier email about the night.',
                '{round} on {date} has changed since we emailed you.', $c),
            'changed_lead_opted' => $l('change', 'Changed: first line, weekly email off', 'lead_line', 'A change, to a player who turned the weekly email off and got no earlier email.',
                '{round} on {date} has changed. You turned off the weekly email, but changes to your team\'s night still come.', $c),
            'back_lead' => $l('change', 'Back on: first line', 'lead_line', 'The team was last told the night is off.',
                '{round} on {date} is back on.', $c),
            'was' => $l('change', 'Before the change', 'was_line', 'Every change email.',
                'Before the change: {was}.', array_merge($c, array('was'))),
            'was_no_game' => $l('change', 'Before the change: no game', 'was', 'The earlier email had no game.',
                'no game', $c),
            'night_note' => $l('change', 'The league\'s note', 'note_line', 'A night called off, when it has a note.',
                'The league\'s note: {note}', array_merge($c, array('note'))),

            'also_off' => $l('cant', 'Also off', 'also_off_line', 'More than one of the team\'s games went off at once.',
                'Also off: {also_off}.', array_merge($c, array('also_off'))),
            'still_on' => $l('cant', 'Still on', 'still_on_line', 'The team has another game that night still on.',
                'Still on that night: {still_on}.', array_merge($c, array('still_on'))),
            'another_game' => $l('cant', 'Another game', 'another_game_line', 'Weekly fixtures emails are switched on and the night hasn\'t started (another game means a change to the fixtures, which is emailed; once the night has started, only can\'t-make-it emails go).',
                'If the league puts another game for {team} in the fixtures before the night starts, you\'ll get an email about it.', $c),
            'told' => $l('cant', 'Who is told', 'told_line', 'The other teams are emailed that the game is off.',
                'We\'re emailing {told_teams} to say so.', array_merge($c, array('told_teams'))),
            'fee_late' => $l('cant', 'Late fee', 'fee_line', 'The team pulled out after the free cut-off and pays a late fee.',
                '{team} pulled out after the free cut-off, so it pays both teams\' game fees: {late_fee_total}, on the team balance.', array_merge($c, array('late_fee_total', 'fee'))),
            'fee_free' => $l('cant', 'No late fee', 'fee_line', 'The team pulled out before the free cut-off.',
                '{team} pulled out before the free cut-off, so there\'s no late fee, and no game fee for a game that\'s off.', array_merge($c, array('fee'))),
            'fee_other_first' => $l('cant', 'The other team was out first', 'fee_line', 'Late, with one game, and the other team had already pulled out of it.',
                'The other team had already pulled out, so there\'s no late fee.', array_merge($c, array('fee'))),
            'fee_others_first' => $l('cant', 'The other teams were out first', 'fee_line', 'Late, with two or more games, and every other team had already pulled out.',
                'The other teams had already pulled out, so there\'s no late fee.', array_merge($c, array('fee'))),
            'take_back' => $l('cant', 'Taking it back', 'take_back_line', 'The captain\'s copy, while the can\'t-make-it can still be taken back.',
                'If {team} can play after all, press We can make it after all on the team page. That works until the league marks it sorted or the night starts.', $c),
            'back_them' => $l('cant', 'Back on: the other team', 'back_line', 'The other team\'s can\'t-make-it was withdrawn.',
                '{back_team} can make {round} after all, so your game against them is back on.', array_merge($c, array('back_team', 'opponent'))),
            'back_us' => $l('cant', 'Back on: your team', 'back_line', 'The team\'s own can\'t-make-it was withdrawn.',
                '{team} can make {round} after all.', $c),
            'fee_back' => $l('cant', 'Fees back on', 'fee_line', 'A game is back on and no late fee comes off.',
                'Game fees back on the team balance: {back_fees}.', array_merge($c, array('back_fees', 'fee'))),
            'fee_back_late' => $l('cant', 'Late fee off, fees back on', 'fee_line', 'The team\'s withdrawn can\'t-make-it had carried a late fee.',
                'The {late_fee_total} late fee is off the team balance, and the usual game fees are back on: {back_fees}.', array_merge($c, array('late_fee_total', 'back_fees', 'fee'))),

            'jobs_ref' => $l('jobs', 'Games without a ref', 'ref_jobs_line', 'The reader is an approved referee and some games have no ref.',
                "Games without a ref: {open_count}. A game pays {ref_rate}, and you can take up to {max_games} a night.\n{venue_lines}", array_merge($j, array('open_count', 'venue_lines'))),
            'jobs_venue' => $l('jobs', 'Each venue', 'venue_lines', 'One line for each venue with games that have no ref.',
                '{venue}: {games_words}, starting {times}', array_merge($j, array('venue', 'games_words', 'times'))),
            'jobs_supervisor' => $l('jobs', 'Supervisor wanted', 'supervisor_jobs_line', 'The reader is a court supervisor and a venue with games has no supervisor.',
                'Court supervisor wanted at {sup_venues}. It pays {supervisor_rate} a night.', array_merge($j, array('sup_venues'))),
            'jobs_none' => $l('jobs', 'Nothing open', 'jobs_none_line', 'Nothing the reader can claim is open.',
                'The jobs you can claim that night are all taken.', $j),
        );
        // The game lines build more than {games} (builds(): every value a line is part of): the games
        // still on in Game off, the other games off in it, and what the team had before a change.
        // never_in: emails a line can't reach through what it builds (Two or more games has every game on).
        $lines['game_line']['builds'] = array('games', 'still_on', 'was');
        $lines['game_line_off']['builds'] = array('games', 'also_off', 'was');
        $lines['game_line_off']['never_in'] = array('fx_double');
        $lines['game_line_pulled']['builds'] = array('games', 'was');
        $lines['game_line_pulled']['never_in'] = array('fx_double');
        return $lines;
    }

    /** Every value (or line placeholder) a line is part of: its 'builds', else the one it fills. */
    public static function builds($line_key) {
        $lines = self::lines();
        if (!isset($lines[$line_key])) {
            return array();
        }
        return isset($lines[$line_key]['builds']) ? array_values((array) $lines[$line_key]['builds']) : array($lines[$line_key]['fills']);
    }

    /** What each value placeholder means (the screen lists these beside each box). */
    public static function placeholders() {
        return array(
            'first_name' => 'The reader\'s first name',
            'team' => 'The reader\'s team',
            'team_page' => 'The team\'s page (its own line, under a short line ending in a colon, becomes the button)',
            'league_page' => 'The reader\'s league page',
            'email_settings' => 'Where the reader turns these emails off (their league page)',
            'fixtures_page' => 'The night on the Fixtures & Results page',
            'about_page' => 'The How the league works page',
            'round' => 'The round: Round 3, Finals',
            'date' => 'The night\'s date: Sunday 15 November',
            'short_date' => 'The night\'s date, short: Sun 15 Nov',
            'season' => 'The season: 2026 Post-season',
            'division' => 'The team\'s division: Ranked or Unranked',
            'opponent' => 'The other team (the first game)',
            'time' => 'The game\'s start: 7pm',
            'court' => 'The game\'s court',
            'venue' => 'The game\'s venue',
            'games' => 'Every game, one per line',
            'game_count' => 'How many games the team has that night',
            'fee' => 'The game fee',
            'games_fees' => 'The game fees for the team\'s games that night',
            'late_fee' => 'The late fee for one game (both teams\' fees)',
            'cutoff' => 'The free cut-off: 7pm Friday 13 November',
            'owing' => 'What the team owes now',

            'pay_how' => 'How to pay (a line of its own, see the Money lines)',
            'next_round' => 'The next round still to be drawn',
            'next_date' => 'Its date',
            'draw_date' => 'When its fixtures come out',
            'next_draw' => 'The next draw in words (see the Money lines)',
            'teams_in_draw' => 'Teams in the division\'s draw that night',
            'teams_playing' => 'Of them, the teams with a game',
            'points' => 'The turn-up Season Points',
            'note' => 'The league\'s note on the night',
            'now' => 'What the team has that night now (see the Change lines)',
            'was' => 'What the team had before the change',
            'off_list' => 'The games the team pulls out of: Dig Deep at 7pm or Set Point at 8pm',
            'still_on' => 'The team\'s games still on',
            'told_teams' => 'The other teams emailed that the game is off',
            'also_off' => 'The team\'s other games that went off',
            'back_fees' => 'The game fees back on the balance',
            'late_fee_total' => 'The late fees the can\'t-make-it carries',
            'back_team' => 'The team whose can\'t-make-it was withdrawn',
            'rego_cost' => 'What the shop sells: $15 for 2026 Post-season or $40 for 12 months',
            'names' => 'First names of teammates not cleared to play',
            'ref_jobs_page' => 'The Ref Jobs page for the night (its own line, under a short line ending in a colon, becomes the button)',
            'open_count' => 'Games without a ref',
            'venue_lines' => 'One line for each venue with games without a ref',
            'games_words' => '1 game, 10 games',
            'times' => 'at 7pm, or between 7pm and 9pm',
            'sup_venues' => 'The venues with no supervisor',
            'ref_rate' => 'What a game pays a ref',
            'supervisor_rate' => 'What a night pays a supervisor',
            'max_games' => 'The most games one ref can take a night',
        );
    }

    /** Placeholder => the line keys that build it (the screen's links to their cards): {games}, {still_on} and {was} lead to the game lines. */
    public static function line_sources() {
        $out = array();
        foreach (array_keys(self::lines()) as $key) {
            foreach (self::builds($key) as $name) {
                $out[$name][] = $key;
            }
        }
        return $out;
    }

    /** Which emails each line is used in: line key => list of email keys (through every value it builds). */
    public static function used_in($line_key) {
        $lines = self::lines();
        if (!isset($lines[$line_key])) {
            return array();
        }
        $never = isset($lines[$line_key]['never_in']) ? (array) $lines[$line_key]['never_in'] : array();
        $out = array();
        foreach (self::emails() as $key => $e) {
            if (in_array($key, $never, true)) {
                continue;
            }
            foreach (self::builds($line_key) as $fills) {
                if (in_array($fills, $e['lines'], true) || in_array($fills, $e['values'], true) || self::fills_inside($fills, $e)) {
                    $out[] = $key;
                    break;
                }
            }
        }
        return $out;
    }

    /** A line that fills a value used only inside other lines (game lines, next_draw, pay_how ...) is used where those lines are. */
    private static function fills_inside($fills, $email) {
        foreach (self::lines() as $line) {
            if (in_array($fills, $line['values'], true) && (in_array($line['fills'], $email['lines'], true) || in_array($line['fills'], $email['values'], true))) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------
    // Switches
    // ------------------------------------------------------------------

    /** Is this switch on? Missing = on. */
    public static function enabled($switch) {
        $s = function_exists('get_option') ? get_option(self::SWITCH_OPTION, array()) : array();
        return !(is_array($s) && isset($s[$switch]) && !$s[$switch]);
    }

    /** Save every switch: $on is switch => truthy (a checkbox left out is off). Only known keys. */
    public static function save_switches($on) {
        $on = is_array($on) ? $on : array();
        $out = array();
        foreach (array_keys(self::switches()) as $k) {
            $out[$k] = !empty($on[$k]) ? 1 : 0;
        }
        update_option(self::SWITCH_OPTION, $out, false);
        return $out;
    }

    // ------------------------------------------------------------------
    // Saved wording
    // ------------------------------------------------------------------

    private static function saved() {
        $t = function_exists('get_option') ? get_option(self::TEXT_OPTION, array()) : array();
        $t = is_array($t) ? $t : array();
        return array('emails' => isset($t['emails']) && is_array($t['emails']) ? $t['emails'] : array(),
            'lines' => isset($t['lines']) && is_array($t['lines']) ? $t['lines'] : array());
    }

    /** Does a saved text hold a value the emails no longer fill (it would print as typed, braces and all)? */
    public static function stale($text) {
        foreach (self::REMOVED_VALUES as $value) {
            if (strpos((string) $text, $value) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * The 0.26.0 upgrade, once: drop the wording saved for the owing email and lines, which was
     * written for the old limit. The built-in text is used from then on; an admin can change it
     * again on Social League > Emails. Returns how many saved texts were dropped.
     */
    public static function forget_owing_wording() {
        $t = get_option(self::TEXT_OPTION, array());
        if (!is_array($t)) {
            return 0;
        }
        $dropped = 0;
        foreach (self::OWING_EMAILS as $key) {
            if (isset($t['emails'][$key])) {
                unset($t['emails'][$key]);
                $dropped++;
            }
        }
        foreach (self::OWING_LINES as $key) {
            if (isset($t['lines'][$key])) {
                unset($t['lines'][$key]);
                $dropped++;
            }
        }
        if ($dropped) {
            update_option(self::TEXT_OPTION, $t, false);
        }
        return $dropped;
    }

    /** An email's wording as used now: array(subject, body), the saved text or else the built-in, field by field. */
    public static function wording($key) {
        $emails = self::emails();
        if (!isset($emails[$key])) {
            return array('subject' => '', 'body' => '');
        }
        if (is_array(self::$draft) && isset(self::$draft['emails'][$key]) && is_array(self::$draft['emails'][$key])) {
            $s = self::$draft['emails'][$key]; // a preview of typed wording (blank = built-in, as when saved)
        } else {
            $saved = self::saved();
            $s = isset($saved['emails'][$key]) && is_array($saved['emails'][$key]) ? $saved['emails'][$key] : array();
        }
        return array(
            'subject' => isset($s['subject']) && trim((string) $s['subject']) !== '' && !self::stale($s['subject']) ? (string) $s['subject'] : $emails[$key]['subject'],
            'body' => isset($s['body']) && trim((string) $s['body']) !== '' && !self::stale($s['body']) ? (string) $s['body'] : $emails[$key]['body'],
        );
    }

    /** A line's wording as used now: the saved text or else the built-in. */
    public static function line_text($key) {
        $lines = self::lines();
        if (!isset($lines[$key])) {
            return '';
        }
        if (is_array(self::$draft) && isset(self::$draft['lines'][$key])) {
            return trim((string) self::$draft['lines'][$key]) !== '' ? (string) self::$draft['lines'][$key] : $lines[$key]['text'];
        }
        $saved = self::saved();
        return isset($saved['lines'][$key]) && trim((string) $saved['lines'][$key]) !== '' && !self::stale($saved['lines'][$key]) ? (string) $saved['lines'][$key] : $lines[$key]['text'];
    }

    /** Has the admin changed this email (subject or message)? */
    public static function is_customised($key) {
        $saved = self::saved();
        $s = isset($saved['emails'][$key]) && is_array($saved['emails'][$key]) ? $saved['emails'][$key] : array();
        return (isset($s['subject']) && trim((string) $s['subject']) !== '') || (isset($s['body']) && trim((string) $s['body']) !== '');
    }

    public static function line_customised($key) {
        $saved = self::saved();
        return isset($saved['lines'][$key]) && trim((string) $saved['lines'][$key]) !== '';
    }

    /**
     * Save an email's subject and message (the screen unslashes and sanitises them first; this
     * refuses anything that isn't plain text, whoever calls it). Text the same as the built-in is
     * stored as ''. True, or WP_Error('rsl_wording') with the problems (data 'problems'); nothing is
     * written when any problem is found.
     */
    public static function save_email($key, $subject, $body) {
        $emails = self::emails();
        $problems = array_merge(self::email_problems($key, $subject, $body), self::plain_problems($subject, 'subject'), self::plain_problems($body, 'body'));
        if ($problems) {
            return new WP_Error('rsl_wording', 'That wasn\'t saved.', array('problems' => $problems));
        }
        $e = $emails[$key];
        $subject = self::normalise($subject);
        $body = self::normalise($body);
        $t = get_option(self::TEXT_OPTION, array());
        $t = is_array($t) ? $t : array();
        $t['emails'][$key] = array(
            'subject' => $subject === self::normalise($e['subject']) ? '' : $subject,
            'body' => $body === self::normalise($e['body']) ? '' : $body,
        );
        if ($t['emails'][$key]['subject'] === '' && $t['emails'][$key]['body'] === '') {
            unset($t['emails'][$key]);
        }
        update_option(self::TEXT_OPTION, $t, false);
        return true;
    }

    /** Save a line. As save_email(). */
    public static function save_line($key, $text) {
        $lines = self::lines();
        $problems = array_merge(self::line_problems($key, $text), self::plain_problems($text, 'line'));
        if ($problems) {
            return new WP_Error('rsl_wording', 'That wasn\'t saved.', array('problems' => $problems));
        }
        $text = self::normalise($text);
        $t = get_option(self::TEXT_OPTION, array());
        $t = is_array($t) ? $t : array();
        if ($text === '' || $text === self::normalise($lines[$key]['text'])) {
            unset($t['lines'][$key]);
        } else {
            $t['lines'][$key] = $text;
        }
        update_option(self::TEXT_OPTION, $t, false);
        return true;
    }

    public static function reset_email($key) {
        $t = get_option(self::TEXT_OPTION, array());
        $t = is_array($t) ? $t : array();
        unset($t['emails'][$key]);
        update_option(self::TEXT_OPTION, $t, false);
        return true;
    }

    public static function reset_line($key) {
        $t = get_option(self::TEXT_OPTION, array());
        $t = is_array($t) ? $t : array();
        unset($t['lines'][$key]);
        update_option(self::TEXT_OPTION, $t, false);
        return true;
    }

    /** Why an email's typed subject and message can't be used (save_email() and the screen's preview): plain sentences, none when fine. */
    public static function email_problems($key, $subject, $body) {
        $emails = self::emails();
        if (!isset($emails[$key])) {
            return array('That email no longer exists. Reload the page.');
        }
        $e = $emails[$key];
        return array_values(array_unique(array_merge(
            self::problems(self::normalise($subject), $e['values'], $e['lines'], $e['label'], 'subject'),
            self::problems(self::normalise($body), $e['values'], $e['lines'], $e['label'], 'body')
        )));
    }

    /** Why a line's typed text can't be used: plain sentences, none when fine. */
    public static function line_problems($key, $text) {
        $lines = self::lines();
        if (!isset($lines[$key])) {
            return array('That line no longer exists. Reload the page.');
        }
        return array_values(array_unique(self::problems(self::normalise($text), $lines[$key]['values'], array(), $lines[$key]['label'], 'line')));
    }

    /**
     * The data rule behind the screen's own sanitising: saved wording is plain text. A sentence when
     * sanitize_text_field() (a subject) or sanitize_textarea_field() (a message or a line) would
     * change the text beyond its line endings, trailing spaces and, in a subject, runs of spaces.
     */
    private static function plain_problems($text, $where) {
        $text = (string) $text;
        if (trim($text) === '' || !function_exists('sanitize_text_field')) {
            return array();
        }
        if ($where === 'subject') {
            $same = trim(preg_replace('/[\r\n\t ]+/', ' ', $text)) === sanitize_text_field($text);
        } else {
            $same = self::normalise($text) === self::normalise(sanitize_textarea_field($text));
        }
        if ($same) {
            return array();
        }
        $what = $where === 'subject' ? 'The subject' : ($where === 'line' ? 'A line' : 'The message');
        return array($what . ' is plain text: no HTML tags, and no codes like %20.');
    }

    /** Line endings to \n, trailing spaces off each line, the whole trimmed (how saved text is compared and stored). */
    public static function normalise($text) {
        $text = str_replace(array("\r\n", "\r"), "\n", (string) $text);
        return trim(implode("\n", array_map('rtrim', explode("\n", $text))));
    }

    // ------------------------------------------------------------------
    // Checking (pure)
    // ------------------------------------------------------------------

    /**
     * Why typed wording can't be used: a list of plain sentences ('' text is never refused, it
     * means the built-in). $values / $lines: the value and line placeholders allowed here;
     * $label: the email's (or line's) label; $where: 'subject', 'body' or 'line'.
     */
    public static function problems($text, $values, $lines, $label, $where) {
        $text = str_replace(array("\r\n", "\r"), "\n", (string) $text);
        $out = array();
        if (trim($text) === '') {
            return $out;
        }
        $max = $where === 'subject' ? self::SUBJECT_MAX : ($where === 'line' ? self::LINE_MAX : self::BODY_MAX);
        if (self::length($text) > $max) {
            $out[] = $where === 'subject' ? 'The subject can be up to ' . number_format($max) . ' characters.'
                : ($where === 'line' ? 'A line can be up to ' . number_format($max) . ' characters.' : 'The message can be up to ' . number_format($max) . ' characters.');
        }
        $own_lines = array();
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^\{([a-z_]+)\}$/', trim($line), $m)) {
                $own_lines[$m[1]] = true;
            }
        }
        $what = $where === 'line' ? 'this line' : 'the ' . $label . ' email';
        $beside = $where === 'line' ? 'beside it' : 'beside the message';
        if (preg_match_all('/\{([^{}\n]{0,60})\}/', $text, $all)) {
            foreach (array_unique($all[1]) as $name) {
                $token = '{' . $name . '}';
                if (in_array($name, self::LINE_PLACEHOLDERS, true) && ($where !== 'body' || in_array($name, (array) $lines, true))) {
                    if ($where === 'subject') {
                        $out[] = $token . ' is a whole line, so it can\'t go in the subject.';
                    } elseif ($where === 'line') {
                        $out[] = $token . ' is a whole line, so it can\'t go in another line.';
                    } elseif (empty($own_lines[$name]) || substr_count($text, $token) !== self::own_line_count($text, $token)) {
                        $out[] = $token . ' only works on a line of its own.';
                    }
                    continue;
                }
                if (!in_array($name, (array) $values, true)) {
                    $out[] = $token . ' isn\'t something ' . $what . ' can fill in. The ones it can use are listed ' . $beside . '.';
                    continue;
                }
                if ($where === 'subject' && in_array($name, self::MULTI, true)) {
                    $out[] = $token . ' runs over several lines, so it can\'t go in the subject.';
                }
            }
        }
        return array_values(array_unique($out));
    }

    /** How many lines are exactly this token (trimmed). */
    private static function own_line_count($text, $token) {
        $n = 0;
        foreach (explode("\n", $text) as $line) {
            if (trim($line) === $token) {
                $n++;
            }
        }
        return $n;
    }

    private static function length($text) {
        return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
    }

    // ------------------------------------------------------------------
    // Filling (pure)
    // ------------------------------------------------------------------

    /**
     * Fill a message (pure). $values: name => text (no braces); $lines: line placeholder =>
     * filled text. 1. line endings to \n; 2. every line that is exactly one line placeholder
     * becomes a marker; 3. the value placeholders in ONE strtr() pass (a value with braces, a team
     * typed with {, is never filled again); 4. the markers take the line values last (never
     * re-scanned), an empty one taking its line with it; 5. a line that was exactly one value
     * placeholder and filled to '' goes, and so does a short "Label:" line just above it (an empty
     * {team_page} must not leave a button label with nothing under it); 6. three or more newlines
     * become two, and the whole is trimmed.
     */
    public static function fill($text, $values, $lines = array()) {
        $text = str_replace(array("\r\n", "\r"), "\n", (string) $text);
        $values = is_array($values) ? $values : array();
        $lines = is_array($lines) ? $lines : array();
        $rows = explode("\n", $text);
        $markers = array();
        $drop = "\x00DROP\x00";
        foreach ($rows as $i => $row) {
            if (!preg_match('/^\{([a-z_]+)\}$/', trim($row), $m)) {
                continue;
            }
            $name = $m[1];
            if (in_array($name, self::LINE_PLACEHOLDERS, true)) {
                $marker = "\x00L" . $i . "\x00";
                $markers[$marker] = isset($lines[$name]) ? trim(str_replace(array("\r\n", "\r"), "\n", (string) $lines[$name])) : '';
                $rows[$i] = $marker;
            } elseif (array_key_exists($name, $values) && trim((string) $values[$name]) === '') {
                $rows[$i] = $drop;
                $above = $i - 1;
                if ($above >= 0 && strpos($rows[$above], "\x00") === false) {
                    $label = trim($rows[$above]);
                    if ($label !== '' && substr($label, -1) === ':' && self::length($label) - 1 <= self::LABEL_MAX) {
                        $rows[$above] = $drop;
                    }
                }
            }
        }
        $map = array();
        foreach ($values as $name => $value) {
            $map['{' . $name . '}'] = str_replace(array("\r\n", "\r"), "\n", (string) $value);
        }
        foreach (self::LINE_PLACEHOLDERS as $name) {
            if (!isset($map['{' . $name . '}'])) {
                $map['{' . $name . '}'] = ''; // a whole-line placeholder written inside a line (refused when saved) never shows
            }
        }
        $text = strtr(implode("\n", $rows), $map);
        $out = array();
        foreach (explode("\n", $text) as $row) {
            if ($row === $drop) {
                continue;
            }
            if (isset($markers[$row])) {
                if ($markers[$row] === '') {
                    continue;
                }
                $out[] = $markers[$row];
                continue;
            }
            $out[] = rtrim($row);
        }
        $text = preg_replace("/\n{3,}/", "\n\n", implode("\n", $out));
        return trim($text);
    }

    /** Fill a subject (pure): values only, one strtr(), whitespace to single spaces. */
    public static function fill_subject($text, $values) {
        $map = array();
        foreach ((array) $values as $name => $value) {
            $map['{' . $name . '}'] = (string) $value;
        }
        foreach (self::LINE_PLACEHOLDERS as $name) {
            $map['{' . $name . '}'] = '';
        }
        return trim(preg_replace('/\s+/u', ' ', strtr((string) $text, $map)));
    }

    /** Fill a line's text (pure): one strtr() over its values; line endings to \n, trimmed. */
    public static function fill_line($text, $values) {
        $map = array();
        foreach ((array) $values as $name => $value) {
            $map['{' . $name . '}'] = str_replace(array("\r\n", "\r"), "\n", (string) $value);
        }
        $text = strtr(str_replace(array("\r\n", "\r"), "\n", (string) $text), $map);
        return trim(preg_replace("/\n{3,}/", "\n\n", $text));
    }

    /** An email as used now: array(subject, body), from the saved wording or the built-in. */
    public static function render($key, $values, $lines = array()) {
        if (is_array(self::$seen) && !isset(self::$seen['@' . $key])) {
            self::$seen['@' . $key] = (array) $values;
        }
        $w = self::wording($key);
        return array('subject' => self::fill_subject($w['subject'], $values), 'body' => self::fill($w['body'], $values, $lines));
    }

    /** A line as used now, filled. */
    public static function line($key, $values) {
        if (is_array(self::$seen) && !isset(self::$seen[$key])) {
            self::$seen[$key] = (array) $values;
        }
        return self::fill_line(self::line_text($key), $values);
    }

    // ------------------------------------------------------------------
    // Preview shapes and sample data (made up: no member data, no real team)
    // ------------------------------------------------------------------

    /**
     * What builds an email's previews and test sends from made-up data: the entry's 'sample' (a
     * callable taking the key and the shape and returning array(subject, body) without the greeting,
     * or null), else the fixtures emails' samples (RSL_Fixture_Mail::sample_email(): Block Party,
     * its games, money and cut-off). An email moved in later with values of its own brings its own.
     */
    private static function sampler($key) {
        $emails = self::emails();
        return isset($emails[$key]['sample']) && is_callable($emails[$key]['sample']) ? $emails[$key]['sample'] : array('RSL_Fixture_Mail', 'sample_email');
    }

    /** The preview shapes of an email: shape key => label. */
    public static function shapes($key) {
        $emails = self::emails();
        return isset($emails[$key]) ? $emails[$key]['shapes'] : array();
    }

    /**
     * One preview of an email in one shape: array(subject, body) with the greeting and sign-off, from
     * the wording used now, or, with $draft (array('emails' => key => array(subject, body), 'lines' =>
     * key => text)), from that typed wording as if it were saved (nothing is saved).
     */
    public static function sample($key, $shape, $first_name = 'Alex', $draft = null) {
        $before = self::$draft;
        self::$draft = is_array($draft) ? $draft : null;
        try {
            $made = call_user_func(self::sampler($key), $key, $shape);
        } finally {
            self::$draft = $before;
        }
        if (!$made) {
            return array('subject' => '', 'body' => '');
        }
        return array('subject' => $made['subject'], 'body' => RSL_Mail::letter_text($first_name, $made['body']));
    }

    /**
     * A line filled with the made-up sample data (the Emails screen's one-line preview): its own
     * text (saved, else built-in) or $text as typed. The values are the ones the samples fill it
     * with (every email in every shape is put together once a request to find them), over the
     * values of the emails it is used in, so a line the samples never choose (say the cut-off
     * passed) still reads as it would.
     */
    public static function line_sample($key, $text = null) {
        $lines = self::lines();
        if (!isset($lines[$key])) {
            return '';
        }
        $all = self::sample_values();
        $values = array();
        foreach (self::used_in($key) as $email) {
            if (isset($all['@' . $email])) {
                $values = array_merge($all['@' . $email], $values);
            }
        }
        if (isset($all[$key])) {
            $values = array_merge($values, $all[$key]);
        }
        $text = $text === null ? self::line_text($key) : (string) $text;
        // A value the samples leave empty (no second game off, no How the league works page set)
        // shows what it stands for in brackets, so the line still reads as a sentence.
        $meanings = self::placeholders();
        if (preg_match_all('/\{([a-z_]+)\}/', $text, $m)) {
            foreach ($m[1] as $name) {
                if ((!isset($values[$name]) || trim((string) $values[$name]) === '') && isset($meanings[$name])) {
                    $values[$name] = '[' . $meanings[$name] . ']';
                }
            }
        }
        return self::fill_line($text, $values);
    }

    /** Line key => the values the samples first filled it with; '@' . email key => the email's values. Once a request. */
    private static function sample_values() {
        static $values = null;
        if ($values !== null) {
            return $values;
        }
        $before = self::$seen;
        self::$seen = array();
        try {
            foreach (self::emails() as $key => $e) {
                foreach (array_keys($e['shapes']) as $shape) {
                    call_user_func(self::sampler($key), $key, $shape);
                }
            }
            $values = self::$seen;
        } finally {
            self::$seen = $before;
        }
        return $values;
    }
}
