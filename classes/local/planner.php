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

namespace tool_hndformatmove\local;

/**
 * Works out what a run would do. It writes only to the tables of this tool.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class planner {
    /** @var int How many courses are worked out at a time. */
    public const BATCH = 100;

    /** @var int A trial of up to this many courses is worked out at once, and a longer one in the background. */
    public const ATONCE = 200;

    /**
     * Create a run and work out its trial, or leave that to the background when it is long.
     *
     * @param string $action One of the kinds of run.
     * @param string $sourceformat The format to leave, to copy, or to go back to.
     * @param string|null $targetformat The format to move to.
     * @param array $courses Course id => id of the copy to go back with, or null.
     * @param int $userid Who asked for it.
     * @return run
     */
    public function create(string $action, string $sourceformat, ?string $targetformat, array $courses, int $userid): run {
        $run = run::create($action, $sourceformat, $targetformat, $courses, $userid);
        if (count($courses) > self::ATONCE) {
            worker::queue();
            return $run;
        }
        do {
            $isleft = $this->plan($run);
        } while ($isleft);
        return $run;
    }

    /**
     * Work out the next courses of a trial.
     *
     * @param run $run The run.
     * @return bool Whether there are more.
     */
    public function plan(run $run): bool {
        global $DB;

        $rows = $DB->get_records(run::COURSES, ['runid' => $run->record->id, 'status' => 'new'], 'id', '*', 0, self::BATCH);
        if ($rows) {
            $rows = array_column($rows, null, 'courseid');
            $courses = $this->get_courses(array_keys($rows));
            $run->record->action === run::BACK
                ? $this->plan_return($run, $rows, $courses)
                : $this->plan_departure($run, $rows, $courses);
            $DB->set_field(run::TABLE, 'timeactive', time(), ['id' => $run->record->id]);
        }
        if (count($rows) === self::BATCH) {
            return true;
        }
        $run->set_ready();
        return false;
    }

    /**
     * Read courses with everything that holds need.
     *
     * @param array $courseids Which courses.
     * @return array Course id => record, or null when the course is gone.
     */
    public function get_courses(array $courseids): array {
        global $DB;

        if (!$courseids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $fields = \context_helper::get_preload_record_columns_sql('ctx');
        $courses = $DB->get_records_sql(
            "SELECT c.*, $fields
               FROM {course} c
               JOIN {context} ctx ON ctx.instanceid = c.id AND ctx.contextlevel = :level
              WHERE c.id $insql",
            $params + ['level' => CONTEXT_COURSE]
        );
        return array_replace(array_fill_keys($courseids, null), $courses);
    }

    /**
     * Work out courses that would leave their format, or be copied.
     *
     * @param run $run The run.
     * @param array $rows Course id => the record in the run.
     * @param array $courses What get_courses() gave.
     */
    private function plan_departure(run $run, array $rows, array $courses): void {
        $source = $run->get_source();
        $held = (new holds())->check($courses, $run) + array_fill_keys($run->find_in_other_runs(), 'inanotherrun');
        $counts = (new course_report([]))->get_counts(array_fill_keys(array_keys($rows), $source->get_format()));
        $stuck = $source->get_migrations(array_keys($rows))['stuck'];
        $listed = $this->find_listed_names(array_keys($rows), $source->get_format());
        foreach ($rows as $courseid => $row) {
            $details = (array) $counts[$courseid] + [
                'stuck' => in_array($courseid, $stuck),
                'hiddenlisted' => in_array($courseid, $listed),
            ];
            $this->save($row, isset($held[$courseid]) ? 'held' : 'ready', $held[$courseid] ?? null, $details);
        }
    }

    /**
     * Work out courses that would go back.
     *
     * @param run $run The run.
     * @param array $rows Course id => the record in the run.
     * @param array $courses What get_courses() gave.
     */
    private function plan_return(run $run, array $rows, array $courses): void {
        $all = copy::get_many(array_column($rows, 'copyid'));
        $copies = array_map(static fn($row) => $all[$row->copyid] ?? null, $rows);
        $held = (new holds())->check($courses, $run, array_filter($copies))
            + array_fill_keys($run->find_in_other_runs(), 'inanotherrun');
        // Without a course or a copy there is nothing to compare.
        $readable = array_filter($courses, static fn($course) => $course && $copies[$course->id]);
        $changes = $this->get_changes($readable, $copies, $run->get_source());
        foreach ($rows as $courseid => $row) {
            $state = isset($held[$courseid]) ? 'held' : (empty($changes[$courseid]) ? 'ready' : 'ask');
            $this->save($row, $state, $held[$courseid] ?? null, [
                'pictures' => (int) $copies[$courseid]?->record->pictures,
                'icons' => (int) $copies[$courseid]?->record->icons,
                'changes' => (object) ($changes[$courseid] ?? []),
            ]);
        }
    }

    /**
     * Say what changed in courses since they were moved.
     *
     * @param array $courses Course id => record.
     * @param array $copies Course id => the copy it would go back with.
     * @param source $source The format to go back to.
     * @return array Course id => what shape::get_changes() gives.
     */
    public function get_changes(array $courses, array $copies, source $source): array {
        $shape = new shape();
        $formats = array_map(static fn($course) => $course->format, $courses);
        $shapes = $shape->read($formats);
        $left = array_filter($formats, static fn($format) => $format !== $source->get_format());
        $blocks = (new block_positions())->count_changes($left, $source->get_format());
        $newer = $this->find_newer_copies($formats, $copies, $source);
        $changes = [];
        foreach ($courses as $courseid => $course) {
            $changes[$courseid] = $shape->get_changes(
                $course,
                $copies[$courseid],
                $shapes[$courseid],
                $blocks[$courseid] ?? 0,
                $newer[$courseid] ?? 0
            );
        }
        return $changes;
    }

    /**
     * Find courses that were moved again later, with a newer copy than the one they would go back with.
     *
     * @param array $formats Course id => the format that the course has now.
     * @param array $copies Course id => the copy it would go back with.
     * @param source $source The format to go back to.
     * @return array Course id => when the newest such copy was made.
     */
    private function find_newer_copies(array $formats, array $copies, source $source): array {
        global $DB;

        if (!$formats) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($formats), SQL_PARAMS_NAMED);
        $moved = $DB->get_records_select(
            copy::TABLE,
            "courseid $insql AND sourceformat = :format AND status = :complete AND timemoved > 0 AND timeback = 0",
            $params + ['format' => $source->get_format(), 'complete' => copy::COMPLETE],
            'id',
            'id, courseid, movedto, timecreated'
        );
        $newer = [];
        foreach ($moved as $copy) {
            // Two moves can happen in one second, so the order of the ids counts.
            if ($copy->id > $copies[$copy->courseid]->record->id && $copy->movedto === $formats[$copy->courseid]) {
                $newer[$copy->courseid] = (int) $copy->timecreated;
            }
        }
        return $newer;
    }

    /**
     * Find courses with hidden sections and a setting that lists the names of hidden sections.
     *
     * @param array $courseids Which courses.
     * @param string $format The format whose setting counts.
     * @return array Course ids.
     */
    private function find_listed_names(array $courseids, string $format): array {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        return $DB->get_fieldset_sql(
            "SELECT DISTINCT o.courseid
               FROM {course_format_options} o
               JOIN {course_sections} cs ON cs.course = o.courseid AND cs.section > 0 AND cs.visible = 0
              WHERE o.courseid $insql AND o.format = :format AND o.sectionid = 0 AND o.name = :name
                    AND " . $DB->sql_compare_text('o.value') . " = " . $DB->sql_compare_text(':zero'),
            $params + ['format' => $format, 'name' => 'hiddensections', 'zero' => '0']
        );
    }

    /**
     * Save what was worked out for one course.
     *
     * @param \stdClass $row The record in the run.
     * @param string $status Its state.
     * @param string|null $reason Why it is held.
     * @param array $details Numbers for the page. Never a name.
     */
    private function save(\stdClass $row, string $status, ?string $reason, array $details): void {
        global $DB;

        $DB->update_record(run::COURSES, (object) [
            'id' => $row->id,
            'status' => $status,
            'reason' => $reason,
            'details' => json_encode($details),
        ]);
    }
}
