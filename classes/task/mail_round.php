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

namespace local_oksigeniafamily\task;

use local_oksigeniafamily\local\mailbad;

/**
 * The hourly round of the addresses that do not receive: every adult's, asked to Oksigenia Marandu, so that a bounce of
 * any plugin's mail reaches the family record, and a mark goes when the address receives again.
 *
 * @package    local_oksigeniafamily
 * @copyright  2026 Oksigenia SL <dev@oksigenia.cc>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mail_round extends \core\task\scheduled_task {
    /**
     * Its name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task:mailround', 'local_oksigeniafamily');
    }

    /**
     * Does it.
     */
    public function execute() {
        if (!mailbad::available()) {
            mtrace('Addresses that do not receive: no Oksigenia Marandu to ask');
            return;
        }
        $counts = mailbad::sweep();
        mtrace('Addresses that do not receive: ' . $counts['marked'] . ' adults marked, ' . $counts['cleared'] . ' cleared');
    }
}
