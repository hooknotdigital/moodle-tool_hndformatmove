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
 * Does what the buttons ask for. Every method checks the permission itself.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class controller {
    /** @var string The permission to change courses. */
    public const CAPABILITY = 'tool/hndformatmove:move';

    /**
     * Refuse anybody who may not change courses.
     */
    private function check(): void {
        require_capability(self::CAPABILITY, \context_system::instance());
    }

    /**
     * Get a run, or stop when there is none.
     *
     * @param int $runid Which run.
     * @return run
     */
    private function get_run(int $runid): run {
        return run::get($runid) ?? throw new \moodle_exception('norun', 'tool_hndformatmove');
    }

    /**
     * Try a move or a copy of some courses.
     *
     * @param string $action run::MOVE or run::COPY.
     * @param array $courseids Which courses. Those in a format that the tool cannot read are left out.
     * @return run
     */
    public function try_courses(string $action, array $courseids): run {
        global $DB;

        $this->check();
        $formats = [];
        foreach (array_chunk($courseids, 500) as $chunk) {
            $formats += $DB->get_records_list('course', 'id', $chunk, 'id', 'id, format');
        }
        $formats = array_intersect(array_column($formats, 'format', 'id'), array_keys(formats::instance()->get_sources()));
        // One run has one format to leave. The list can only hold more than one when the tool knows more than one.
        $format = (string) reset($formats);
        $courses = array_fill_keys(array_keys($formats, $format, true), null);
        $target = $action === run::MOVE ? formats::instance()->get_default_target()->get_format() : null;
        return $this->create($action, $format, $target, $courses);
    }

    /**
     * Try a move or a copy of a whole list. Courses in a format that the tool cannot read are left out.
     *
     * @param string $action run::MOVE or run::COPY.
     * @param array $filters The filters of the list.
     * @return run
     */
    public function try_list(string $action, array $filters): run {
        $this->check();
        return $this->try_courses($action, (new course_report($filters))->get_movable_ids(run::MAXCOURSES + 1));
    }

    /**
     * Try to take courses of a run back.
     *
     * @param int $runid The run that moved them.
     * @param array|null $courseids Which courses, or null for all of them.
     * @return run
     */
    public function try_back(int $runid, ?array $courseids = null): run {
        $this->check();
        $run = $this->get_run($runid);
        if ($run->record->action !== run::MOVE) {
            throw new \moodle_exception('nothingticked', 'tool_hndformatmove');
        }
        $courses = $run->find_moved();
        if ($courseids !== null) {
            $courses = array_intersect_key($courses, array_flip($courseids));
        }
        return $this->create(run::BACK, $run->record->sourceformat, null, $courses);
    }

    /**
     * Try to put one copy back.
     *
     * @param int $copyid Which copy.
     * @return run
     */
    public function try_copy_back(int $copyid): run {
        $this->check();
        $copy = copy::get($copyid) ?? throw new \moodle_exception('reason_nocopy', 'tool_hndformatmove');
        return $this->create(run::BACK, $copy->record->sourceformat, null, [$copy->record->courseid => $copyid]);
    }

    /**
     * Try the failed courses of a run again.
     *
     * @param int $runid Which run.
     * @return run
     */
    public function try_again(int $runid): run {
        $this->check();
        $run = $this->get_run($runid);
        $courses = $run->find_failed();
        if ($run->record->action !== run::BACK) {
            // Each course gets a new copy.
            $courses = array_fill_keys(array_keys($courses), null);
        }
        return $this->create($run->record->action, $run->record->sourceformat, $run->record->targetformat, $courses);
    }

    /**
     * Create a trial for the person who is signed in.
     *
     * @param string $action One of the kinds of run.
     * @param string $sourceformat The format to leave, to copy, or to go back to.
     * @param string|null $targetformat The format to move to.
     * @param array $courses Course id => id of the copy, or null.
     * @return run
     */
    private function create(string $action, string $sourceformat, ?string $targetformat, array $courses): run {
        global $USER;

        return (new planner())->create($action, $sourceformat, $targetformat, $courses, $USER->id);
    }

    /**
     * Start a trial, as the person who is signed in. Somebody else may have made it.
     *
     * @param int $runid Which run.
     * @param array $ticked Courses on the page that need a decision and got a tick.
     * @param bool $onepage Whether moved courses show all sections on one page.
     */
    public function start(int $runid, array $ticked, bool $onepage): void {
        global $USER;

        $this->check();
        $run = $this->get_run($runid);
        $run->include_courses($ticked);
        if ($run->start($run->record->action === run::MOVE ? ['onepage' => $onepage] : [], $USER->id)) {
            worker::queue();
        } else if ($run->record->status === run::READY) {
            // It could be started, but no course is left to do.
            throw new \moodle_exception('nothingticked', 'tool_hndformatmove');
        }
    }

    /**
     * Say yes to courses that need a decision.
     *
     * @param int $runid Which run.
     * @param array|null $courseids Which courses, or null for all.
     */
    public function include_courses(int $runid, ?array $courseids): void {
        $this->check();
        $this->get_run($runid)->include_courses($courseids);
    }

    /**
     * Stop a run before its next course.
     *
     * @param int $runid Which run.
     */
    public function stop(int $runid): void {
        $this->check();
        $this->get_run($runid)->stop();
    }

    /**
     * Go on with a stopped run, as the person who is signed in.
     *
     * @param int $runid Which run.
     */
    public function carry_on(int $runid): void {
        global $USER;

        $this->check();
        if ($this->get_run($runid)->carry_on($USER->id)) {
            worker::queue();
        }
    }

    /**
     * End a stopped run.
     *
     * @param int $runid Which run.
     */
    public function end(int $runid): void {
        $this->check();
        $this->get_run($runid)->end();
    }

    /**
     * Delete a trial.
     *
     * @param int $runid Which run.
     */
    public function discard(int $runid): void {
        $this->check();
        $this->get_run($runid)->discard();
    }

    /**
     * Whether a run that is not finished needs a copy.
     *
     * @param copy $copy The copy.
     * @return bool
     */
    public static function is_copy_in_use(copy $copy): bool {
        global $DB;

        return $DB->record_exists_sql(
            "SELECT 1
               FROM {tool_hndformatmove_course} rc
               JOIN {tool_hndformatmove_run} r ON r.id = rc.runid
              WHERE rc.courseid = :courseid AND rc.status IN ('waiting', 'running') AND r.status IN (:running, :stopped)",
            ['courseid' => $copy->record->courseid, 'running' => run::RUNNING, 'stopped' => run::STOPPED]
        );
    }

    /**
     * Delete a copy for good.
     *
     * @param int $copyid Which copy.
     */
    public function delete_copy(int $copyid): void {
        $this->check();
        $copy = copy::get($copyid) ?? throw new \moodle_exception('reason_nocopy', 'tool_hndformatmove');
        if (self::is_copy_in_use($copy)) {
            throw new \moodle_exception('copyinuse', 'tool_hndformatmove');
        }
        $copy->delete();
        if (\context_course::instance($copy->record->courseid, IGNORE_MISSING)) {
            \tool_hndformatmove\event\copy_deleted::create_from_copy($copy, [
                'pictures' => (int) $copy->record->pictures,
                'icons' => (int) $copy->record->icons,
            ])->trigger();
        }
    }
}
