<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_oksigeniafamily\local;

/**
 * What a request for consent sends: to the adults with an account, a notification of Moodle (in the app, by e-mail or
 * on the site, as each one chose); to those without, an e-mail with their personal link; and, with Oksigenia Marandu, a
 * question with two buttons on WhatsApp or Telegram to whoever signed up there.
 *
 * @package    local_oksigeniafamily
 * @copyright  2026 Oksigenia SL <dev@oksigenia.cc>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class consent_notices {
    /** @var string The notice of Marandu for a request (see local_oksigeniafamily_oksigeniamarandu_notices()). */
    public const MARANDU_NOTICE = 'consent';

    /**
     * Send a request, or its reminder, to the adults of its students.
     *
     * @param int $requestid The request.
     * @param bool $reminder Whether it is the reminder: then only to those whose answer is missing.
     * @param int[]|null $childuserids Only about these students (those just added); all if null.
     * @param int[]|null $adultids Only to these adults (a piece of the sending); all if null.
     * @param int $round The number of this sending: each adult it reaches gets a mark, and running it again skips them.
     *     0 sends without marks.
     * @return array How many went: app (notifications of Moodle), email and marandu (questions queued), and skipped (the
     *     adults this sending had already reached).
     */
    public static function send(
        int $requestid,
        bool $reminder = false,
        ?array $childuserids = null,
        ?array $adultids = null,
        int $round = 0
    ): array {
        global $CFG;

        $sent = ['app' => 0, 'email' => 0, 'marandu' => 0, 'skipped' => 0];
        $request = consent::get($requestid);
        $now = time();
        if (!$request || !consent::is_open($request, $now)) {
            return $sent;
        }
        $site = format_string(get_site()->fullname, true, ['context' => \context_system::instance()]);

        $recipients = consent::recipients($request, $reminder, $childuserids);
        if ($adultids !== null) {
            $recipients = array_intersect_key($recipients, array_flip($adultids));
        }
        $reached = $round ? self::reached($requestid, $round, array_keys($recipients)) : [];
        // The students and the accounts of the adults in a few queries, not one each.
        $students = self::users(array_merge([], ...array_column($recipients, 'children')), 'id, firstname, lastname, deleted');
        $accounts = self::users(array_map(fn($recipient) => (int) $recipient['adult']->userid, $recipients), '*');

        foreach ($recipients as $adultid => $recipient) {
            if (isset($reached[$adultid])) {
                $sent['skipped']++;
                continue;
            }
            $adult = $recipient['adult'];
            $children = [];
            foreach ($recipient['children'] as $childuserid) {
                $child = $students[$childuserid] ?? null;
                if ($child && empty($child->deleted)) {
                    $children[$childuserid] = $child;
                }
            }
            if ($children) {
                $user = !empty($adult->userid) ? ($accounts[(int) $adult->userid] ?? null) : null;
                $usable = $user && empty($user->deleted) && empty($user->suspended);
                $lang = $usable && !empty($user->lang) ? $user->lang : $CFG->lang;
                $previous = force_current_language($lang);
                try {
                    if ($usable) {
                        $sent['app'] += self::to_user($request, $user, $children, $site, $reminder, $adult) ? 1 : 0;
                    } else if (!empty($adult->email) && validate_email($adult->email)) {
                        $sent['email'] += self::to_email($request, $adult, $children, $site, $reminder) ? 1 : 0;
                    }
                    $sent['marandu'] += self::to_marandu($request, (int) $adultid, $children, $site, $now);
                } finally {
                    force_current_language($previous);
                }
            }
            if ($round) {
                self::mark($requestid, $round, (int) $adultid, $now);
            }
        }

        return $sent;
    }

    /**
     * Users by id, a thousand at a time.
     *
     * @param int[] $userids The users; zeros are left out.
     * @param string $fields The fields.
     * @return \stdClass[] By id.
     */
    private static function users(array $userids, string $fields): array {
        global $DB;

        $users = [];
        foreach (array_chunk(array_values(array_unique(array_filter($userids))), 1000) as $chunk) {
            $users += $DB->get_records_list('user', 'id', $chunk, '', $fields);
        }

        return $users;
    }

    /**
     * The adults a sending already reached.
     *
     * @param int $requestid The request.
     * @param int $round The sending.
     * @param int[] $adultids Among these adults.
     * @return true[] By adult.
     */
    private static function reached(int $requestid, int $round, array $adultids): array {
        global $DB;

        $reached = [];
        foreach (array_chunk($adultids, 1000) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $ids = $DB->get_fieldset_select(
                'local_oksigeniafamily_sent',
                'adultid',
                "requestid = :requestid AND roundid = :roundid AND adultid $in",
                $params + ['requestid' => $requestid, 'roundid' => $round]
            );
            foreach ($ids as $id) {
                $reached[(int) $id] = true;
            }
        }

        return $reached;
    }

    /**
     * Mark an adult as reached by a sending, right after it went to them.
     *
     * @param int $requestid The request.
     * @param int $round The sending.
     * @param int $adultid The adult.
     * @param int $now The time.
     * @return void
     */
    private static function mark(int $requestid, int $round, int $adultid, int $now): void {
        global $DB;

        $DB->insert_record('local_oksigeniafamily_sent', (object) [
            'requestid' => $requestid,
            'roundid' => $round,
            'adultid' => $adultid,
            'timecreated' => $now,
        ], false);
    }

    /**
     * The texts of a request for one adult, in the language in use.
     *
     * @param \stdClass $request The request.
     * @param \stdClass[] $children The students they are family of.
     * @param string $site The name of the site.
     * @param bool $reminder Whether it is the reminder.
     * @param \moodle_url $url Where they answer.
     * @return array subject, text, html, small and pieces (of the common mail, without the greeting).
     */
    private static function compose(
        \stdClass $request,
        array $children,
        string $site,
        bool $reminder,
        \moodle_url $url
    ): array {
        $a = (object) [
            'site' => $site,
            'title' => format_string($request->title, true, ['context' => \context_system::instance()]),
            'children' => self::names($children),
            'deadline' => page::date((int) $request->deadline),
        ];
        $component = 'local_oksigeniafamily';
        $subject = get_string($reminder ? 'consent:mail:remindsubject' : 'consent:mail:subject', $component, $a);
        $lead = get_string($reminder ? 'consent:mail:remind' : 'consent:mail:body', $component, $a);
        $button = get_string('consent:mail:button', $component);
        $message = format_text($request->message, (int) $request->messageformat, ['context' => \context_system::instance()]);
        $link = \html_writer::link($url, s($button), [
            'style' => 'display:inline-block;padding:10px 18px;border-radius:6px;background:#0f6cbf;color:#fff;'
                . 'text-decoration:none;font-weight:600',
        ]);
        $html = \html_writer::tag('p', s($lead)) . \html_writer::div($message) . \html_writer::tag('p', $link);
        $text = $lead . "\n\n" . html_to_text($message, 0, false) . "\n\n" . $button . ': ' . $url->out(false);
        $pieces = [
            'subject' => commonmail::plain($subject),
            'heading' => commonmail::plain($a->title),
            'preheader' => commonmail::plain($lead),
            'blocks' => array_merge(
                [['paragraph' => commonmail::plain($lead)]],
                commonmail::paragraphs(html_to_text($message, 0, false)),
                [['action' => ['actionurl' => $url->out(false), 'actiontext' => $button]]]
            ),
            'reason' => commonmail::plain(get_string('consent:mail:reason', $component, $a)),
        ];

        return ['subject' => $subject, 'text' => $text, 'html' => $html, 'small' => $lead, 'pieces' => $pieces];
    }

    /**
     * Names joined the way people say them: "Ana, Leo and Eva".
     *
     * @param \stdClass[] $children Users with their first name.
     * @return string
     */
    public static function names(array $children): string {
        $names = array_values(array_map(fn($child) => format_string($child->firstname), $children));
        if (count($names) < 2) {
            return $names[0] ?? '';
        }
        $last = array_pop($names);

        return get_string('consent:and', 'local_oksigeniafamily', (object) ['list' => implode(', ', $names), 'last' => $last]);
    }

    /**
     * A notification of Moodle to an adult with an account: it goes where they chose (the app, e-mail, the site).
     *
     * @param \stdClass $request The request.
     * @param \stdClass $user The adult's account.
     * @param \stdClass[] $children The students.
     * @param string $site The name of the site.
     * @param bool $reminder Whether it is the reminder.
     * @param \stdClass|null $adult Their record in the family: the name they go by greets them, before the account's.
     * @return bool Whether it went.
     */
    private static function to_user(
        \stdClass $request,
        \stdClass $user,
        array $children,
        string $site,
        bool $reminder,
        ?\stdClass $adult = null
    ): bool {
        global $OUTPUT;

        $url = new \moodle_url('/local/oksigeniafamily/consent.php', ['id' => $request->id]);
        // The e-mail's button opens the app for who has it (Aty's link in between): the account Aty makes for an adult
        // never signs in on the web, and would be left at the sign-in page. The notice in the app opens the page itself.
        $button = $url;
        if (class_exists('\local_oksigeniaaty\api') && method_exists('\local_oksigeniaaty\api', 'app_link')) {
            $button = new \moodle_url(\local_oksigeniaaty\api::app_link((int) $user->id, $url->out(false)));
        }
        $texts = self::compose($request, $children, $site, $reminder, $button);

        $message = new \core\message\message();
        $message->component = 'local_oksigeniafamily';
        $message->name = 'consent';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $user;
        $message->subject = $texts['subject'];
        $message->fullmessage = $texts['text'];
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = $texts['html'];
        $message->smallmessage = $texts['small'];
        $message->notification = 1;
        $message->contexturl = $url->out(false);
        $message->contexturlname = get_string('consent:mail:button', 'local_oksigeniafamily');
        $message->courseid = SITEID;

        // The app draws its own icon only beside notices of activities; anyone else's, it takes from the notice.
        $message->customdata = ['notificationiconurl' => $OUTPUT->image_url('icon', 'local_oksigeniafamily')->out(false)];
        $hello = trim((string) ($adult->usename ?? '')) ?: (string) $user->firstname;
        commonmail::notice($message, self::greeted($texts['pieces'], $hello));
        return (bool) message_send($message);
    }

    /**
     * An e-mail with the personal link, to an adult with no account.
     *
     * @param \stdClass $request The request.
     * @param \stdClass $adult The adult.
     * @param \stdClass[] $children The students.
     * @param string $site The name of the site.
     * @param bool $reminder Whether it is the reminder.
     * @return bool Whether it went.
     */
    private static function to_email(\stdClass $request, \stdClass $adult, array $children, string $site, bool $reminder): bool {
        global $CFG;

        $url = consent_link::url((int) $request->id, (int) $adult->id, 'email');
        $texts = self::compose($request, $children, $site, $reminder, $url);
        $to = new \stdClass();
        foreach (\core_user\fields::get_name_fields() as $field) {
            $to->$field = '';
        }
        $to->id = -1;
        $to->username = 'outsider';
        $to->confirmed = 1;
        $to->picture = 0;
        $to->maildisplay = 0;
        $to->email = (string) $adult->email;
        // Greeted by the name they go by («Hola, Raquel»), or the first name of the school's data.
        $to->firstname = \local_oksigeniafamily\api::call_name($adult);
        $to->lastname = (string) ($adult->lastname ?? '');
        $to->lang = current_language();
        $to->timezone = $CFG->timezone ?? '99';
        $to->mailformat = 1;
        $to->emailstop = 0;
        $to->auth = 'manual';
        $to->suspended = 0;
        $to->deleted = 0;

        // In the common look of the organization, by the way of Oksigenia Marandu, when it is there, which chooses the
        // way out.
        $went = commonmail::send($to->email, self::greeted($texts['pieces'], $to->firstname), current_language());

        if ($went !== null) {
            return $went;
        }

        return (bool) email_to_user($to, \core_user::get_noreply_user(), $texts['subject'], $texts['text'], $texts['html']);
    }

    /**
     * The pieces of a mail with the greeting, when the name is known.
     *
     * @param array $pieces The pieces.
     * @param string $firstname The first name of whoever reads it.
     * @return array
     */
    private static function greeted(array $pieces, string $firstname): array {
        $firstname = trim($firstname);
        if ($firstname !== '') {
            $pieces['hello'] = get_string('mail:hello', 'local_oksigeniafamily', $firstname);
        }

        return $pieces;
    }

    /**
     * A question with two buttons on WhatsApp or Telegram, one for each student, through Oksigenia Marandu, if it is
     * there: it only goes to a number or a chat that signed up, and it waits for the quiet hours like any other notice.
     *
     * @param \stdClass $request The request.
     * @param int $adultid The adult.
     * @param \stdClass[] $children The students.
     * @param string $site The name of the site, which the text of the question starts with.
     * @param int $now The time.
     * @return int How many questions were queued.
     */
    private static function to_marandu(\stdClass $request, int $adultid, array $children, string $site, int $now): int {
        $api = '\local_oksigeniamarandu\api';
        if (!class_exists($api) || !method_exists($api, 'ask')) {
            return 0;
        }
        $queued = 0;
        $url = consent_link::url((int) $request->id, $adultid, 'link');
        $title = format_string($request->title, true, ['context' => \context_system::instance()]);
        foreach ($children as $childuserid => $child) {
            try {
                $queued += (int) $api::ask(
                    'local_oksigeniafamily',
                    self::MARANDU_NOTICE,
                    [$site, format_string($child->firstname), $title, page::date((int) $request->deadline)],
                    $request->id . ':' . $childuserid,
                    $adultid,
                    null,
                    $url,
                    max(HOURSECS, (int) $request->deadline - $now)
                );
            } catch (\Throwable $e) {
                debugging('Consent through Marandu: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }

        return $queued;
    }

    /**
     * Two adults of a student said different things: whoever made the request is told, with the link to its answers.
     *
     * @param \stdClass $request The request.
     * @param int $childuserid The student.
     * @return void
     */
    public static function conflict(\stdClass $request, int $childuserid): void {
        global $OUTPUT;

        $user = \core_user::get_user((int) $request->usercreated);
        $child = \core_user::get_user($childuserid);
        if (!$user || !empty($user->deleted) || !empty($user->suspended) || !$child) {
            return;
        }
        $previous = force_current_language(!empty($user->lang) ? $user->lang : '');
        try {
            $a = (object) [
                'child' => fullname($child),
                'title' => format_string($request->title, true, ['context' => \context_system::instance()]),
            ];
            $url = new \moodle_url('/local/oksigeniafamily/consent_report.php', ['id' => $request->id]);
            $text = get_string('consent:conflict', 'local_oksigeniafamily', $a);

            $message = new \core\message\message();
            $message->component = 'local_oksigeniafamily';
            $message->name = 'consentconflict';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->subject = get_string('consent:conflictsubject', 'local_oksigeniafamily', $a);
            $message->fullmessage = $text . "\n\n" . $url->out(false);
            $message->fullmessageformat = FORMAT_PLAIN;
            $link = \html_writer::link($url, get_string('consent:seeanswers', 'local_oksigeniafamily'));
            $message->fullmessagehtml = \html_writer::tag('p', s($text)) . \html_writer::tag('p', $link);
            $message->smallmessage = $text;
            $message->notification = 1;
            $message->contexturl = $url->out(false);
            $message->contexturlname = get_string('consent:seeanswers', 'local_oksigeniafamily');
            $message->courseid = SITEID;
            // The app draws its own icon only beside notices of activities; anyone else's, it takes from the notice.
            $message->customdata = ['notificationiconurl' => $OUTPUT->image_url('icon', 'local_oksigeniafamily')->out(false)];
            commonmail::notice($message, self::greeted([
                'subject' => commonmail::plain($message->subject),
                'heading' => commonmail::plain($message->subject),
                'preheader' => commonmail::plain($text),
                'blocks' => [
                    ['paragraph' => commonmail::plain($text)],
                    ['action' => ['actionurl' => $url->out(false), 'actiontext' => $message->contexturlname]],
                ],
                'reason' => commonmail::plain(get_string(
                    'consent:conflict:reason',
                    'local_oksigeniafamily',
                    format_string(get_site()->fullname, true, ['context' => \context_system::instance()])
                )),
            ], (string) $user->firstname));
            message_send($message);
        } finally {
            force_current_language($previous);
        }
    }
}
