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

namespace tool_hndformatmove\output;

use core\output\renderable;
use core\output\renderer_base;
use core\output\templatable;
use tool_hndformatmove\local\run;
use tool_hndformatmove\local\words;

/**
 * The list of runs.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class runs_page implements renderable, templatable {
    /**
     * Set what the page shows.
     *
     * @param int $page Which page of the list, from 0.
     */
    public function __construct(
        /** @var int Which page of the list, from 0. */
        private readonly int $page,
    ) {
    }

    #[\Override]
    public function export_for_template(renderer_base $output) {
        global $DB;

        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $runs = $DB->get_records_sql(
            "SELECT r.id, r.action, r.status, r.timecreated, r.userid, $names,
                    (SELECT COUNT(1) FROM {tool_hndformatmove_course} rc WHERE rc.runid = r.id) AS courses
               FROM {tool_hndformatmove_run} r
          LEFT JOIN {user} u ON u.id = r.userid
           ORDER BY r.id DESC",
            [],
            $this->page * links::PERPAGE,
            links::PERPAGE
        );
        $rows = [];
        foreach ($runs as $run) {
            $rows[] = [
                'url' => links::to('run', ['id' => $run->id])->out(false),
                'when' => words::moment($run->timecreated),
                'what' => get_string('action_' . $run->action, 'tool_hndformatmove'),
                'courses' => words::number($run->courses),
                'state' => get_string('runstate_' . $run->status, 'tool_hndformatmove'),
                'who' => $run->userid && $run->firstname !== null ? fullname($run) : get_string('nobody', 'tool_hndformatmove'),
            ];
        }
        return [
            'hasrows' => (bool) $rows,
            'rows' => $rows,
            'paging' => $output->paging_bar(
                $DB->count_records(run::TABLE),
                $this->page,
                links::PERPAGE,
                links::to('runs')
            ),
        ];
    }
}
