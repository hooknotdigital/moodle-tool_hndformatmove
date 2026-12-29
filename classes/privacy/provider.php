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

namespace tool_hndformatmove\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use tool_hndformatmove\local\run;

/**
 * Says what the tool knows about people. That is only who started a run.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    #[\Override]
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(run::TABLE, [
            'userid' => 'privacy:metadata:run:userid',
            'action' => 'privacy:metadata:run:action',
            'status' => 'privacy:metadata:run:status',
            'timecreated' => 'privacy:metadata:run:timecreated',
            'timestarted' => 'privacy:metadata:run:timestarted',
            'timefinished' => 'privacy:metadata:run:timefinished',
        ], 'privacy:metadata:run');
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:core_files');
        return $collection;
    }

    #[\Override]
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $contextlist->add_from_sql(
            "SELECT ctx.id
               FROM {context} ctx
              WHERE ctx.contextlevel = :level
                    AND EXISTS (SELECT 1 FROM {tool_hndformatmove_run} r WHERE r.userid = :userid)",
            ['level' => CONTEXT_SYSTEM, 'userid' => $userid]
        );
        return $contextlist;
    }

    #[\Override]
    public static function get_users_in_context(userlist $userlist) {
        if ($userlist->get_context()->contextlevel == CONTEXT_SYSTEM) {
            $userlist->add_from_sql('userid', 'SELECT r.userid FROM {tool_hndformatmove_run} r WHERE r.userid > 0', []);
        }
    }

    #[\Override]
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        $context = \context_system::instance();
        if (!in_array($context->id, $contextlist->get_contextids())) {
            return;
        }
        $runs = $DB->get_records_sql(
            "SELECT r.id, r.action, r.status, r.timecreated, r.timestarted, r.timefinished,
                    (SELECT COUNT(1) FROM {tool_hndformatmove_course} rc WHERE rc.runid = r.id) AS courses
               FROM {tool_hndformatmove_run} r
              WHERE r.userid = :userid
           ORDER BY r.id",
            ['userid' => $contextlist->get_user()->id]
        );
        if (!$runs) {
            return;
        }
        $time = static fn($value) => $value ? transform::datetime($value) : null;
        writer::with_context($context)->export_data([get_string('pluginname', 'tool_hndformatmove')], (object) [
            'runs' => array_map(static fn($run) => (object) [
                'action' => get_string('action_' . $run->action, 'tool_hndformatmove'),
                'status' => get_string('runstate_' . $run->status, 'tool_hndformatmove'),
                'courses' => (int) $run->courses,
                'timecreated' => $time($run->timecreated),
                'timestarted' => $time($run->timestarted),
                'timefinished' => $time($run->timefinished),
            ], array_values($runs)),
        ]);
    }

    #[\Override]
    public static function delete_data_for_all_users_in_context(\context $context) {
        if ($context->contextlevel == CONTEXT_SYSTEM) {
            self::forget('userid > 0', []);
        }
    }

    #[\Override]
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        if (in_array(\context_system::instance()->id, $contextlist->get_contextids())) {
            self::forget('userid = :userid', ['userid' => $contextlist->get_user()->id]);
        }
    }

    #[\Override]
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;

        $userids = $userlist->get_userids();
        if ($userids && $userlist->get_context()->contextlevel == CONTEXT_SYSTEM) {
            [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
            self::forget("userid $insql", $params);
        }
    }

    /**
     * Take the person off runs. The runs stay, because they explain what happened to courses.
     *
     * @param string $where Which runs.
     * @param array $params The parameters of the condition.
     */
    private static function forget(string $where, array $params): void {
        global $DB;

        foreach ($DB->get_records_select(run::TABLE, $where, $params) as $record) {
            // The work is done as this person, so it cannot go on by itself.
            (new run($record))->stop('usergone');
            $DB->set_field(run::TABLE, 'userid', 0, ['id' => $record->id]);
        }
    }
}
