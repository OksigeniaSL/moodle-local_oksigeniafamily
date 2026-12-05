<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_oksigeniafamily\local;

/**
 * The adults whose mail does not reach them: an address that came back for good, that their provider blocks or that
 * they marked as spam, as Oksigenia Marandu heard it. Without it, a parent whose address bounces stops getting the
 * school's mail and nobody knows (5 December 2026).
 *
 * Marandu tells each plugin of its own mails (lib.php, local_oksigeniafamily_marandu_mail_event), so what bounces from
 * a mail of the canteen reaches only the canteen; the hourly round asks Marandu about every adult's address, and so
 * catches those too. The mark is on the adult and on that address: when the school's data brings another one, it goes
 * at once (api::update_adult()), and when Marandu no longer has the address as bad, it goes at the next round.
 *
 * The address of an adult is their own, from the school's data; without one, their account's, which is where mail goes.
 *
 * @package    local_oksigeniafamily
 * @copyright  2026 Oksigenia SL <dev@oksigenia.cc>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mailbad {
    /** What makes an address not receive, as Marandu says it. */
    public const EVENTS = ['bounce', 'blocked', 'spam'];

    /** The table of the adults. */
    private const TABLE = 'local_oksigeniafamily_adult';

    /**
     * Whether there is a Marandu that knows which addresses do not receive.
     *
     * @return bool
     */
    public static function available(): bool {
        return class_exists('\local_oksigeniamarandu\api') && method_exists('\local_oksigeniamarandu\api', 'mail_state');
    }

    /**
     * What Marandu knows of an address.
     *
     * @param string $email The address.
     * @return array|null event, reason and time, when it does not receive; null when it does, or there is no Marandu.
     */
    public static function state(string $email): ?array {
        if (!self::available() || trim($email) === '') {
            return null;
        }
        try {
            $state = \local_oksigeniamarandu\api::mail_state($email);
        } catch (\Throwable $e) {
            debugging('Family: Marandu could not say what an address is: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }

        return self::valid($state);
    }

    /**
     * What Marandu told of a mail: the adults with that address get the mark if the address no longer receives, and lose
     * it if it does.
     *
     * @param string $email Whom the mail went to.
     * @return int How many adults changed.
     */
    public static function heard(string $email): int {
        $email = self::normal($email);
        if ($email === '') {
            return 0;
        }

        return self::mark($email, self::state($email));
    }

    /**
     * Put on the adults with this address that it does not receive, or take it off.
     *
     * @param string $email The address.
     * @param array|null $state event, reason and time when it does not receive; null when it does.
     * @return int How many adults changed.
     */
    public static function mark(string $email, ?array $state): int {
        global $DB;

        $email = self::normal($email);
        if ($email === '') {
            return 0;
        }
        $state = self::valid($state);
        $own = $DB->sql_equal('a.email', ':own', false);
        $account = $DB->sql_equal('u.email', ':account', false);
        $adults = $DB->get_records_sql(
            "SELECT a.id, a.email, a.mailbad, a.mailbadevent, a.mailbadwhy, a.mailbadtime, u.email AS uemail
               FROM {" . self::TABLE . "} a
          LEFT JOIN {user} u ON u.id = a.userid AND u.deleted = 0
              WHERE a.status = :active
                AND ($own OR ((a.email IS NULL OR a.email = :empty) AND $account) OR a.mailbad = :marked)",
            ['active' => \local_oksigeniafamily\api::ACTIVE, 'own' => $email, 'account' => $email, 'empty' => '',
                'marked' => $email]
        );
        $changed = 0;
        foreach ($adults as $adult) {
            // An adult still marked for this address but who has another now is the round's to sort out.
            if (self::address($adult) !== $email) {
                continue;
            }
            $changed += self::apply($adult, $state) ? 1 : 0;
        }

        return $changed;
    }

    /**
     * Look again at one adult, as their address is now: when the school's data or a person changed it.
     *
     * @param int $adultid The adult.
     * @return bool Whether the mark changed.
     */
    public static function check_adult(int $adultid): bool {
        global $DB;

        $adult = $DB->get_record_sql(
            "SELECT a.id, a.email, a.status, a.mailbad, a.mailbadevent, a.mailbadwhy, a.mailbadtime, u.email AS uemail
               FROM {" . self::TABLE . "} a
          LEFT JOIN {user} u ON u.id = a.userid AND u.deleted = 0
              WHERE a.id = :id",
            ['id' => $adultid]
        );
        if (!$adult) {
            return false;
        }
        $email = self::address($adult);

        return self::apply($adult, $email === '' ? null : self::state($email));
    }

    /**
     * The hourly round: every active adult's address, asked to Marandu once each, and the marks put or taken off.
     *
     * @param callable|null $lookup What an address is (as state() gives it), for the tests; with none, Marandu.
     * @return array marked and cleared, how many of each.
     */
    public static function sweep(?callable $lookup = null): array {
        global $DB;

        $counts = ['marked' => 0, 'cleared' => 0];
        if ($lookup === null) {
            if (!self::available()) {
                return $counts;
            }
            $lookup = fn(string $email): ?array => self::state($email);
        }
        $rows = $DB->get_recordset_sql(
            "SELECT a.id, a.email, a.mailbad, a.mailbadevent, a.mailbadwhy, a.mailbadtime, u.email AS uemail
               FROM {" . self::TABLE . "} a
          LEFT JOIN {user} u ON u.id = a.userid AND u.deleted = 0
              WHERE a.status = :active",
            ['active' => \local_oksigeniafamily\api::ACTIVE]
        );
        $adults = [];
        foreach ($rows as $row) {
            $adults[] = $row;
        }
        $rows->close();

        $states = [];
        foreach ($adults as $adult) {
            $email = self::address($adult);
            $state = null;
            if ($email !== '') {
                if (!array_key_exists($email, $states)) {
                    $states[$email] = self::valid($lookup($email));
                }
                $state = $states[$email];
            }
            if (self::apply($adult, $state)) {
                $counts[$state === null ? 'cleared' : 'marked']++;
            }
        }

        return $counts;
    }

    /**
     * What the page of a family says of an adult whose mail does not reach them.
     *
     * @param \stdClass $adult A row of the adults, with mailbad, mailbadevent, mailbadwhy and mailbadtime.
     * @return string The line, or '' when mail reaches them.
     */
    public static function line(\stdClass $adult): string {
        if (empty($adult->mailbad)) {
            return '';
        }
        $what = self::what((string) $adult->mailbadevent, (string) $adult->mailbadwhy);
        // A full mailbox or a mail marked as spam does not need another address: whoever runs the school's mail says in
        // Marandu that it receives again, and the round takes the mark off.
        $then = in_array($what, ['full', 'spam'], true) ? $what : 'address';

        return get_string('mailbad:line', 'local_oksigeniafamily', (object) [
            'what' => get_string('mailbad:' . $what, 'local_oksigeniafamily'),
            'date' => page::date((int) $adult->mailbadtime),
            'then' => get_string('mailbad:then:' . $then, 'local_oksigeniafamily'),
        ]);
    }

    /**
     * What happened, in the words the page uses: a bounce because the mailbox is full is told apart, since then the
     * address is right and the person only has to make room.
     *
     * @param string $event bounce, blocked or spam.
     * @param string $why What the other side said.
     * @return string full, bounce, blocked or spam.
     */
    public static function what(string $event, string $why): string {
        $full = '/\b5\.2\.2\b|mailbox (is )?full|over ?quota|quota exceeded|insufficient storage/i';
        if ($event === 'bounce' && preg_match($full, $why)) {
            return 'full';
        }

        return in_array($event, self::EVENTS, true) ? $event : 'bounce';
    }

    /**
     * Put or take off the mark on one adult, as the state of their address says.
     *
     * @param \stdClass $adult The adult, with email, uemail and the four fields of the mark.
     * @param array|null $state As valid() gives it.
     * @return bool Whether it changed.
     */
    private static function apply(\stdClass $adult, ?array $state): bool {
        global $DB;

        if ($state === null) {
            if (empty($adult->mailbad) && empty($adult->mailbadevent)) {
                return false;
            }
            $DB->update_record(self::TABLE, (object) ['id' => $adult->id, 'mailbad' => null, 'mailbadevent' => null,
                'mailbadwhy' => null, 'mailbadtime' => null]);
            return true;
        }
        $email = self::address($adult);
        $why = \core_text::substr($state['reason'], 0, 255);
        $same = (string) $adult->mailbad === $email && (string) $adult->mailbadevent === $state['event']
            && (string) $adult->mailbadwhy === $why && (int) $adult->mailbadtime === $state['time'];
        if ($same) {
            return false;
        }
        $DB->update_record(self::TABLE, (object) ['id' => $adult->id, 'mailbad' => \core_text::substr($email, 0, 100),
            'mailbadevent' => $state['event'], 'mailbadwhy' => $why, 'mailbadtime' => $state['time']]);

        return true;
    }

    /**
     * The address mail goes to for an adult: their own, or their account's.
     *
     * @param \stdClass $adult With email and uemail.
     * @return string In lower case; '' for none.
     */
    private static function address(\stdClass $adult): string {
        $own = self::normal((string) ($adult->email ?? ''));

        return $own !== '' ? $own : self::normal((string) ($adult->uemail ?? ''));
    }

    /**
     * An address as Marandu keeps it.
     *
     * @param string $email
     * @return string
     */
    private static function normal(string $email): string {
        return \core_text::strtolower(trim($email));
    }

    /**
     * A state as this class uses it, or null when it does not say the address does not receive.
     *
     * @param mixed $state What Marandu gave.
     * @return array|null event, reason and time.
     */
    private static function valid($state): ?array {
        if (!is_array($state) || !in_array($state['event'] ?? '', self::EVENTS, true)) {
            return null;
        }

        return ['event' => (string) $state['event'], 'reason' => trim((string) ($state['reason'] ?? '')),
            'time' => (int) ($state['time'] ?? 0) ?: time()];
    }
}
