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

/**
 * «What should we call you?»: an adult of a family says the name they go by, which greets them in e-mails and notices and
 * shows in lists (Mavi for María Isabel), and a shorter one if they like. On the site and in the app; whoever runs the
 * families can change it too, on the adult's page, and the school's data never writes it.
 *
 * @package    local_oksigeniafamily
 * @copyright  2026 Oksigenia SL <dev@oksigenia.cc>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_oksigeniafamily\api;

$component = 'local_oksigeniafamily';

require_login(null, false);
if (isguestuser()) {
    throw new require_login_exception('guestsarenotallowed');
}
$url = new moodle_url('/local/oksigeniafamily/name.php');
$PAGE->set_context(context_system::instance());
$PAGE->set_url($url);
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('name:title', $component));
$PAGE->set_heading(format_string(get_site()->fullname));

// The adult records that are this person, in every family they are in: one name for all of them.
$adults = $DB->get_records('local_oksigeniafamily_adult', ['userid' => $USER->id, 'status' => api::ACTIVE], 'id');
$first = $adults ? reset($adults) : null;

if ($first && optional_param('save', 0, PARAM_BOOL)) {
    require_sesskey();
    $usename = core_text::substr(trim(optional_param('usename', '', PARAM_NOTAGS)), 0, 100);
    $shortname = core_text::substr(trim(optional_param('shortname', '', PARAM_NOTAGS)), 0, 50);
    foreach ($adults as $adult) {
        api::update_adult((int) $adult->id, ['usename' => $usename, 'shortname' => $shortname]);
    }
    $call = api::call_name((object) ['usename' => $usename, 'firstname' => $first->firstname]);
    redirect($url, get_string('name:saved', $component, format_string($call)), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
if (!$first) {
    echo html_writer::div(get_string('name:none', $component), 'local-oksigeniafamily okf-empty');
} else {
    $legal = trim($first->firstname . ' ' . $first->lastname);
    echo $OUTPUT->render_from_template('local_oksigeniafamily/name', [
        'action' => $url->out(false),
        'sesskey' => sesskey(),
        'usename' => (string) $first->usename,
        'shortname' => (string) $first->shortname,
        'placeholder' => (string) $first->firstname,
        'legal' => $legal !== '' ? get_string('family:legal', $component, $legal) : '',
        'now' => get_string('name:now', $component, api::call_name($first)),
    ]);
}
echo $OUTPUT->footer();
