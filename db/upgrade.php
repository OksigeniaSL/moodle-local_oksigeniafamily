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
 * Upgrades of the plugin's tables.
 *
 * @package    local_oksigeniafamily
 * @copyright  2026 Oksigenia SL <dev@oksigenia.cc>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade the plugin.
 *
 * @param int $oldversion The version installed.
 * @return bool
 */
function xmldb_local_oksigeniafamily_upgrade(int $oldversion): bool {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026110201) {
        // Whether the phone is known to be theirs: from the school or WhatsApp, not just typed on the claim page.
        $table = new xmldb_table('local_oksigeniafamily_adult');
        $field = new xmldb_field('phoneverified', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'phone');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026110201, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026110203) {
        // Requests for consent: the request, the students it is about and every answer.
        foreach (['local_oksigeniafamily_request', 'local_oksigeniafamily_target', 'local_oksigeniafamily_answer'] as $name) {
            if (!$dbman->table_exists($name)) {
                $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', $name);
            }
        }
        upgrade_plugin_savepoint(true, 2026110203, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026110700) {
        // One photo per student, and the standing consents about them (the use of their image).
        foreach (['local_oksigeniafamily_photo', 'local_oksigeniafamily_standing'] as $name) {
            if (!$dbman->table_exists($name)) {
                $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', $name);
            }
        }
        upgrade_plugin_savepoint(true, 2026110700, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026111201) {
        // The name and group of a student from the school's data, for students without a Moodle account.
        $table = new xmldb_table('local_oksigeniafamily_child');
        $fields = [
            new xmldb_field('firstname', XMLDB_TYPE_CHAR, '100', null, null, null, null, 'timeleft'),
            new xmldb_field('lastname', XMLDB_TYPE_CHAR, '100', null, null, null, null, 'firstname'),
            new xmldb_field('groupname', XMLDB_TYPE_CHAR, '100', null, null, null, null, 'lastname'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026111201, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026111300) {
        // Why each child left, so that one whose account was only suspended comes back to the family when it returns.
        $table = new xmldb_table('local_oksigeniafamily_child');
        $field = new xmldb_field('leftreason', XMLDB_TYPE_CHAR, '20', null, null, null, null, 'timeleft');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // The children who already left kept their reason only in the log: take it from there.
        $left = $DB->get_records_select('local_oksigeniafamily_child', 'status = :left', ['left' => 'left'], '', 'id');
        foreach ($left as $child) {
            $logs = $DB->get_records(
                'logstore_standard_log',
                ['eventname' => '\\local_oksigeniafamily\\event\\child_unlinked', 'objectid' => $child->id],
                'id DESC',
                'id, other',
                0,
                1
            );
            $log = reset($logs);
            $other = $log ? json_decode((string) $log->other, true) : null;
            if (is_array($other) && !empty($other['reason']) && is_string($other['reason'])) {
                $DB->set_field('local_oksigeniafamily_child', 'leftreason', substr($other['reason'], 0, 20), ['id' => $child->id]);
            }
        }
        upgrade_plugin_savepoint(true, 2026111300, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026111304) {
        // Imports applied in the background by batches, and the mark of each adult a sending of consent reached.
        foreach (['local_oksigeniafamily_import', 'local_oksigeniafamily_sent'] as $name) {
            if (!$dbman->table_exists($name)) {
                $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', $name);
            }
        }
        upgrade_plugin_savepoint(true, 2026111304, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026111601) {
        // The code a student's own pages show their family («For your family»), which can be shown again.
        $table = new xmldb_table('local_oksigeniafamily_claim');
        $purpose = new xmldb_field('purpose', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'letter', 'timecreated');
        if (!$dbman->field_exists($table, $purpose)) {
            $dbman->add_field($table, $purpose);
        }
        $sealed = new xmldb_field('codesealed', XMLDB_TYPE_TEXT, null, null, null, null, null, 'purpose');
        if (!$dbman->field_exists($table, $sealed)) {
            $dbman->add_field($table, $sealed);
        }
        upgrade_plugin_savepoint(true, 2026111601, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026111604) {
        // An invitation from an adult of a family: whoever claims it joins that family, with all its children.
        $table = new xmldb_table('local_oksigeniafamily_claim');
        $field = new xmldb_field('familyid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'codesealed');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026111604, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026111701) {
        // An adult the school's data brings every night (the households of Cifra) stays quiet for the other plugins until
        // they join or the school welcomes them: nobody writes to a family before the school's own welcome.
        $table = new xmldb_table('local_oksigeniafamily_adult');
        $field = new xmldb_field('quiet', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'timemodified');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026111701, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026112200) {
        // A link sent to an account's address to claim a code works once: the used ones are kept while still good.
        if (!$dbman->table_exists('local_oksigeniafamily_spent')) {
            $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', 'local_oksigeniafamily_spent');
        }
        upgrade_plugin_savepoint(true, 2026112200, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026112300) {
        // The page «For your family» is off on a new site from now on: a site that never saved the setting had it on, and
        // keeps it.
        if (get_config('local_oksigeniafamily', 'studentpage') === false) {
            set_config('studentpage', 1, 'local_oksigeniafamily');
        }
        upgrade_plugin_savepoint(true, 2026112300, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026112304) {
        // What a school management program says of an adult it brings (their identity document, the e-mail it sends
        // to), to help them sign in there.
        if (!$dbman->table_exists('local_oksigeniafamily_extern')) {
            $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', 'local_oksigeniafamily_extern');
        }
        upgrade_plugin_savepoint(true, 2026112304, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026112305) {
        // A student's day of birth, as the school's data gives it (Cifra's fecha_nacimiento): 0 when unknown.
        $table = new xmldb_table('local_oksigeniafamily_child');
        $field = new xmldb_field('birthdate', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'groupname');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026112305, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026112901) {
        // «Suggestions» and «I don't understand something», from Oksigenia's common kit: their tables.
        if (!$dbman->table_exists('local_oksigeniafamily_proposal')) {
            $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', 'local_oksigeniafamily_proposal');
        }
        $table = new xmldb_table('local_oksigeniafamily_proposal');
        // Since Marandu 0.76.0, what each mark rounds; since 0.77.0, the piece of a doubt and its answer.
        $fields = [
            new xmldb_field('anchors', XMLDB_TYPE_TEXT, null, null, null, null, null, 'marks'),
            new xmldb_field('piece', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'anchors'),
            new xmldb_field('noteid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'piece'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        foreach (['local_oksigeniafamily_note', 'local_oksigeniafamily_help'] as $name) {
            if (!$dbman->table_exists($name)) {
                $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', $name);
            }
        }
        // Since Marandu 0.80.0, the scope of each: a centre of a site that several share (README, «Ámbitos»).
        $scopes = [
            'local_oksigeniafamily_proposal' => 'noteid',
            'local_oksigeniafamily_note' => 'timemissed',
            'local_oksigeniafamily_help' => 'timemodified',
        ];
        foreach ($scopes as $name => $after) {
            $field = new xmldb_field('scope', XMLDB_TYPE_CHAR, '100', null, null, null, null, $after);
            if (!$dbman->field_exists(new xmldb_table($name), $field)) {
                $dbman->add_field(new xmldb_table($name), $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026112901, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026120501) {
        // The three names of an adult: the full one of the school's data (firstname and lastname), the one they go by
        // and a shorter one, which the school's data never writes.
        $table = new xmldb_table('local_oksigeniafamily_adult');
        $fields = [
            new xmldb_field('usename', XMLDB_TYPE_CHAR, '100', null, null, null, null, 'lastname'),
            new xmldb_field('shortname', XMLDB_TYPE_CHAR, '50', null, null, null, null, 'usename'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026120501, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026120502) {
        // The surnames tell whose an account is now, not the first name: the adults to look at for their account are
        // looked at again, and those linked to their own go by its name, without waiting for the night's round.
        \local_oksigeniafamily\local\families::recheck_account_review();
        upgrade_plugin_savepoint(true, 2026120502, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026120505) {
        // An adult whose mail comes back: the address, what happened, what the other side said and when, as Oksigenia
        // Marandu heard it. The hourly round fills it from what Marandu already knows.
        $table = new xmldb_table('local_oksigeniafamily_adult');
        $fields = [
            new xmldb_field('mailbad', XMLDB_TYPE_CHAR, '100', null, null, null, null, 'quiet'),
            new xmldb_field('mailbadevent', XMLDB_TYPE_CHAR, '10', null, null, null, null, 'mailbad'),
            new xmldb_field('mailbadwhy', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'mailbadevent'),
            new xmldb_field('mailbadtime', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'mailbadwhy'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026120505, 'local', 'oksigeniafamily');
    }

    if ($oldversion < 2026120600) {
        // What took an adult out of their household. One that a person took out, the school's data does not bring back
        // (importer::plan()): a parent who died, whom the program still lists as a guardian (6 December 2026).
        $table = new xmldb_table('local_oksigeniafamily_adult');
        $field = new xmldb_field('leftby', XMLDB_TYPE_CHAR, '20', null, null, null, null, 'mailbadtime');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // Those already taken out by a person, as the log of the site tells it.
        if ($dbman->table_exists('logstore_standard_log')) {
            $like = $DB->sql_like('other', ':reason');
            $ids = $DB->get_fieldset_sql(
                "SELECT DISTINCT objectid
                   FROM {logstore_standard_log}
                  WHERE eventname = :eventname AND $like",
                ['eventname' => '\\local_oksigeniafamily\\event\\adult_removed', 'reason' => '%"reason":"manual"%']
            );
            foreach (array_chunk(array_filter(array_map('intval', $ids)), 500) as $chunk) {
                [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
                $DB->set_field_select(
                    'local_oksigeniafamily_adult',
                    'leftby',
                    'manual',
                    "id $in AND status = :left AND leftby IS NULL",
                    $params + ['left' => 'left']
                );
            }
        }
        upgrade_plugin_savepoint(true, 2026120600, 'local', 'oksigeniafamily');
    }

    return true;
}
