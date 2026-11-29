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

namespace local_oksigeniafamily\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_oksigeniafamily\local\notes as notes_store;
use local_oksigeniafamily\local\proposals;

/**
 * «No entiendo algo» on a page: the notes pinned on its pieces, the help of a piece, whether it made it clear, what the
 * page saw of its notes; and, for whoever looks after the tool, pinning, moving and taking notes away.
 *
 * One service with an action and its data in JSON, so that a plugin that copies the piece declares one.
 *
 * @package    local_oksigeniafamily
 * @copyright  2026 Oksigenia SL <dev@oksigenia.cc>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notes extends external_api {
    /**
     * The parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'component' => new external_value(PARAM_COMPONENT, 'The tool, such as local_oksigeniameals'),
            'action' => new external_value(PARAM_ALPHA, 'get, help, vote, seen, pin, remove or move'),
            'data' => new external_value(PARAM_RAW, 'What the action needs, in JSON', VALUE_DEFAULT, '{}'),
        ]);
    }

    /**
     * Does it.
     *
     * @param string $component The tool.
     * @param string $action What to do.
     * @param string $data Its data, in JSON.
     * @return array The answer, in JSON.
     */
    public static function execute(string $component, string $action, string $data = '{}'): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), ['component' => $component, 'action' => $action,
            'data' => $data]);
        $context = \context_system::instance();
        self::validate_context($context);
        if (isguestuser()) {
            throw new \require_login_exception('A guest does not ask');
        }
        require_capability('local/oksigeniafamily:propose', $context);
        $component = $params['component'];
        $in = json_decode($params['data'], true);
        $in = is_array($in) ? $in : [];
        $userid = (int)$USER->id;
        // The part of the site the page belongs to, as the tool says it for this person: its notes, its help, its people.
        $scope = proposals::scope($component, $userid, clean_param((string)($in['url'] ?? ''), PARAM_URL));
        $keeper = proposals::can_read($userid, $scope, $component);
        $path = notes_store::path((string)($in['url'] ?? ''));
        $key = notes_store::key((string)($in['name'] ?? ''), (string)($in['label'] ?? ''));
        $ids = array_map('intval', (array)($in['ids'] ?? []));
        $out = [];
        switch ($params['action']) {
            case 'get':
                $out = ['notes' => notes_store::for_page($component, $path, $userid, $keeper, null, $scope), 'keeper' => $keeper];
                break;
            case 'help':
                $out = ['help' => notes_store::help($component, $key, $scope), 'key' => $key,
                    'canadopt' => $keeper && !notes_store::tool_has_help($component, $key, $scope)];
                break;
            case 'vote':
                notes_store::vote($component, $key, !empty($in['clear']), $scope);
                $out = ['ok' => true];
                break;
            case 'seen':
                notes_store::seen(
                    array_map('intval', (array)($in['found'] ?? [])),
                    array_map('intval', (array)($in['missing'] ?? [])),
                    $path,
                    null,
                    $component,
                    $scope
                );
                $out = ['ok' => true];
                break;
            case 'pin':
            case 'remove':
            case 'move':
                if (!$keeper) {
                    $capability = 'local/oksigeniafamily:proposals';
                    throw new \required_capability_exception($context, $capability, 'nopermissions', '');
                }
                if ($params['action'] === 'pin') {
                    $out = ['id' => notes_store::pin(
                        $component,
                        $key,
                        (string)($in['label'] ?? ''),
                        $path,
                        (string)($in['text'] ?? ''),
                        $userid,
                        $scope
                    )];
                } else if ($params['action'] === 'remove') {
                    $out = ['count' => notes_store::remove(notes_store::within($ids, $component, $scope))];
                } else {
                    $out = ['count' => notes_store::move(
                        notes_store::within($ids, $component, $scope),
                        $key,
                        (string)($in['label'] ?? ''),
                        $path
                    )];
                }
                break;
            default:
                throw new \invalid_parameter_exception('Unknown action: ' . $params['action']);
        }
        return ['json' => json_encode($out, JSON_UNESCAPED_UNICODE)];
    }

    /**
     * What it returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'json' => new external_value(PARAM_RAW, 'The answer, in JSON'),
        ]);
    }
}
