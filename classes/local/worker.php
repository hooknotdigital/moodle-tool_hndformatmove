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

use core\task\manager;

/**
 * Does the work of all runs, one course at a time.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class worker {
    /** @var string The background task that calls this class. */
    private const TASK = '\tool_hndformatmove\task\work';

    /** @var int A lock that was not given back is free again after this many seconds. */
    private const LOCKLIFE = HOURSECS;

    /**
     * Set the limits.
     *
     * @param int $seconds No new course is begun after this many seconds.
     * @param mover|null $mover What changes the courses.
     */
    public function __construct(
        /** @var int No new course is begun after this many seconds. */
        private readonly int $seconds = 4 * MINSECS,
        /** @var mover|null What changes the courses. */
        private ?mover $mover = null,
    ) {
        $this->mover ??= new mover();
    }

    /**
     * Get the lock that only one worker has at a time.
     *
     * @param int $wait How many seconds to wait for it.
     * @return \core\lock\lock|bool
     */
    private static function get_lock(int $wait): \core\lock\lock|bool {
        return \core\lock\lock_config::get_lock_factory('tool_hndformatmove')->get_lock('work', $wait, self::LOCKLIFE);
    }

    /**
     * Work until there is no more to do or the time is over.
     *
     * @param int $taskid The id of the background task that is running this.
     */
    public function run(int $taskid = 0): void {
        $lock = self::get_lock(10);
        if (!$lock) {
            mtrace('Another worker is running.');
            return;
        }
        raise_memory_limit(MEMORY_EXTRA);
        try {
            $this->pick_up();
            $end = time() + $this->seconds;
            // One piece is done in any case. Otherwise a process that starts with little memory left would never get on.
            for ($done = 0; time() < $end && (!$done || !$this->is_memory_low()) && $this->do_next(); $done++) {
                // Everything a course left in memory goes, so that a long run needs no more than a short one.
                \core_courseformat\base::reset_course_cache();
                get_fast_modinfo(0, 0, true);
            }
        } finally {
            $lock->release();
            \core\cron::setup_user();
        }
        if (run::is_work_waiting()) {
            self::queue($taskid);
        }
    }

    /**
     * Ask for the background task, unless one is about to run.
     *
     * @param int $except The id of the task that is running now. It is still in the table.
     */
    public static function queue(int $except = 0): void {
        global $DB;

        // A task that was cut off also stays in the table for a while. It has a start time and will not run again soon.
        $isqueued = $DB->record_exists_select(
            'task_adhoc',
            'classname = :classname AND id <> :except AND timestarted IS NULL AND nextruntime <= :soon
                AND (attemptsavailable > 0 OR attemptsavailable IS NULL)',
            ['classname' => self::TASK, 'except' => $except, 'soon' => time() + 5 * MINSECS]
        );
        if (!$isqueued) {
            manager::queue_adhoc_task(new \tool_hndformatmove\task\work());
        }
    }

    /**
     * Start again when work is waiting and nobody is doing it.
     */
    public static function revive(): void {
        if (!run::is_work_waiting()) {
            return;
        }
        $lock = self::get_lock(0);
        if ($lock) {
            $lock->release();
            self::queue();
        }
    }

    /**
     * Look after courses that a worker had in hand when it died. The caller has the lock, so no worker is alive.
     */
    private function pick_up(): void {
        global $DB;

        foreach ($DB->get_records(run::COURSES, ['status' => 'running']) as $row) {
            $run = run::get($row->runid);
            // Nothing goes on in a run that somebody ended in the meantime.
            if ($row->attempts < run::MAXATTEMPTS && $run->record->status !== run::FINISHED) {
                $DB->set_field(run::COURSES, 'status', 'waiting', ['id' => $row->id]);
                continue;
            }
            $this->mover->has_changed($row, $run);
            $this->finish($row, $run, 'failed', 'cutoff');
        }
    }

    /**
     * Do the next piece of work.
     *
     * @return bool Whether there was any.
     */
    private function do_next(): bool {
        global $DB;

        $preparing = $DB->get_records(run::TABLE, ['status' => run::PREPARING], 'id', '*', 0, 1);
        if ($preparing) {
            $run = new run(reset($preparing));
            try {
                (new planner())->plan($run);
            } catch (\Throwable $error) {
                mtrace("The trial of run {$run->record->id} failed: " . $this->undo($error));
                $run->give_up();
            }
            return true;
        }
        $row = run::claim();
        if (!$row) {
            return false;
        }
        $run = run::get($row->runid);
        if ($reason = $this->become($run->record->userid)) {
            $run->stop($reason);
            $DB->update_record(
                run::COURSES,
                (object) ['id' => $row->id, 'status' => 'waiting', 'attempts' => $row->attempts - 1]
            );
            return true;
        }
        try {
            [$status, $reason] = $this->mover->process($row, $run);
            $this->finish($row, $run, $status, $reason);
        } catch (\Throwable $error) {
            $this->fail($row, $run, $error);
        }
        return true;
    }

    /**
     * Work as the person who started a run. This is done for each course, because rights can go while a run is going on.
     *
     * @param int $userid Who.
     * @return string|null Null when that person may still work here, otherwise the key of a reason.
     */
    private function become(int $userid): ?string {
        try {
            $user = \core_user::get_user($userid, '*', MUST_EXIST);
            \core_user::require_active_user($user, true);
        } catch (\moodle_exception) {
            return 'usergone';
        }
        // Core keeps the roles of a person who stays signed in, so this one is signed out first.
        \core\cron::setup_user();
        \core\cron::setup_user($user);
        return has_capability(controller::CAPABILITY, \context_system::instance()) ? null : 'rightsgone';
    }

    /**
     * Undo what was begun when something went wrong.
     *
     * @param \Throwable $error What went wrong.
     * @return string The kind of error. Its message can have queries, paths or names in it, so nobody gets to see that.
     */
    private function undo(\Throwable $error): string {
        global $DB;

        if ($DB->is_transaction_started()) {
            $DB->force_transaction_rollback();
        }
        return get_class($error);
    }

    /**
     * Note that a course failed. The others go on.
     *
     * @param \stdClass $row The record of the course in the run.
     * @param run $run The run.
     * @param \Throwable $error What went wrong.
     */
    private function fail(\stdClass $row, run $run, \Throwable $error): void {
        $type = $this->undo($error);
        mtrace("Course $row->courseid failed: $type");
        $row->errortype = \core_text::substr($type, 0, 100);
        $haschanged = $this->mover->has_changed($row, $run);
        if ($error instanceof \moodle_exception && $error->errorcode === 'reason_' . copier::ERROR) {
            $reason = copier::ERROR;
        } else if ($run->record->action === run::BACK) {
            $reason = $haschanged ? 'failedback' : 'failedbefore';
        } else {
            $reason = $haschanged ? 'failedafter' : 'failedbefore';
        }
        $this->finish($row, $run, 'failed', $reason);
    }

    /**
     * Save how a course came out, and finish the run when it was the last one.
     *
     * @param \stdClass $row The record of the course in the run.
     * @param run $run The run.
     * @param string $status Its new state.
     * @param string|null $reason Key of a reason.
     */
    private function finish(\stdClass $row, run $run, string $status, ?string $reason): void {
        global $DB;

        $DB->update_record(run::COURSES, (object) [
            'id' => $row->id,
            'status' => $status,
            'reason' => $reason,
            'errortype' => $row->errortype,
            'timefinished' => time(),
        ]);
        $DB->set_field(run::TABLE, 'timeactive', time(), ['id' => $run->record->id]);
        $run->finish_when_done();
    }

    /**
     * Whether most of the memory is used.
     *
     * @return bool
     */
    protected function is_memory_low(): bool {
        $limit = ini_get('memory_limit');
        return (int) $limit > 0 && memory_get_usage() > 0.7 * get_real_size($limit);
    }
}
