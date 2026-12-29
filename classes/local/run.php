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
 * One job: move courses, take safe copies, or take courses back. It starts as a trial.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class run {
    /** @var string The table of runs. */
    public const TABLE = 'tool_hndformatmove_run';

    /** @var string The table of courses in runs. */
    public const COURSES = 'tool_hndformatmove_course';

    /** @var string Courses leave the format. */
    public const MOVE = 'move';

    /** @var string A safe copy is taken, and nothing else. */
    public const COPY = 'copy';

    /** @var string Courses go back to the format. */
    public const BACK = 'back';

    /** @var string The trial is not worked out yet. */
    public const PREPARING = 'preparing';

    /** @var string The trial can be read and started. */
    public const READY = 'ready';

    /** @var string The work is going on. */
    public const RUNNING = 'running';

    /** @var string The work was stopped and can go on. */
    public const STOPPED = 'stopped';

    /** @var string Nothing more will happen. */
    public const FINISHED = 'finished';

    /** @var int The most courses in one run. */
    public const MAXCOURSES = 5000;

    /** @var int After this many starts, a course that is cut off each time is given up. */
    public const MAXATTEMPTS = 2;

    /**
     * Wrap a record.
     *
     * @param \stdClass $record The whole record.
     */
    public function __construct(
        /** @var \stdClass The whole record. */
        public \stdClass $record,
    ) {
    }

    /**
     * Get a run.
     *
     * @param int $id Which run.
     * @return self|null
     */
    public static function get(int $id): ?self {
        global $DB;

        $record = $DB->get_record(self::TABLE, ['id' => $id]);
        return $record ? new self($record) : null;
    }

    /**
     * Write down a new run. Its trial still has to be worked out.
     *
     * @param string $action MOVE, COPY or BACK.
     * @param string $sourceformat The format to leave, to copy, or to go back to.
     * @param string|null $targetformat The format to move to.
     * @param array $courses Course id => id of the copy to go back with, or null.
     * @param int $userid Who asked for it.
     * @return self
     */
    public static function create(
        string $action,
        string $sourceformat,
        ?string $targetformat,
        array $courses,
        int $userid
    ): self {
        global $DB;

        if (!$courses) {
            throw new \moodle_exception('nothingticked', 'tool_hndformatmove');
        }
        if (count($courses) > self::MAXCOURSES) {
            throw new \moodle_exception('toomany', 'tool_hndformatmove', '', words::number(self::MAXCOURSES));
        }
        $transaction = $DB->start_delegated_transaction();
        $id = $DB->insert_record(self::TABLE, (object) [
            'action' => $action,
            'sourceformat' => $sourceformat,
            'targetformat' => $targetformat,
            'settings' => json_encode([]),
            'status' => self::PREPARING,
            'userid' => $userid,
            'timecreated' => time(),
            'timeactive' => time(),
        ]);
        foreach (array_chunk($courses, 500, true) as $chunk) {
            $DB->insert_records(self::COURSES, array_map(static fn($courseid, $copyid) => [
                'runid' => $id,
                'courseid' => $courseid,
                'copyid' => $copyid,
                'status' => 'new',
            ], array_keys($chunk), $chunk));
        }
        $transaction->allow_commit();
        return self::get($id);
    }

    /**
     * Do something that depends on the state of a run, while nobody else can change one.
     *
     * @param callable $do What to do.
     * @return mixed What it gives back.
     */
    private static function alone(callable $do): mixed {
        $lock = \core\lock\lock_config::get_lock_factory('tool_hndformatmove')->get_lock('state', 10, 10 * MINSECS);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            return $do();
        } finally {
            $lock->release();
        }
    }

    /**
     * Read the record again.
     *
     * @return bool Whether the run is still there.
     */
    public function refresh(): bool {
        global $DB;

        $record = $DB->get_record(self::TABLE, ['id' => $this->record->id]);
        if ($record) {
            $this->record = $record;
        }
        return (bool) $record;
    }

    /**
     * Change the state, if the run is still in the state that it must be in.
     *
     * @param array $from The states that it may be in.
     * @param string $to The new state.
     * @param array $fields Other fields to change.
     * @return bool Whether it was changed.
     */
    private function change(array $from, string $to, array $fields = []): bool {
        global $DB;

        if (!$this->refresh() || !in_array($this->record->status, $from, true)) {
            return false;
        }
        $DB->update_record(self::TABLE, (object) (['id' => $this->record->id, 'status' => $to, 'timeactive' => time()] + $fields));
        return $this->refresh();
    }

    /**
     * Note that the trial is worked out.
     *
     * @return bool Whether the run was still waiting for it.
     */
    public function set_ready(): bool {
        return self::alone(fn() => $this->change([self::PREPARING], self::READY));
    }

    /**
     * Give up a trial that could not be worked out, so that other work can go on.
     *
     * @return bool Whether the run was still waiting for its trial.
     */
    public function give_up(): bool {
        return self::alone(function () {
            global $DB;

            $fields = ['timefinished' => time(), 'reason' => 'trialfailed'];
            if (!$this->change([self::PREPARING], self::FINISHED, $fields)) {
                return false;
            }
            $DB->set_field_select(
                self::COURSES,
                'status',
                'left',
                "runid = :runid AND status IN ('new', 'ready', 'ask')",
                ['runid' => $this->record->id]
            );
            return true;
        });
    }

    /**
     * Start the work. Courses that need a decision and did not get one are left as they are.
     *
     * @param array $settings What was chosen.
     * @param int $userid Who starts it. The work is done as this person, and not as the one who made the trial.
     * @return bool Whether this call started it.
     */
    public function start(array $settings, int $userid): bool {
        return self::alone(function () use ($settings, $userid) {
            global $DB;

            if (!$this->refresh() || $this->record->status !== self::READY) {
                return false;
            }
            $runid = $this->record->id;
            foreach (array_chunk($this->find_in_other_runs(), 500) as $courseids) {
                [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
                $DB->set_field_select(
                    self::COURSES,
                    'reason',
                    'inanotherrun',
                    "runid = :runid AND courseid $insql",
                    $params + ['runid' => $runid]
                );
                $DB->set_field_select(
                    self::COURSES,
                    'status',
                    'held',
                    "runid = :runid AND courseid $insql",
                    $params + ['runid' => $runid]
                );
            }
            if (!$DB->record_exists(self::COURSES, ['runid' => $runid, 'status' => 'ready'])) {
                return false;
            }
            $DB->set_field(self::COURSES, 'status', 'waiting', ['runid' => $runid, 'status' => 'ready']);
            $DB->set_field(self::COURSES, 'status', 'left', ['runid' => $runid, 'status' => 'ask']);
            return $this->change([self::READY], self::RUNNING, [
                'timestarted' => time(),
                'settings' => json_encode($settings),
                'userid' => $userid,
            ]);
        });
    }

    /**
     * Say yes to courses that need a decision.
     *
     * @param array|null $courseids Which ones, or null for all of them.
     */
    public function include_courses(?array $courseids = null): void {
        self::alone(function () use ($courseids) {
            global $DB;

            if (!$this->refresh() || $this->record->status !== self::READY || $courseids === []) {
                return;
            }
            $where = 'runid = :runid AND status = :ask';
            $params = ['runid' => $this->record->id, 'ask' => 'ask'];
            if ($courseids !== null) {
                [$insql, $inparams] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
                $where .= " AND courseid $insql";
                $params += $inparams;
            }
            $DB->set_field_select(self::COURSES, 'status', 'ready', $where, $params);
        });
    }

    /**
     * Stop before the next course.
     *
     * @param string|null $reason Key of a reason when the tool stops by itself.
     * @return bool Whether it was running.
     */
    public function stop(?string $reason = null): bool {
        return self::alone(fn() => $this->change([self::RUNNING], self::STOPPED, ['reason' => $reason]));
    }

    /**
     * Go on after a stop.
     *
     * @param int $userid Who goes on with it. The work is done as this person from now on.
     * @return bool Whether it was stopped.
     */
    public function carry_on(int $userid): bool {
        return self::alone(
            fn() => $this->change([self::STOPPED], self::RUNNING, ['reason' => null, 'userid' => $userid])
        );
    }

    /**
     * End a stopped run. Courses that were not reached are left as they are.
     *
     * @return bool Whether it was stopped.
     */
    public function end(): bool {
        return self::alone(function () {
            global $DB;

            if (!$this->change([self::STOPPED], self::FINISHED, ['timefinished' => time()])) {
                return false;
            }
            $waiting = 'runid = :runid AND status = :waiting';
            $params = ['runid' => $this->record->id, 'waiting' => 'waiting'];
            // The work on these was cut off, so nobody can say that they are as they were.
            $DB->set_field_select(self::COURSES, 'reason', 'cutoff', "$waiting AND attempts > 0", $params);
            $DB->set_field_select(self::COURSES, 'status', 'failed', "$waiting AND attempts > 0", $params);
            $DB->set_field_select(self::COURSES, 'status', 'left', $waiting, $params);
            return true;
        });
    }

    /**
     * Delete a trial that was not started.
     *
     * @return bool Whether it was a trial.
     */
    public function discard(): bool {
        return self::alone(function () {
            global $DB;

            if (!$this->refresh() || !in_array($this->record->status, [self::PREPARING, self::READY], true)) {
                return false;
            }
            $DB->delete_records(self::COURSES, ['runid' => $this->record->id]);
            $DB->delete_records(self::TABLE, ['id' => $this->record->id]);
            return true;
        });
    }

    /**
     * Finish the run when no course is left to do.
     */
    public function finish_when_done(): void {
        self::alone(function () {
            global $DB;

            $open = $DB->record_exists_select(
                self::COURSES,
                "runid = :runid AND status IN ('waiting', 'running')",
                ['runid' => $this->record->id]
            );
            if (!$open) {
                $this->change([self::RUNNING, self::STOPPED], self::FINISHED, ['timefinished' => time()]);
            }
        });
    }

    /**
     * Take the next course of the runs that are going on. Going back comes first, because somebody is waiting for it.
     *
     * @return \stdClass|null The record of the course in its run.
     */
    public static function claim(): ?\stdClass {
        return self::alone(function () {
            global $DB;

            $rows = $DB->get_records_sql(
                "SELECT rc.*
                   FROM {tool_hndformatmove_course} rc
                   JOIN {tool_hndformatmove_run} r ON r.id = rc.runid
                  WHERE r.status = :running AND rc.status = :waiting
               ORDER BY CASE WHEN r.action = :back THEN 0 ELSE 1 END, r.id, rc.id",
                ['running' => self::RUNNING, 'waiting' => 'waiting', 'back' => self::BACK],
                0,
                1
            );
            if (!$rows) {
                return null;
            }
            $row = reset($rows);
            $row->status = 'running';
            $row->attempts++;
            $row->timestarted = time();
            $DB->update_record(self::COURSES, $row);
            $DB->set_field(self::TABLE, 'timeactive', time(), ['id' => $row->runid]);
            return $row;
        });
    }

    /**
     * Whether any run has work for the background.
     *
     * @return bool
     */
    public static function is_work_waiting(): bool {
        global $DB;

        return $DB->record_exists_sql(
            "SELECT 1
               FROM {tool_hndformatmove_run} r
              WHERE r.status = :preparing
                    OR EXISTS (SELECT 1
                                 FROM {tool_hndformatmove_course} rc
                                WHERE rc.runid = r.id
                                      AND (rc.status = :running OR (rc.status = :waiting AND r.status = :going)))",
            ['preparing' => self::PREPARING, 'running' => 'running', 'waiting' => 'waiting', 'going' => self::RUNNING]
        );
    }

    /**
     * Find courses of this run that another run is working on or has stopped at.
     *
     * @return array Course ids.
     */
    public function find_in_other_runs(): array {
        global $DB;

        return $DB->get_fieldset_sql(
            "SELECT DISTINCT mine.courseid
               FROM {tool_hndformatmove_course} mine
               JOIN {tool_hndformatmove_course} other ON other.courseid = mine.courseid AND other.runid <> mine.runid
               JOIN {tool_hndformatmove_run} r ON r.id = other.runid
              WHERE mine.runid = :runid AND r.status IN (:running, :stopped) AND other.status IN ('waiting', 'running')",
            ['runid' => $this->record->id, 'running' => self::RUNNING, 'stopped' => self::STOPPED]
        );
    }

    /**
     * Find the courses that this run moved and that can go back. Those in their old format again are left out.
     *
     * @return array Course id => id of the copy.
     */
    public function find_moved(): array {
        return $this->find_courses(
            "(rc.status = 'done' OR rc.reason IN ('failedafter', 'cutoff')) AND c.format <> r.sourceformat"
        );
    }

    /**
     * Find the failed courses that can be tried again.
     *
     * @return array Course id => id of the copy.
     */
    public function find_failed(): array {
        if ($this->record->action === self::BACK) {
            // Also those that are in the old format already. The later steps can still be done.
            return $this->find_courses("rc.status = 'failed'");
        }
        // A course that did change format is not moved again. It can go back.
        return $this->find_courses("rc.status = 'failed' AND c.format = r.sourceformat");
    }

    /**
     * Find courses of this run. Deleted ones are left out.
     *
     * @param string $where A condition for courses "c", their records "rc" and the run "r". It must not hold anything that
     *                      people typed.
     * @return array Course id => id of the copy.
     */
    private function find_courses(string $where): array {
        global $DB;

        return $DB->get_records_sql_menu(
            "SELECT rc.courseid, rc.copyid
               FROM {tool_hndformatmove_course} rc
               JOIN {tool_hndformatmove_run} r ON r.id = rc.runid
               JOIN {course} c ON c.id = rc.courseid
              WHERE rc.runid = :runid AND ($where)
           ORDER BY rc.id",
            ['runid' => $this->record->id]
        );
    }

    /**
     * What was chosen when the run was started.
     *
     * @return array
     */
    public function get_settings(): array {
        return (array) json_decode((string) $this->record->settings, true);
    }

    /**
     * The format that courses leave, are copied from, or go back to.
     *
     * @return source|null
     */
    public function get_source(): ?source {
        return formats::instance()->get_readable($this->record->sourceformat);
    }

    /**
     * The format that courses move to.
     *
     * @return target|null Null for other kinds of run.
     */
    public function get_target(): ?target {
        return formats::instance()->get_target((string) $this->record->targetformat);
    }

    /**
     * Count the courses in each state.
     *
     * @return array State => number.
     */
    public function count_states(): array {
        global $DB;

        return array_map('intval', $DB->get_records_sql_menu(
            "SELECT status, COUNT(1) FROM {tool_hndformatmove_course} WHERE runid = :runid GROUP BY status",
            ['runid' => $this->record->id]
        ));
    }
}
