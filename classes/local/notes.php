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

// Copied from Oksigenia Marandu by kit/proponer of hq: do not edit it here.

namespace local_oksigeniafamily\local;

/**
 * «No entiendo algo», the second use of the piece of «Sugerencias»: a person rounds a piece of a screen they do not
 * understand and gets first the help that piece already has (the tool's, or the answer that became its help); if it does
 * not make it clear, they ask, without a picture. Whoever looks after the tool reads the doubts together by piece, answers
 * them and chooses whether the answer stays pinned on that piece for everyone and whether it becomes its help; they pin
 * notes of the centre too. A note whose piece is no longer on its screen goes to «Notas sin sitio».
 *
 * A piece is known by its common name (data-oks-anchor="<screen>.<piece>"), or, without one, by its words on its page.
 * A doubt is a suggestion of the kind «doubt» (proposals), so that it is kept, told and answered like the others.
 *
 * @package    local_oksigeniafamily
 * @copyright  2026 Oksigenia SL <dev@oksigenia.cc>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notes {
    /** @var string The notes pinned on a piece. */
    public const TABLE = 'local_oksigeniafamily_note';

    /** @var string The help a piece got from an answer, and how often the help of a piece made it clear or not. */
    public const HELP = 'local_oksigeniafamily_help';

    /** @var int A note not seen on its screen for this long, and missed since, has no place. */
    public const LOST = 2 * DAYSECS;

    /** @var int The most characters of a note. */
    public const MAX_TEXT = 2000;

    /** @var string The plugin. */
    private const COMPONENT = 'local_oksigeniafamily';

    /**
     * The key of a piece: its common name; without one, its words.
     *
     * @param string $name The data-oks-anchor of the piece, if it has one.
     * @param string $label Its words.
     * @return string
     */
    public static function key(string $name, string $label): string {
        $name = trim(clean_param($name, PARAM_TEXT));
        if ($name !== '') {
            return \core_text::substr($name, 0, 100);
        }
        return 'text:' . \core_text::substr(trim(preg_replace('/\s+/u', ' ', clean_param($label, PARAM_TEXT))), 0, 80);
    }

    /**
     * Whether a key is a common name, which finds its piece on any screen of the tool; or words, only on their page.
     *
     * @param string $key
     * @return bool
     */
    public static function named(string $key): bool {
        return strpos($key, 'text:') !== 0;
    }

    /**
     * The path of an address, which a note is pinned to: without the site, the query or the anchor.
     *
     * @param string $url
     * @return string
     */
    public static function path(string $url): string {
        global $CFG;
        $path = (string)parse_url($url, PHP_URL_PATH);
        $root = (string)parse_url($CFG->wwwroot, PHP_URL_PATH);
        if ($root !== '' && strpos($path, $root) === 0) {
            $path = substr($path, strlen($root));
        }
        return \core_text::substr($path !== '' ? $path : '/', 0, 255);
    }

    /**
     * The help a tool gives of its pieces, by their common names: its <plugin>_oks_ayudas(string $ambito = ''), a map of
     * name => [titulo, texto or cadena (a string of the plugin), enlace (its guide), pasos (the address that starts its
     * walk)]. It gets the scope of the page (proposals::scope()), to say it in the words of that part of the site.
     *
     * @param string $component
     * @param string $scope
     * @return array
     */
    public static function tool_helps(string $component, string $scope = ''): array {
        static $helps = [];
        $id = $component . '|' . $scope;
        if (!array_key_exists($id, $helps)) {
            $map = [];
            try {
                $map = component_callback($component, 'oks_ayudas', [$scope], []);
            } catch (\Throwable $e) {
                debugging('The help of ' . $component . ' does not load: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
            $helps[$id] = is_array($map) ? $map : [];
        }
        return $helps[$id];
    }

    /**
     * The fields of a tool and a scope, as the tables keep them.
     *
     * @param string $component
     * @param string $scope
     * @return array
     */
    private static function where(string $component, string $scope): array {
        return ['component' => $component, 'scope' => proposals::scope_value($scope)];
    }

    /**
     * The help of a piece: the tool's, or the answer that became its help.
     *
     * @param string $component
     * @param string $key
     * @param string $scope The scope of the page: an answer became the help of its piece only there.
     * @return array|null title, text, url, steps and own (it is an answer of the site); null if it has none.
     */
    public static function help(string $component, string $key, string $scope = ''): ?array {
        global $DB;
        $tool = self::named($key) ? (self::tool_helps($component, $scope)[$key] ?? null) : null;
        if (is_array($tool)) {
            $text = (string)($tool['texto'] ?? '');
            if ($text === '' && !empty($tool['cadena'])) {
                $sm = get_string_manager();
                $text = $sm->string_exists((string)$tool['cadena'], $component)
                    ? get_string((string)$tool['cadena'], $component) : '';
            }
            if ($text !== '' || !empty($tool['enlace']) || !empty($tool['pasos'])) {
                return ['title' => (string)($tool['titulo'] ?? ''), 'text' => $text, 'url' => (string)($tool['enlace'] ?? ''),
                    'steps' => (string)($tool['pasos'] ?? ''), 'own' => false];
            }
        }
        $row = self::help_row($component, $key, $scope);
        if ($row && trim((string)$row->body) !== '') {
            return ['title' => '', 'text' => (string)$row->body, 'url' => '', 'steps' => '', 'own' => true];
        }
        return null;
    }

    /**
     * The row of the help of a piece in a scope.
     *
     * @param string $component
     * @param string $key
     * @param string $scope
     * @return \stdClass|null
     */
    private static function help_row(string $component, string $key, string $scope): ?\stdClass {
        global $DB;
        $rows = $DB->get_records(self::HELP, self::where($component, $scope) + ['piece' => $key], 'id ASC', '*', 0, 1);
        return $rows ? reset($rows) : null;
    }

    /**
     * Whether the tool itself gives help of a piece (then an answer does not become its help).
     *
     * @param string $component
     * @param string $key
     * @param string $scope
     * @return bool
     */
    public static function tool_has_help(string $component, string $key, string $scope = ''): bool {
        $help = self::help($component, $key, $scope);
        return $help !== null && !$help['own'];
    }

    /**
     * The help of a piece made it clear («Me vale») or not («No me aclara»): counted, without who.
     *
     * @param string $component
     * @param string $key
     * @param bool $clear
     * @param string $scope
     */
    public static function vote(string $component, string $key, bool $clear, string $scope = ''): void {
        global $DB;
        $row = self::help_row($component, $key, $scope);
        $now = time();
        if (!$row) {
            $DB->insert_record(self::HELP, (object)(self::where($component, $scope) + ['piece' => $key, 'body' => null,
                'userid' => null, 'helped' => $clear ? 1 : 0, 'missed' => $clear ? 0 : 1, 'timemodified' => $now]));
            return;
        }
        $field = $clear ? 'helped' : 'missed';
        $DB->update_record(self::HELP, (object)['id' => $row->id, $field => (int)$row->$field + 1, 'timemodified' => $now]);
    }

    /**
     * How often the help of a piece did not make it clear.
     *
     * @param string $component
     * @param string $key
     * @param string $scope
     * @return int
     */
    public static function missed(string $component, string $key, string $scope = ''): int {
        $row = self::help_row($component, $key, $scope);
        return $row ? (int)$row->missed : 0;
    }

    /**
     * Pins a note of the centre on a piece, for everyone.
     *
     * @param string $component
     * @param string $key
     * @param string $label
     * @param string $path
     * @param string $body
     * @param int $userid Who pins it.
     * @param string $scope The scope of the page: only there it is seen.
     * @return int Its id; 0 if it says nothing.
     */
    public static function pin(
        string $component,
        string $key,
        string $label,
        string $path,
        string $body,
        int $userid,
        string $scope = ''
    ): int {
        global $DB;
        $body = self::clean($body);
        if ($body === '') {
            return 0;
        }
        $now = time();
        return (int)$DB->insert_record(self::TABLE, (object)[
            'component' => $component, 'piece' => $key, 'label' => \core_text::substr(clean_param($label, PARAM_TEXT), 0, 100),
            'pagepath' => $path, 'kind' => 'centre', 'body' => $body, 'questions' => null, 'public' => 1, 'userid' => $userid,
            'timecreated' => $now, 'timemodified' => $now, 'timeseen' => $now, 'timemissed' => null,
            'scope' => proposals::scope_value($scope),
        ]);
    }

    /**
     * Answers the doubts about a piece: each person who asked hears it; the answer stays on the piece for everyone or only
     * for them, and becomes its help if the tool has none.
     *
     * @param int[] $ids The doubts.
     * @param string $body The answer.
     * @param bool $public Whether it stays on the piece for everyone.
     * @param bool $adopt Whether it becomes the help of the piece.
     * @param int $userid Who answers.
     * @return int The note; 0 if nothing was answered.
     */
    public static function answer(array $ids, string $body, bool $public, bool $adopt, int $userid): int {
        global $DB;
        $body = self::clean($body);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($body === '' || !$ids) {
            return 0;
        }
        [$in, $params] = $DB->get_in_or_equal($ids);
        $doubts = $DB->get_records_select(
            proposals::TABLE,
            "id $in AND kind = 'doubt' AND status = 'new'",
            $params,
            'timecreated ASC'
        );
        if (!$doubts) {
            return 0;
        }
        $first = reset($doubts);
        $scope = (string)($first->scope ?? '');
        // Only the doubts of the same piece, tool and scope as the first: one answer is for one piece in one place.
        $doubts = array_filter($doubts, fn($d) => $d->component === $first->component
            && (string)$d->piece === (string)$first->piece && (string)($d->scope ?? '') === $scope);
        $anchor = (array)(json_decode((string)$first->anchors, true)[0] ?? []);
        $key = (string)$first->piece;
        $now = time();
        $questions = array_values(array_map(fn($d) => ['text' => (string)$d->body, 'userid' => (int)$d->userid], $doubts));
        $noteid = (int)$DB->insert_record(self::TABLE, (object)[
            'component' => (string)$first->component, 'piece' => $key,
            'label' => \core_text::substr((string)($anchor['text'] ?? $anchor['name'] ?? ''), 0, 100),
            'pagepath' => self::path((string)$first->pageurl), 'kind' => 'answer', 'body' => $body,
            'questions' => json_encode($questions, JSON_UNESCAPED_UNICODE), 'public' => $public ? 1 : 0, 'userid' => $userid,
            'timecreated' => $now, 'timemodified' => $now, 'timeseen' => $now, 'timemissed' => null,
            'scope' => proposals::scope_value($scope),
        ]);
        if ($adopt && !self::tool_has_help((string)$first->component, $key, $scope)) {
            $row = self::help_row((string)$first->component, $key, $scope);
            // What it was before, so that «Deshacer» gives it back.
            $before = $row ? (string)$row->body : '';
            $DB->update_record(self::TABLE, (object)['id' => $noteid, 'adopted' => 1, 'prevhelp' => $before]);
            if ($row) {
                $DB->update_record(self::HELP, (object)['id' => $row->id, 'body' => $body, 'userid' => $userid,
                    'timemodified' => $now]);
            } else {
                $DB->insert_record(self::HELP, (object)(self::where((string)$first->component, $scope) + ['piece' => $key,
                    'body' => $body, 'userid' => $userid, 'helped' => 0, 'missed' => 0, 'timemodified' => $now]));
            }
        }
        foreach ($doubts as $doubt) {
            $DB->update_record(proposals::TABLE, (object)['id' => $doubt->id, 'status' => 'done', 'outcome' => 'answered',
                'note' => $body, 'noteid' => $noteid, 'doneby' => $userid, 'timedone' => $now, 'timetold' => null,
                'timemodified' => $now]);
            // Heard a few seconds later: the time to undo it.
            $task = new \local_oksigeniafamily\task\proposal_tell();
            $task->set_custom_data(['id' => (int)$doubt->id, 'time' => $now]);
            $task->set_next_run_time($now + proposals::UNDO);
            \core\task\manager::queue_adhoc_task($task);
        }
        return $noteid;
    }

    /**
     * Undoes an answer while nobody who asked has heard it: the doubts wait again, the note goes, and the help of the
     * piece is as it was.
     *
     * @param int $noteid
     * @return bool Whether it was undone.
     */
    public static function undo_answer(int $noteid): bool {
        global $DB;
        $note = $DB->get_record(self::TABLE, ['id' => $noteid, 'kind' => 'answer']);
        $doubts = $note ? $DB->get_records(proposals::TABLE, ['noteid' => $noteid, 'kind' => 'doubt']) : [];
        if (!$doubts) {
            return false;
        }
        foreach ($doubts as $doubt) {
            if ($doubt->timetold) {
                return false;
            }
        }
        foreach ($doubts as $doubt) {
            $DB->update_record(proposals::TABLE, (object)['id' => $doubt->id, 'status' => 'new', 'outcome' => null,
                'note' => null, 'noteid' => null, 'doneby' => null, 'timedone' => null, 'timemodified' => time()]);
        }
        if ($note->adopted) {
            $row = self::help_row((string)$note->component, (string)$note->piece, (string)($note->scope ?? ''));
            if ($row) {
                $before = (string)$note->prevhelp !== '' ? (string)$note->prevhelp : null;
                $DB->set_field(self::HELP, 'body', $before, ['id' => $row->id]);
            }
        }
        $DB->delete_records(self::TABLE, ['id' => $noteid]);
        return true;
    }

    /**
     * How an answer just given ended, for its seal on the page: to whom, where it stays and whether it can be undone.
     *
     * @param int $noteid
     * @return array|null text and undo; null if there is no such answer.
     */
    public static function sealed(int $noteid): ?array {
        global $DB;
        $note = $DB->get_record(self::TABLE, ['id' => $noteid, 'kind' => 'answer']);
        $doubts = $note ? $DB->get_records(proposals::TABLE, ['noteid' => $noteid, 'kind' => 'doubt']) : [];
        if (!$doubts) {
            return null;
        }
        $told = true;
        $names = [];
        foreach ($doubts as $doubt) {
            $told = $told && (bool)$doubt->timetold;
            $who = \core_user::get_user((int)$doubt->userid);
            if ($who) {
                $names[(int)$doubt->userid] = (string)$who->firstname;
            }
        }
        $c = self::COMPONENT;
        $kind = $note->adopted ? 'help' : ($note->public ? 'pinned' : 'only');
        $text = get_string('notes:sealed:' . $kind, $c, (object)['who' => self::names(array_values($names)),
            'label' => (string)$note->label]);
        return ['text' => $text . ($told ? ' ' . get_string('notes:sealed:told', $c) : ''), 'undo' => !$told];
    }

    /**
     * Some first names in a line: «Rubén», «Rubén y Marcos», «Ana, Rubén y Marcos».
     *
     * @param string[] $names
     * @return string
     */
    public static function names(array $names): string {
        return count($names) > 1 ? get_string('notes:and', self::COMPONENT, (object)[
            'first' => implode(', ', array_slice($names, 0, -1)), 'last' => end($names)]) : (string)($names[0] ?? '');
    }

    /**
     * Of some notes, those of a tool and a scope.
     *
     * @param int[] $ids
     * @param string $component
     * @param string $scope
     * @return int[]
     */
    public static function within(array $ids, string $component, string $scope): array {
        global $DB;
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        return array_map('intval', array_keys($DB->get_records_select(self::TABLE, "id $in AND component = :component AND "
            . ($scope === '' ? 'scope IS NULL' : 'scope = :scope'), $params + ['component' => $component]
            + ($scope === '' ? [] : ['scope' => $scope]), 'id ASC', 'id')));
    }

    /**
     * Takes notes away.
     *
     * @param int[] $ids
     * @return int How many.
     */
    public static function remove(array $ids): int {
        global $DB;
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return 0;
        }
        [$in, $params] = $DB->get_in_or_equal($ids);
        $count = $DB->count_records_select(self::TABLE, "id $in", $params);
        $DB->delete_records_select(self::TABLE, "id $in", $params);
        return $count;
    }

    /**
     * Puts notes on another piece (those without a place, rounded again by whoever looks after the tool).
     *
     * @param int[] $ids
     * @param string $key
     * @param string $label
     * @param string $path
     * @return int How many.
     */
    public static function move(array $ids, string $key, string $label, string $path): int {
        global $DB;
        $count = 0;
        $now = time();
        foreach (array_filter(array_map('intval', $ids)) as $id) {
            if ($DB->record_exists(self::TABLE, ['id' => $id])) {
                $DB->update_record(self::TABLE, (object)['id' => $id, 'piece' => $key,
                    'label' => \core_text::substr(clean_param($label, PARAM_TEXT), 0, 100), 'pagepath' => $path,
                    'timeseen' => $now, 'timemissed' => null, 'timemodified' => $now]);
                $count++;
            }
        }
        return $count;
    }

    /**
     * What a page saw of the notes pinned on it: the pieces it found, and those it did not.
     *
     * @param int[] $found
     * @param int[] $missing
     * @param string $path The page.
     * @param int|null $now
     * @param string|null $component The tool of the page, and its scope: only its notes; null for any.
     * @param string $scope
     */
    public static function seen(
        array $found,
        array $missing,
        string $path,
        ?int $now = null,
        ?string $component = null,
        string $scope = ''
    ): void {
        global $DB;
        $now = $now ?? time();
        $own = '';
        $more = [];
        if ($component !== null) {
            $own = ' AND component = :component AND ' . ($scope === '' ? 'scope IS NULL' : 'scope = :scope');
            $more = ['component' => $component] + ($scope === '' ? [] : ['scope' => $scope]);
        }
        foreach (['timeseen' => $found, 'timemissed' => $missing] as $field => $ids) {
            $ids = array_values(array_filter(array_map('intval', $ids)));
            if (!$ids) {
                continue;
            }
            [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
            // Once an hour is enough: a page seen often does not write each time.
            $DB->execute("UPDATE {" . self::TABLE . "} SET $field = :now WHERE id $in AND pagepath = :path$own
                AND ($field IS NULL OR $field < :hour)", $params + $more + ['now' => $now, 'path' => $path,
                'hour' => $now - HOURSECS]);
        }
    }

    /**
     * Whether a note has no place: missed on its page since it was last seen there, and not seen for a while.
     *
     * @param \stdClass $note
     * @param int $now
     * @return bool
     */
    public static function lost(\stdClass $note, int $now): bool {
        return $note->timemissed && (int)$note->timemissed > (int)$note->timeseen && $now - (int)$note->timeseen > self::LOST;
    }

    /**
     * How many notes a tool has, to know whether a page has to look for them.
     *
     * @param string $component
     * @return int
     */
    public static function count(string $component): int {
        global $DB;
        return $DB->count_records(self::TABLE, ['component' => $component]);
    }

    /**
     * The notes a person sees on a page of a tool: those on its named pieces, and those pinned by words on this page;
     * those for everyone, and the answers to their own doubts (whoever looks after the tool sees them all).
     *
     * @param string $component
     * @param string $path
     * @param int $userid
     * @param bool $keeper Whether they look after the tool.
     * @param int|null $now
     * @param string $scope The scope of the page: only its notes.
     * @return array Each: id, piece, label, path, kind, text, questions (texts), line (who), mine, removable.
     */
    public static function for_page(
        string $component,
        string $path,
        int $userid,
        bool $keeper,
        ?int $now = null,
        string $scope = ''
    ): array {
        global $DB;
        $now = $now ?? time();
        $rows = $DB->get_records(self::TABLE, self::where($component, $scope), 'timecreated ASC, id ASC');
        $out = [];
        foreach ($rows as $row) {
            if (!self::named((string)$row->piece) && $row->pagepath !== $path) {
                continue;
            }
            $questions = (array)json_decode((string)$row->questions, true);
            $mine = in_array($userid, array_map(fn($q) => (int)($q['userid'] ?? 0), $questions), true);
            if (!$row->public && !$keeper && !$mine) {
                continue;
            }
            $out[] = self::export($row, $userid, $keeper);
        }
        return $out;
    }

    /**
     * A note as a page shows it.
     *
     * @param \stdClass $row
     * @param int $userid
     * @param bool $keeper
     * @return array
     */
    public static function export(\stdClass $row, int $userid, bool $keeper): array {
        $c = self::COMPONENT;
        $questions = (array)json_decode((string)$row->questions, true);
        $author = $row->userid ? \core_user::get_user((int)$row->userid) : null;
        $by = $author && !$author->deleted ? (string)$author->firstname : '';
        if ($row->kind === 'centre') {
            $line = $by !== '' ? get_string('notes:line:centre', $c, $by) : get_string('notes:line:centrenone', $c);
        } else {
            $names = [];
            $you = false;
            foreach ($questions as $q) {
                $asker = !empty($q['userid']) ? \core_user::get_user((int)$q['userid']) : null;
                if ((int)($q['userid'] ?? 0) === $userid) {
                    $you = true;
                } else if ($asker && !$asker->deleted) {
                    $names[(int)$q['userid']] = (string)$asker->firstname;
                }
            }
            $names = array_values($names);
            $by = $by !== '' ? $by : self::org();
            if (!$you && !$keeper) {
                // Whoever did not ask does not see who did: nobody likes their doubt on show.
                $line = get_string('notes:line:public', $c, $by);
            } else if ($you && !$names) {
                // Say «Lo preguntaste tú», not «Preguntó tú».
                $line = get_string('notes:line:answeryou', $c, $by);
            } else {
                if ($you) {
                    $names[] = get_string('notes:you', $c);
                }
                $who = count($names) > 1 ? self::names($names) : (string)($names[0] ?? '');
                $key = count($names) > 1 ? 'notes:line:answers' : 'notes:line:answer';
                $line = $who === '' ? get_string('notes:line:answernone', $c, $by)
                    : get_string($key, $c, (object)['who' => $who, 'by' => $by]);
            }
        }
        return [
            'id' => (int)$row->id,
            'piece' => (string)$row->piece,
            'label' => (string)$row->label,
            'path' => (string)$row->pagepath,
            'kind' => (string)$row->kind,
            'text' => (string)$row->body,
            'questions' => array_values(array_map(fn($q) => (string)($q['text'] ?? ''), $questions)),
            'line' => $line,
            'public' => (bool)$row->public,
            'removable' => $keeper,
        ];
    }

    /**
     * The open doubts, together by piece, for whoever looks after the tools: the most asked first.
     *
     * @param int $now
     * @param array|null $scopes Only those of these scopes (proposals::scopes()); null for all.
     * @return array Each: component, scope, piece, label, screen, url, doubts (records), help, missed.
     */
    public static function groups(int $now, ?array $scopes = null): array {
        global $DB;
        [$only, $params] = proposals::scope_sql($scopes);
        $doubts = $DB->get_records_select(
            proposals::TABLE,
            "kind = 'doubt' AND status = 'new' AND $only",
            $params,
            'timecreated ASC, id ASC'
        );
        $groups = [];
        foreach ($doubts as $doubt) {
            $key = (string)$doubt->piece;
            $id = $doubt->component . '|' . $doubt->scope . '|' . $key;
            if (!isset($groups[$id])) {
                $anchor = (array)(json_decode((string)$doubt->anchors, true)[0] ?? []);
                $groups[$id] = ['component' => (string)$doubt->component, 'scope' => (string)$doubt->scope, 'piece' => $key,
                    'label' => (string)($anchor['text'] ?? '') ?: (string)($anchor['name'] ?? ''),
                    'screen' => (string)$doubt->screen, 'url' => (string)$doubt->pageurl, 'doubts' => []];
            }
            $groups[$id]['doubts'][] = $doubt;
        }
        foreach ($groups as $id => $group) {
            $groups[$id]['help'] = self::help($group['component'], $group['piece'], $group['scope']);
            $groups[$id]['missed'] = self::missed($group['component'], $group['piece'], $group['scope']);
        }
        $groups = array_values($groups);
        usort($groups, fn($a, $b) => count($b['doubts']) <=> count($a['doubts']));
        return $groups;
    }

    /**
     * The notes without a place, together by piece.
     *
     * @param int $now
     * @param array|null $scopes Only those of these scopes (proposals::scopes()); null for all.
     * @return array Each: component, piece, label, path, notes (records).
     */
    public static function placeless(int $now, ?array $scopes = null): array {
        global $DB;
        [$only, $params] = proposals::scope_sql($scopes);
        $groups = [];
        $rows = $DB->get_records_select(self::TABLE, "timemissed IS NOT NULL AND $only", $params, 'timecreated ASC, id ASC');
        foreach ($rows as $row) {
            if (!self::lost($row, $now)) {
                continue;
            }
            $id = $row->component . '|' . $row->scope . '|' . $row->piece . '|' . $row->pagepath;
            $groups[$id] = $groups[$id] ?? ['component' => (string)$row->component, 'piece' => (string)$row->piece,
                'label' => (string)$row->label, 'path' => (string)$row->pagepath, 'notes' => []];
            $groups[$id]['notes'][] = $row;
        }
        return array_values($groups);
    }

    /**
     * What someone who asked hears when their doubt is answered: its subject, its text, where to see it and the pieces of
     * its mail in the common look.
     *
     * @param \stdClass $record The doubt.
     * @param \stdClass $to Whoever asked it.
     * @return array
     */
    public static function letter(\stdClass $record, \stdClass $to): array {
        $lang = !empty($to->lang) ? (string)$to->lang : '';
        $sm = get_string_manager();
        $say = fn(string $key, $a = null) => $sm->get_string($key, self::COMPONENT, $a, $lang ?: null);
        $anchor = (array)(json_decode((string)$record->anchors, true)[0] ?? []);
        $label = (string)($anchor['text'] ?? '') ?: (string)($anchor['name'] ?? '');
        $closer = $record->doneby ? \core_user::get_user((int)$record->doneby) : null;
        // Answered here by whoever looks after the tool; or by Oksigenia, when it went there.
        $by = $closer ? fullname($closer) : ($record->remotestate === 'received'
            ? $say('proposal:tell:team', proposals::tool_name((string)$record->component)) : self::org());
        $subject = $say('notes:tell:subject', $label);
        $url = null;
        if ((string)$record->pageurl !== '') {
            $url = new \moodle_url((string)$record->pageurl);
            // Opened on its piece, with the note that answers it.
            $url->set_anchor((int)$record->noteid ? 'oks-nota-' . (int)$record->noteid : 'oks-pieza');
        }
        $blocks = [
            ['paragraph' => $say('notes:tell:line', (object)['by' => $by, 'label' => $label])],
            ['rich' => [['run' => trim((string)$record->note), 'bold' => true]]],
        ];
        if ($url) {
            $blocks[] = ['action' => ['actionurl' => $url->out(false), 'actiontext' => $say('notes:tell:see')]];
        }
        $blocks[] = ['note' => ['notetitle' => $say('notes:tell:asked'), 'notetext' => (string)$record->body]];
        $pieces = [
            'subject' => $subject,
            'preheader' => \core_text::substr(preg_replace('/\s+/u', ' ', trim((string)$record->note)), 0, 120),
            'heading' => $subject,
            'hello' => $say('proposal:tell:hello', $to->firstname),
            'blocks' => $blocks,
            'signature' => ['signoff' => $say('notes:tell:signoff'), 'signer' => $by, 'signrole' => $say('proposal:tell:role')],
            'reason' => $say('notes:tell:reason'),
        ];
        $text = $subject . "\n\n" . trim((string)$record->note) . "\n\n" . $say('notes:tell:asked') . ":\n" . $record->body;
        return [$subject, $text, $url, $say('notes:tell:see'), $pieces];
    }

    /**
     * A note as it is kept: plain words, with its lines.
     *
     * @param string $text
     * @return string
     */
    private static function clean(string $text): string {
        return trim(\core_text::substr(str_replace(["\r\n", "\r"], "\n", clean_param($text, PARAM_TEXT)), 0, self::MAX_TEXT));
    }

    /**
     * The name of the organization, as the notes sign it when the person is gone.
     *
     * @return string
     */
    private static function org(): string {
        global $SITE;
        return html_entity_decode(
            format_string($SITE->fullname, true, ['context' => \context_system::instance()]),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );
    }
}
