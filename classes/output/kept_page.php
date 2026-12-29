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
use tool_hndformatmove\local\copy;
use tool_hndformatmove\local\formats;
use tool_hndformatmove\local\words;

/**
 * The list of safe copies.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class kept_page implements renderable, templatable {
    /**
     * Set what the page shows.
     *
     * @param string $name Part of the name of a course, or nothing for all.
     * @param int $page Which page of the list, from 0.
     */
    public function __construct(
        /** @var string Part of the name of a course, or nothing for all. */
        private readonly string $name,
        /** @var int Which page of the list, from 0. */
        private readonly int $page,
    ) {
    }

    #[\Override]
    public function export_for_template(renderer_base $output) {
        global $DB;

        $where = 'k.status = :complete';
        $params = ['complete' => copy::COMPLETE];
        if (trim($this->name) !== '') {
            $where .= ' AND (' . $DB->sql_like('c.fullname', ':fullname', false, false)
                . ' OR ' . $DB->sql_like('c.shortname', ':shortname', false, false) . ')';
            $params['fullname'] = $params['shortname'] = '%' . $DB->sql_like_escape(trim($this->name)) . '%';
        }
        $from = '{tool_hndformatmove_copy} k JOIN {course} c ON c.id = k.courseid';
        $context = \context_helper::get_preload_record_columns_sql('ctx');
        $copies = $DB->get_records_sql(
            "SELECT k.id AS copyid, k.sourceformat, k.pictures, k.icons, k.timecreated, k.timemoved, k.timeback,
                    c.id, c.fullname, $context
               FROM $from
               JOIN {context} ctx ON ctx.instanceid = c.id AND ctx.contextlevel = :level
              WHERE $where
           ORDER BY k.id DESC",
            $params + ['level' => CONTEXT_COURSE],
            $this->page * links::PERPAGE,
            links::PERPAGE
        );
        $rows = [];
        foreach ($copies as $copy) {
            \context_helper::preload_from_record($copy);
            $rows[] = [
                'url' => links::to('kept', ['id' => $copy->copyid])->out(false),
                'name' => links::course_name($copy),
                'format' => formats::instance()->get_name($copy->sourceformat),
                'day' => words::day($copy->timecreated),
                'pictures' => words::number($copy->pictures),
                'icons' => words::number($copy->icons),
                'state' => self::get_state($copy),
            ];
        }
        $count = $DB->count_records_sql("SELECT COUNT(1) FROM $from WHERE $where", $params);
        return [
            'url' => links::to('kept')->out(false),
            'name' => $this->name,
            'hasrows' => (bool) $rows,
            'rows' => $rows,
            'paging' => $output->paging_bar($count, $this->page, links::PERPAGE, links::to('kept', ['name' => $this->name])),
        ];
    }

    /**
     * What happened to the course after the copy was taken.
     *
     * @param \stdClass $copy The record of the copy.
     * @return string
     */
    public static function get_state(\stdClass $copy): string {
        $state = $copy->timeback ? 'back' : ($copy->timemoved ? 'moved' : 'only');
        return get_string('copystate_' . $state, 'tool_hndformatmove');
    }
}
