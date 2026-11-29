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

/**
 * «Sugerencias», the page of whoever receives them (the people chosen and whoever has the capability): what does not
 * work first, then the ideas, each with its picture and its marks, who, when and where; and three ways out, saved as
 * they are made: done in a version, not and why, or to Oksigenia. «Deshacer» while the person has not heard it.
 *
 * @package    local_oksigeniafamily
 * @copyright  2026 Oksigenia SL <dev@oksigenia.cc>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_oksigeniafamily\local\notes;
use local_oksigeniafamily\local\proposals;

require_login();
$component = 'local_oksigeniafamily';
$capability = 'local/oksigeniafamily:proposals';
// What this person reads: all of it, or the scopes they look after (a centre of a site that several share, say).
$scopes = proposals::scopes((int)$USER->id);
// A scope with nothing yet is not among them: the tool links here with ?scope= for its people.
$asked = proposals::clean_scope(optional_param('scope', '', PARAM_RAW));
if ($scopes !== null && !$scopes && !proposals::can_read((int)$USER->id, $asked, $component)) {
    throw new required_capability_exception(context_system::instance(), $capability, 'nopermissions', '');
}
[$only, $onlyparams] = proposals::scope_sql($scopes ?? null);
// Of some suggestions or doubts, those this person reads.
$readable = function (array $ids) use ($DB, $only, $onlyparams): array {
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) {
        return [];
    }
    [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
    return array_map('intval', array_keys($DB->get_records_select(
        proposals::TABLE,
        "id $in AND $only",
        $params + $onlyparams,
        'id ASC',
        'id'
    )));
};
$tab = optional_param('tab', 'new', PARAM_ALPHA);
$tab = in_array($tab, ['new', 'doubts', 'away', 'done'], true) ? $tab : 'new';
$baseurl = new moodle_url('/local/oksigeniafamily/proposals.php', $tab === 'new' ? [] : ['tab' => $tab]);

// The doubts of a piece answered, passed to Oksigenia, or notes without a place taken away: a whole form, then the tab.
$action = optional_param('action', '', PARAM_ALPHA);
if (in_array($action, ['answer', 'undoanswer', 'forwarddoubts', 'removenotes'], true) && confirm_sesskey()) {
    $ids = optional_param_array('ids', [], PARAM_INT);
    if ($action === 'answer' || $action === 'forwarddoubts') {
        $ids = $readable($ids);
    }
    if ($action === 'answer') {
        // Only to whoever asked, pinned on the piece for everyone (the usual), or that and its help.
        $reach = optional_param('reach', 'pinned', PARAM_ALPHA);
        $text = optional_param('text', '', PARAM_TEXT);
        $noteid = notes::answer($ids, $text, $reach !== 'only', $reach === 'help', (int)$USER->id);
        $back = ['tab' => 'doubts', 'answered' => $noteid];
        redirect(new moodle_url('/local/oksigeniafamily/proposals.php', $back, 'sello'));
    } else if ($action === 'undoanswer') {
        $noteid = required_param('noteid', PARAM_INT);
        $note = $DB->get_record(notes::TABLE, ['id' => $noteid]);
        if ($note && proposals::can_read_row((int)$USER->id, $note)) {
            notes::undo_answer($noteid);
        }
    } else if ($action === 'forwarddoubts') {
        foreach ($ids as $id) {
            proposals::forward((int)$id, (int)$USER->id);
        }
    } else {
        $mine = array_filter($ids, function ($id) use ($DB, $USER) {
            $note = $DB->get_record(notes::TABLE, ['id' => (int)$id]);
            return $note && proposals::can_read_row((int)$USER->id, $note);
        });
        notes::remove($mine);
    }
    redirect(new moodle_url('/local/oksigeniafamily/proposals.php', ['tab' => 'doubts']));
}

// A gesture on a card: saved at once; by the page's script, the card comes back as it is now.
if ($action !== '' && confirm_sesskey()) {
    $id = required_param('id', PARAM_INT);
    $ok = false;
    if (!$readable([$id])) {
        // Not of a scope of this person: nothing done, and nothing of it shown.
        throw new required_capability_exception(context_system::instance(), $capability, 'nopermissions', '');
    }
    if ($action === 'done') {
        $ok = proposals::close($id, 'done', '', optional_param('release', '', PARAM_TEXT), (int)$USER->id);
    } else if ($action === 'no') {
        $reason = trim(optional_param('reason', '', PARAM_TEXT));
        $ok = $reason !== '' && proposals::close($id, 'no', $reason, '', (int)$USER->id);
    } else if ($action === 'forward') {
        $ok = proposals::forward($id, (int)$USER->id);
    } else if ($action === 'undo') {
        $ok = proposals::undo($id);
    }
    if (optional_param('ajax', 0, PARAM_BOOL)) {
        $record = $DB->get_record(proposals::TABLE, ['id' => $id], '*', MUST_EXIST);
        $PAGE->set_context(context_system::instance());
        header('Content-Type: application/json; charset=utf-8');
        $html = $OUTPUT->render_from_template('local_oksigeniafamily/proposal_card', proposals::card($record, time()));
        echo json_encode(['ok' => $ok, 'late' => !$ok && $action === 'undo' ? get_string('proposals:late', $component) : '',
            'html' => $html]);
        die();
    }
    redirect(new moodle_url($baseurl, [], 'p' . $id));
}

$PAGE->set_context(context_system::instance());
$PAGE->set_url($baseurl);
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('proposals:title', $component));
$PAGE->set_heading(get_string('proposals:title', $component));

$now = time();
// The doubts have their own tab, together by piece; answered, they are notes, not closed suggestions.
$counts = [
    'new' => $DB->count_records_select(proposals::TABLE, "status = 'new' AND kind <> 'doubt' AND $only", $onlyparams),
    'doubts' => $DB->count_records_select(proposals::TABLE, "status = 'new' AND kind = 'doubt' AND $only", $onlyparams),
    'away' => $DB->count_records_select(proposals::TABLE, "status = 'away' AND $only", $onlyparams),
    'done' => $DB->count_records_select(proposals::TABLE, "status = 'done' AND kind <> 'doubt' AND $only", $onlyparams),
];
$placeless = notes::placeless($now, $scopes);
$counts['doubts'] += count($placeless);
$tabs = [];
foreach (['new', 'doubts', 'away', 'done'] as $status) {
    $tabs[] = ['label' => get_string('proposals:tab:' . $status, $component), 'count' => $counts[$status],
        'url' => (new moodle_url(
            '/local/oksigeniafamily/proposals.php',
            $status === 'new' ? [] : ['tab' => $status]
        ))->out(false),
        'current' => $status === $tab];
}
$records = $tab === 'doubts' ? [] : $DB->get_records_select(
    proposals::TABLE,
    'status = :status' . ($tab === 'away' ? '' : " AND kind <> 'doubt'") . " AND $only",
    ['status' => $tab] + $onlyparams,
    $tab === 'done' ? 'timedone DESC, id DESC' : 'timecreated DESC, id DESC',
    '*',
    0,
    $tab === 'done' ? 100 : 0
);
$groups = [];
foreach (['issue' => 'fallo', 'idea' => 'idea'] as $kind => $class) {
    $cards = [];
    foreach ($records as $record) {
        if (($record->kind === 'issue') === ($kind === 'issue')) {
            $cards[] = proposals::card($record, $now);
        }
    }
    if ($cards) {
        $groups[] = ['kind' => $class, 'isissue' => $kind === 'issue',
            'label' => get_string('proposals:' . ($kind === 'issue' ? 'issues' : 'ideas'), $component),
            'count' => count($cards), 'cards' => $cards];
    }
}

// The piece on this page too, and the script of the gestures.
$PAGE->add_header_action(proposals::button($component, get_string('proposals:title', $component)));
$version = ['v' => get_config($component, 'version')];
$PAGE->requires->js(new moodle_url('/local/oksigeniafamily/proposal/recibe.js', $version));
echo $OUTPUT->header();
$doubts = [];
$lost = [];
$sealed = false;
if ($tab === 'doubts') {
    // The answer just given: its seal, with «Deshacer» while nobody who asked has heard it.
    $answered = optional_param('answered', 0, PARAM_INT);
    $seal = $answered ? notes::sealed($answered) : null;
    if ($seal) {
        $sealed = $seal + ['noteid' => $answered, 'sesskey' => sesskey(), 'formurl' => $baseurl->out(false)];
    }
    foreach (notes::groups($now, $scopes) as $group) {
        $count = count($group['doubts']);
        $help = $group['help'];
        $askers = [];
        foreach ($group['doubts'] as $doubt) {
            $asker = core_user::get_user((int)$doubt->userid);
            if ($asker) {
                $askers[(int)$doubt->userid] = (string)$asker->firstname;
            }
        }
        $doubts[] = [
            'first' => (int)$group['doubts'][0]->id,
            'label' => $group['label'],
            'where' => proposals::tool_name($group['component'])
                . ($group['screen'] !== '' ? ', «' . $group['screen'] . '»' : ''),
            'url' => $group['url'] !== '' ? (new moodle_url($group['url'], [], 'oks-pieza'))->out(false) : '',
            'many' => $count > 1 ? get_string('notes:asked:many', $component, $count) : get_string('notes:asked:one', $component),
            'questions' => array_map(function ($doubt) use ($now) {
                $who = core_user::get_user((int)$doubt->userid);
                return ['text' => (string)$doubt->body, 'id' => (int)$doubt->id,
                    'who' => ($who ? fullname($who) : '') . ', ' . proposals::when((int)$doubt->timecreated, $now)];
            }, $group['doubts']),
            'help' => $help ? trim(($help['title'] !== '' ? $help['title'] . '. ' : '') . $help['text']) : '',
            'missed' => $help && $group['missed'] ? get_string('notes:missed', $component, $group['missed']) : '',
            'nohelp' => !$help,
            'canadopt' => !$help || $help['own'],
            'only' => get_string('notes:reach:only', $component, notes::names(array_values($askers))),
            'pinned' => get_string('notes:reach:pinned', $component, $group['label']),
            'sesskey' => sesskey(),
            'formurl' => $baseurl->out(false),
        ];
    }
    foreach ($placeless as $group) {
        $ids = array_map(fn($note) => (int)$note->id, $group['notes']);
        $lost[] = [
            'label' => $group['label'],
            'where' => proposals::tool_name($group['component']),
            'notes' => array_map(fn($note) => notes::export($note, (int)$USER->id, true), $group['notes']),
            'ids' => array_map(fn($id) => ['id' => $id], $ids),
            'move' => get_string(count($ids) > 1 ? 'notes:move' : 'notes:move:one', $component),
            'remove' => get_string(count($ids) > 1 ? 'notes:remove' : 'notes:remove:one', $component),
            'moveurl' => (new moodle_url($group['path'], [], 'oks-mover-' . implode('-', $ids)))->out(false),
            'sesskey' => sesskey(),
            'formurl' => $baseurl->out(false),
        ];
    }
}
echo $OUTPUT->render_from_template('local_oksigeniafamily/proposals', [
    'lead' => get_string('proposals:lead', $component),
    'tabs' => $tabs,
    'groups' => $groups,
    'doubts' => $doubts,
    'lost' => $lost,
    'sealed' => $sealed,
    'none' => $groups || $doubts || $lost || $sealed ? '' : get_string('proposals:none:' . $tab, $component),
]);
echo $OUTPUT->footer();
