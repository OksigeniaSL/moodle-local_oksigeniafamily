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
 * Web service functions of local_oksigeniafamily.
 *
 * @package    local_oksigeniafamily
 * @copyright  2026 Oksigenia SL <dev@oksigenia.cc>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_oksigeniafamily_answer_consent' => [
        'classname' => \local_oksigeniafamily\external\answer_consent::class,
        'description' => 'An adult answers a request for consent about one of their children, from the app.',
        'type' => 'write',
        'ajax' => false,
        'loginrequired' => true,
        'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'local_oksigeniafamily_proposal_send' => [
        'classname' => \local_oksigeniafamily\external\proposal_send::class,
        'description' => 'A proposal of improvement of a tool, with the picture of its screen.',
        'type' => 'write',
        'capabilities' => 'local/oksigeniafamily:propose',
        'ajax' => true,
        'loginrequired' => true,
    ],
    'local_oksigeniafamily_notes' => [
        'classname' => \local_oksigeniafamily\external\notes::class,
        'description' => '«No entiendo algo»: the notes on the pieces of a page, the help of a piece, and pinning notes.',
        'type' => 'write',
        'capabilities' => 'local/oksigeniafamily:propose',
        'ajax' => true,
        'loginrequired' => true,
    ],
];
