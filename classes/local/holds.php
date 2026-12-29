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
 * Finds the courses that must be left alone, and why.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class holds {
    /** @var int A backup that has not moved for this long is taken for dead. */
    private const BACKUPAGE = 2 * DAYSECS;

    /**
     * Check some courses.
     *
     * @param array $courses Course id => what planner::get_courses() gives.
     * @param run $run The run they are in.
     * @param copy[] $copies Course id => the copy it would go back with.
     * @param bool $ishalfmoved Whether a first try has changed the format of these courses already, and was then cut off.
     * @return array Course id => key of a reason. Courses that can go on are left out.
     */
    public function check(array $courses, run $run, array $copies = [], bool $ishalfmoved = false): array {
        $held = [];
        foreach ($courses as $courseid => $course) {
            $reason = $course && $courseid != SITEID
                ? $this->check_course($course, $run, $copies[$courseid] ?? null, $ishalfmoved)
                : 'coursegone';
            if ($reason) {
                $held[$courseid] = $reason;
            }
        }
        $rest = array_diff_key($courses, $held);
        $held += array_fill_keys($this->get_running_backups(array_keys($rest)), 'backuprunning');

        $source = $run->get_source();
        if ($run->record->action !== run::BACK) {
            $held += array_fill_keys($source->get_migrations(array_keys($rest))['waiting'], 'migrationwaiting');
            return $held;
        }
        // A course that is already in the format does not enter it again.
        $entering = array_filter($rest, static fn($course) => $course->format !== $source->get_format());
        return $held + $source->check_return(array_keys($entering));
    }

    /**
     * Check what can be seen from the course itself.
     *
     * @param \stdClass $course The whole record, with the fields that preload its context.
     * @param run $run The run it is in.
     * @param copy|null $copy The copy it would go back with.
     * @param bool $ishalfmoved Whether its format has been changed already.
     * @return string|null
     */
    private function check_course(\stdClass $course, run $run, ?copy $copy, bool $ishalfmoved): ?string {
        $formats = formats::instance();
        $source = $run->get_source();
        $isback = $run->record->action === run::BACK;
        $issame = $course->format === $source->get_format();
        \context_helper::preload_from_record(clone($course));

        if (!has_capability('moodle/course:update', \context_course::instance($course->id), $run->record->userid)) {
            return 'nopermission';
        }
        if (!empty($course->deletioninprogress)) {
            return 'deleting';
        }
        if (!$isback) {
            return $issame || $ishalfmoved ? ($run->get_target()?->is_ready()) : 'wrongformat';
        }
        if ($copy?->record->status !== copy::COMPLETE || $copy->record->courseid != $course->id) {
            return 'nocopy';
        }
        if ($notready = $source->is_ready_for_return()) {
            return $notready;
        }
        if ($issame) {
            return null;
        }
        if (!$formats->get_source($source->get_format())) {
            // Settings of a format that this tool does not move courses to. They wait until somebody chooses that format.
            return 'wrongformat';
        }
        $isknown = $course->format === $copy->record->movedto || $formats->is_from_moodle($course->format);
        return $isknown ? null : 'otherformat';
    }

    /**
     * Find courses with a backup or restore at work.
     *
     * @param array $courseids Which courses to look at.
     * @return array Course ids.
     */
    private function get_running_backups(array $courseids): array {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/backup/util/interfaces/checksumable.class.php');
        require_once($CFG->dirroot . '/backup/backup.class.php');

        // There are only ever a few of these, so all are read and matched here. One that still waits for its first run of cron
        // has no time of change yet.
        $since = time() - self::BACKUPAGE;
        $rows = $DB->get_records_select(
            'backup_controllers',
            'status >= :from AND status < :to AND (timemodified > :changed OR (timemodified = 0 AND timecreated > :created))',
            [
                'from' => \backup::STATUS_NEED_PRECHECK,
                'to' => \backup::STATUS_FINISHED_ERR,
                'changed' => $since,
                'created' => $since,
            ],
            '',
            'id, operation, type, itemid'
        );
        $found = [];
        $inside = ['course_sections' => [], 'course_modules' => []];
        foreach ($rows as $row) {
            // A restore always notes the course it goes into. A backup notes what is saved, which can be a part of a course.
            if ($row->operation === \backup::OPERATION_RESTORE || $row->type === \backup::TYPE_1COURSE) {
                $found[] = (int) $row->itemid;
            } else if ($row->type === \backup::TYPE_1SECTION) {
                $inside['course_sections'][] = $row->itemid;
            } else if ($row->type === \backup::TYPE_1ACTIVITY) {
                $inside['course_modules'][] = $row->itemid;
            }
        }
        foreach (array_filter($inside) as $table => $ids) {
            [$insql, $params] = $DB->get_in_or_equal($ids);
            array_push($found, ...array_map('intval', $DB->get_fieldset_select($table, 'course', "id $insql", $params)));
        }
        return array_intersect($courseids, $found);
    }
}
