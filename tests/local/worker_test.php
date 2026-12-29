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

use tool_hndformatmove\held_lock_factory;
use tool_hndformatmove\move_testcase;
use tool_hndformatmove\task\keep_going;
use tool_hndformatmove\task\work;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../move_testcase.php');

#[\PHPUnit\Framework\Attributes\CoversClass(worker::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(work::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(keep_going::class)]
/**
 * Tests of the work in the background.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\local\worker
 * @covers \tool_hndformatmove\task\work
 * @covers \tool_hndformatmove\task\keep_going
 */
final class worker_test extends move_testcase {
    /** @var string The class of the background task, as it is stored. */
    private const TASK = '\tool_hndformatmove\task\work';

    /**
     * Start a move without doing any work.
     *
     * @param int $number How many courses.
     * @return array The run and the ids of its courses.
     */
    private function start_move(int $number = 1): array {
        $courseids = array_map(fn() => (int) $this->generator->create_tiles_course()->id, range(1, $number));
        $run = (new controller())->try_courses(run::MOVE, $courseids);
        (new controller())->start($run->record->id, [], false);
        $run->refresh();
        return [$run, $courseids];
    }

    /**
     * Let every course of a list fail in the mover.
     *
     * @param int ...$courseids Which courses.
     * @return mover
     */
    private function make_failing_mover(int ...$courseids): mover {
        return new class ($courseids) extends mover {
            /**
             * Set the courses.
             *
             * @param array $courseids The courses that fail.
             */
            public function __construct(
                /** @var array The courses that fail. */
                private array $courseids,
            ) {
                parent::__construct();
            }

            #[\Override]
            public function process(\stdClass $row, run $run): array {
                if (in_array($row->courseid, $this->courseids)) {
                    throw new \coding_exception('SELECT password FROM somewhere');
                }
                return parent::process($row, $run);
            }
        };
    }

    /**
     * Work with another mover or another limit.
     *
     * @param worker $worker The worker.
     * @return string What it wrote for the log.
     */
    private function work_with(worker $worker): string {
        ob_start();
        try {
            $worker->run();
        } finally {
            $log = ob_get_clean();
        }
        $this->setAdminUser();
        return $log;
    }

    /**
     * Make a course look as if a worker died with it in hand.
     *
     * @param run $run The run.
     * @param int $courseid Which course.
     * @param int $attempts How many times it was begun.
     */
    private function cut_off(run $run, int $courseid, int $attempts = 1): void {
        global $DB;

        $where = ['runid' => $run->record->id, 'courseid' => $courseid];
        $DB->set_field(run::COURSES, 'status', 'running', $where);
        $DB->set_field(run::COURSES, 'attempts', $attempts, $where);
    }

    /**
     * One course that fails does not stop the others, and no message of the error is kept.
     */
    public function test_a_failure_does_not_stop_the_rest(): void {
        [$run, [$bad, $good]] = $this->start_move(2);
        $log = $this->work_with(new worker(60, $this->make_failing_mover($bad)));
        $this->assert_outcome('failed', 'failedbefore', $run, $bad);
        $this->assert_outcome('done', null, $run, $good);
        $run->refresh();
        $this->assertSame(run::FINISHED, $run->record->status);
        $this->assertStringContainsString('coding_exception', $this->get_row($run, $bad)->errortype);
        $this->assertStringNotContainsString('password', $log . json_encode($this->get_row($run, $bad)));
    }

    /**
     * When the time is over, the next task goes on, although the row of the present one is still in the table.
     */
    public function test_queues_the_next_task_while_the_old_one_is_there(): void {
        global $DB;

        [$run, $courseids] = $this->start_move(2);
        $taskid = $DB->get_field('task_adhoc', 'id', ['classname' => self::TASK], MUST_EXIST);
        $DB->set_field('task_adhoc', 'timestarted', time(), ['id' => $taskid]);
        // Without any time, only the queue is looked after.
        ob_start();
        (new worker(0))->run($taskid);
        ob_end_clean();

        $this->assertSame(2, $DB->count_records('task_adhoc', ['classname' => self::TASK]));
        $this->work();
        $this->assert_outcome('done', null, $run, $courseids[1]);
    }

    /**
     * With little memory left, each task still does one course and leaves the rest to the next.
     */
    public function test_little_memory_does_not_stop_the_work(): void {
        global $DB;

        [$run, $courseids] = $this->start_move(2);
        $DB->delete_records('task_adhoc', ['classname' => self::TASK]);
        $worker = new class (60) extends worker {
            #[\Override]
            protected function is_memory_low(): bool {
                return true;
            }
        };
        $this->work_with($worker);
        $this->assert_outcome('done', null, $run, $courseids[0]);
        $this->assert_outcome('waiting', null, $run, $courseids[1]);
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => self::TASK]));
        $this->work_with($worker);
        $this->assert_outcome('done', null, $run, $courseids[1]);
    }

    /**
     * Asking twice gives one task.
     */
    public function test_one_task_is_enough(): void {
        global $DB;

        $this->start_move();
        worker::queue();
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => self::TASK]));
    }

    /**
     * A task that died with its worker, or that has no attempts left, will not do the work. Another one is queued.
     */
    public function test_revives_work_behind_a_dead_task(): void {
        global $DB;

        [$run, $courseids] = $this->start_move();
        $dead = [
            ['timestarted' => time() - 2 * HOURSECS],
            ['timestarted' => null, 'attemptsavailable' => 0],
            ['timestarted' => null, 'attemptsavailable' => 5, 'nextruntime' => time() + DAYSECS],
        ];
        foreach ($dead as $fields) {
            $DB->delete_records('task_adhoc', ['classname' => self::TASK]);
            worker::queue();
            $taskid = $DB->get_field('task_adhoc', 'id', ['classname' => self::TASK], MUST_EXIST);
            $DB->update_record('task_adhoc', (object) (['id' => $taskid] + $fields));
            (new keep_going())->execute();
            $this->assertSame(2, $DB->count_records('task_adhoc', ['classname' => self::TASK]), json_encode($fields));
        }
        $this->work();
        $this->assert_outcome('done', null, $run, $courseids[0]);
    }

    /**
     * While another worker has the lock, nothing is begun and nothing is queued.
     */
    public function test_only_one_worker_at_a_time(): void {
        global $CFG, $DB;

        [$run, $courseids] = $this->start_move();
        $this->cut_off($run, $courseids[0]);
        $DB->delete_records('task_adhoc', ['classname' => self::TASK]);
        require_once(__DIR__ . '/../fixtures/held_lock_factory.php');
        $CFG->lock_factory = '\\' . held_lock_factory::class;
        held_lock_factory::$held = ['work'];

        worker::revive();
        $this->assertStringContainsString('Another worker is running', $this->work());
        $this->assertSame('running', $this->get_row($run, $courseids[0])->status);
        $this->assertSame(0, $DB->count_records('task_adhoc', ['classname' => self::TASK]));

        held_lock_factory::$held = [];
        worker::revive();
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => self::TASK]));
        $this->work();
        $this->assert_outcome('done', null, $run, $courseids[0]);
    }

    /**
     * Nothing is queued when there is nothing to do.
     */
    public function test_no_task_without_work(): void {
        global $DB;

        $this->generator->create_run(['courseids' => [$this->generator->create_tiles_course()->id]]);
        (new keep_going())->execute();
        $this->assertSame(0, $DB->count_records('task_adhoc', ['classname' => self::TASK]));
    }

    /**
     * Trials that nobody started are deleted after a month. Started runs are kept.
     */
    public function test_old_trials_are_deleted(): void {
        global $DB;

        $courseids = [$this->generator->create_tiles_course()->id];
        $old = $this->generator->create_run(['courseids' => $courseids]);
        $stuck = $this->generator->create_run(['courseids' => $courseids, 'status' => run::PREPARING, 'state' => 'new']);
        $new = $this->generator->create_run(['courseids' => $courseids]);
        $done = $this->generator->create_run(['courseids' => $courseids, 'status' => run::FINISHED, 'state' => 'done']);
        foreach ([[$old, 31], [$stuck, 31], [$new, 29], [$done, 400]] as [$run, $days]) {
            $DB->set_field(run::TABLE, 'timecreated', time() - $days * DAYSECS, ['id' => $run->record->id]);
        }
        (new keep_going())->execute();
        $this->assertNull(run::get($old->record->id));
        $this->assertNull(run::get($stuck->record->id));
        $this->assertNotNull(run::get($new->record->id));
        $this->assertNotNull(run::get($done->record->id));
    }

    /**
     * A course that was cut off before anything changed is simply done again.
     */
    public function test_cut_off_before_the_change(): void {
        [$run, $courseids] = $this->start_move();
        $this->cut_off($run, $courseids[0]);
        $this->work();
        $this->assert_outcome('done', null, $run, $courseids[0]);
    }

    /**
     * A course that was cut off after its format changed is finished, with the first copy.
     */
    public function test_cut_off_after_the_change(): void {
        global $DB;

        [$run, $courseids] = $this->start_move();
        $this->generator->create_icon(['courseid' => $courseids[0], 'section' => 1]);
        $this->work_with(new worker(60, $this->make_mover_that_dies_after_the_change()));
        $copyid = $this->get_row($run, $courseids[0])->copyid;
        $this->assertSame('topics', $this->get_format($courseids[0]));
        $DB->set_field(copy::TABLE, 'timemoved', 0, ['id' => $copyid]);
        $DB->set_field(run::TABLE, 'status', run::RUNNING, ['id' => $run->record->id]);
        $this->cut_off($run, $courseids[0]);

        $this->work();
        $this->assert_outcome('done', null, $run, $courseids[0]);
        $this->assertSame($copyid, $this->get_row($run, $courseids[0])->copyid);
        $this->assertTrue(copy::get($copyid)->is_moved());

        $this->assert_outcome('done', null, $this->go_back($run), $courseids[0]);
        $this->assertCount(1, $this->get_items($courseids[0]));
    }

    /**
     * What somebody changed while the work was cut off is noticed.
     */
    public function test_a_change_while_cut_off_is_noticed(): void {
        global $DB;

        [$run, $courseids] = $this->start_move();
        $this->work_with(new worker(60, $this->make_mover_that_dies_after_the_change()));
        $DB->set_field(run::TABLE, 'status', run::RUNNING, ['id' => $run->record->id]);
        $this->cut_off($run, $courseids[0]);
        $DB->set_field('course_sections', 'name', 'Changed', ['course' => $courseids[0], 'section' => 1]);

        $this->work();
        $this->assert_outcome('done', 'changedwhilemoving', $run, $courseids[0]);
    }

    /**
     * Before the second try the course is checked again. When something holds it, the tool leaves it as it is and says so.
     */
    public function test_a_second_try_checks_the_course_again(): void {
        global $DB;

        [$run, [$backup, $forbidden, $free]] = $this->start_move(3);
        $this->work_with(new worker(60, $this->make_mover_that_dies_after_the_change()));
        [$person, $roleid] = $this->create_person(controller::CAPABILITY, 'moodle/course:update');
        $DB->set_field(run::TABLE, 'userid', $person->id, ['id' => $run->record->id]);
        $this->generator->create_backup_row(['itemid' => $backup]);
        assign_capability('moodle/course:update', CAP_PROHIBIT, $roleid, \context_course::instance($forbidden)->id);
        foreach ([$backup, $forbidden, $free] as $courseid) {
            $this->assertSame('topics', $this->get_format($courseid));
            $DB->set_field(copy::TABLE, 'timemoved', 0, ['courseid' => $courseid]);
            // The first try did not get as far as the layout.
            $where = ['courseid' => $courseid, 'format' => 'topics', 'name' => 'coursedisplay'];
            $DB->delete_records('course_format_options', $where);
            $this->cut_off($run, $courseid);
        }
        $DB->set_field(run::TABLE, 'status', run::RUNNING, ['id' => $run->record->id]);

        $this->work();
        $this->assert_outcome('failed', 'cutoff', $run, $backup);
        $this->assert_outcome('failed', 'cutoff', $run, $forbidden);
        $this->assert_outcome('done', null, $run, $free);
        $this->assertArrayNotHasKey('coursedisplay', $this->get_options($backup, 'topics'));
        $this->assertArrayNotHasKey('coursedisplay', $this->get_options($forbidden, 'topics'));
        $this->assertArrayHasKey('coursedisplay', $this->get_options($free, 'topics'));

        // All three can go back.
        $run->refresh();
        $moved = array_keys($run->find_moved());
        sort($moved);
        $this->assertEquals([$backup, $forbidden, $free], $moved);
        $this->assertTrue(copy::get($this->get_row($run, $backup)->copyid)->is_moved());
    }

    /**
     * Make a mover that changes the format and then fails, as if the last steps never ran.
     *
     * @return mover
     */
    private function make_mover_that_dies_after_the_change(): mover {
        return new class () extends mover {
            #[\Override]
            public function process(\stdClass $row, run $run): array {
                parent::process($row, $run);
                throw new \coding_exception('Dies here');
            }
        };
    }

    /**
     * When somebody gave the course another format in the meantime, the tool does not touch it.
     */
    public function test_cut_off_and_then_changed_by_somebody(): void {
        global $DB;

        [$run, $courseids] = $this->start_move();
        $this->cut_off($run, $courseids[0]);
        $DB->set_field('course', 'format', 'weeks', ['id' => $courseids[0]]);
        $this->work();
        $this->assert_outcome('skipped', 'wrongformat', $run, $courseids[0]);
        $this->assertSame('weeks', $this->get_format($courseids[0]));
    }

    /**
     * A course that stops the worker again and again is given up, and can go back if its format changed.
     */
    public function test_a_course_is_given_up_in_the_end(): void {
        global $DB;

        [$run, [$same, $changed]] = $this->start_move(2);
        $copy = (new copier())->take($changed, $this->tiles);
        $copy->save(['movedto' => 'topics']);
        $DB->set_field(run::COURSES, 'copyid', $copy->record->id, ['runid' => $run->record->id, 'courseid' => $changed]);
        $DB->set_field('course', 'format', 'topics', ['id' => $changed]);
        $this->cut_off($run, $same, run::MAXATTEMPTS);
        $this->cut_off($run, $changed, run::MAXATTEMPTS);

        $this->work();
        $this->assert_outcome('failed', 'cutoff', $run, $same);
        $this->assert_outcome('failed', 'cutoff', $run, $changed);
        $this->assertSame('tiles', $this->get_format($same));
        $this->assertTrue(copy::get($copy->record->id)->is_moved());
        $run->refresh();
        $this->assertSame(run::FINISHED, $run->record->status);
    }

    /**
     * Going back that was cut off after the format changed is finished without another question.
     */
    public function test_a_return_that_was_cut_off_is_finished(): void {
        $course = $this->generator->create_tiles_course(['options' => ['basecolour' => '#00aa11']]);
        $trial = (new controller())->try_back($this->move($course->id)->record->id);
        (new controller())->start($trial->record->id, [], false);
        update_course((object) ['id' => $course->id, 'format' => 'tiles']);
        $this->cut_off($trial, $course->id);

        $this->work();
        $this->assert_outcome('done', null, $trial, $course->id);
        $this->assertSame('#00aa11', $this->get_options($course->id, 'tiles')['basecolour']);
    }

    /**
     * Start to put saved settings into a course that is in Tiles already, and cut that off before anything is done.
     *
     * @return array The run and the course.
     */
    private function cut_off_in_the_old_format(): array {
        $course = $this->generator->create_tiles_course(['options' => ['basecolour' => '#00aa11']]);
        $this->move($course->id);
        $copy = copy::get_newest($course->id, 'tiles');
        update_course((object) ['id' => $course->id, 'format' => 'tiles', 'basecolour' => '#D13C3C']);
        $run = (new controller())->try_copy_back($copy->record->id);
        (new controller())->start($run->record->id, [(int) $course->id], false);
        $this->cut_off($run, $course->id);
        return [$run, $course];
    }

    /**
     * The present settings of a course that was in Tiles already are kept as a copy, also on the second try.
     */
    public function test_present_settings_are_kept_on_the_second_try(): void {
        [$run, $course] = $this->cut_off_in_the_old_format();
        $this->work();
        $this->assert_outcome('done', null, $run, $course->id);
        $this->assertSame('#00aa11', $this->get_options($course->id, 'tiles')['basecolour']);
        $kept = array_column(copy::get_newest($course->id, 'tiles')->get_values(), 'value', 'name');
        $this->assertSame('#D13C3C', $kept['basecolour']);
    }

    /**
     * Such a course is also compared with the trial on the second try.
     */
    public function test_a_change_before_the_second_try_is_noticed(): void {
        global $DB;

        [$run, $course] = $this->cut_off_in_the_old_format();
        $DB->set_field('course_sections', 'name', 'Changed', ['course' => $course->id, 'section' => 1]);
        $this->work();
        $this->assert_outcome('skipped', 'changedaftertrial', $run, $course->id);
        $this->assertSame('#D13C3C', $this->get_options($course->id, 'tiles')['basecolour']);
    }

    /**
     * Somebody is waiting for a course to come back, so that goes before moves that were started earlier.
     */
    public function test_going_back_comes_first(): void {
        $course = $this->generator->create_tiles_course();
        $trial = (new controller())->try_back($this->move($course->id)->record->id);
        $this->start_move();
        (new controller())->start($trial->record->id, [], false);
        $this->assertEquals($course->id, run::claim()->courseid);
    }

    /**
     * A stop counts before the next course, and carrying on finishes the rest.
     */
    public function test_stop_and_carry_on(): void {
        [$run, $courseids] = $this->start_move(2);
        (new controller())->stop($run->record->id);
        $this->work();
        $this->assertSame('waiting', $this->get_row($run, $courseids[0])->status);

        (new controller())->carry_on($run->record->id);
        $this->work();
        $this->assert_outcome('done', null, $run, $courseids[0]);
        $this->assert_outcome('done', null, $run, $courseids[1]);
    }

    /**
     * The work is done as the person who started it. When that person is suspended, the run stops until another goes on.
     */
    public function test_the_person_of_the_run_must_still_be_active(): void {
        global $DB;

        [$run, $courseids] = $this->start_move();
        $user = $this->getDataGenerator()->create_user(['suspended' => 1]);
        $DB->set_field(run::TABLE, 'userid', $user->id, ['id' => $run->record->id]);
        $this->work();
        $run->refresh();
        $this->assertSame([run::STOPPED, 'usergone'], [$run->record->status, $run->record->reason]);
        $row = $this->get_row($run, $courseids[0]);
        $this->assertSame(['waiting', 0], [$row->status, (int) $row->attempts]);

        (new controller())->carry_on($run->record->id);
        $this->work();
        $this->assert_outcome('done', null, $run, $courseids[0]);
    }

    /**
     * When that person loses the permission between two courses, the second one is not touched.
     */
    public function test_rights_that_go_during_a_run_stop_it(): void {
        [$user, $roleid] = $this->create_person('tool/hndformatmove:move', 'moodle/course:update');
        $courseids = array_map(fn() => (int) $this->generator->create_tiles_course()->id, range(1, 2));
        $run = (new controller())->try_courses(run::MOVE, $courseids);
        $this->setUser($user);
        (new controller())->start($run->record->id, [], false);

        $this->work_with(new worker(60, new class ($roleid, $user->id) extends mover {
            /**
             * Set who loses what.
             *
             * @param int $roleid The role.
             * @param int $userid The person.
             */
            public function __construct(
                /** @var int The role. */
                private int $roleid,
                /** @var int The person. */
                private int $userid,
            ) {
                parent::__construct();
            }

            #[\Override]
            public function process(\stdClass $row, run $run): array {
                $result = parent::process($row, $run);
                role_unassign($this->roleid, $this->userid, \context_system::instance()->id);
                return $result;
            }
        }));
        $run->refresh();
        $this->assertSame([run::STOPPED, 'rightsgone'], [$run->record->status, $run->record->reason]);
        $this->assert_outcome('done', null, $run, $courseids[0]);
        $row = $this->get_row($run, $courseids[1]);
        $this->assertSame(['waiting', 0], [$row->status, (int) $row->attempts]);
        $this->assertSame('tiles', $this->get_format($courseids[1]));

        (new controller())->carry_on($run->record->id);
        $this->work();
        $this->assert_outcome('done', null, $run, $courseids[1]);
    }

    /**
     * A trial that cannot be worked out is given up, and the other work goes on.
     */
    public function test_a_trial_that_fails_does_not_stop_the_rest(): void {
        [$run, $courseids] = $this->start_move();
        $course = $this->generator->create_tiles_course();
        $trial = run::create(run::COPY, 'tiles', null, [$course->id => null], get_admin()->id);
        $this->tiles->countfails = true;

        $log = $this->work();
        $this->assert_outcome('done', null, $run, $courseids[0]);
        $trial->refresh();
        $this->assertSame([run::FINISHED, 'trialfailed'], [$trial->record->status, $trial->record->reason]);
        $this->assert_outcome('left', null, $trial, $course->id);
        $this->assertStringContainsString('coding_exception', $log);
        $this->assertStringNotContainsString('secret', $log);
        $this->assertFalse(run::is_work_waiting());
    }

    /**
     * A long trial is worked out by the same worker.
     */
    public function test_works_out_a_trial(): void {
        $course = $this->generator->create_tiles_course();
        $run = run::create(run::MOVE, 'tiles', 'topics', [$course->id => null], get_admin()->id);
        $this->assertTrue(run::is_work_waiting());
        $this->work();
        $run->refresh();
        $this->assertSame(run::READY, $run->record->status);
        $this->assert_outcome('ready', null, $run, $course->id);
        $this->assertFalse(run::is_work_waiting());
    }

    /**
     * The tasks have names, and the background task does the work.
     */
    public function test_the_tasks(): void {
        [$run, $courseids] = $this->start_move();
        $this->assertNotEmpty((new keep_going())->get_name());
        $this->assertNotEmpty((new work())->get_name());
        ob_start();
        $this->runAdhocTasks(work::class);
        ob_end_clean();
        $this->setAdminUser();
        $this->assert_outcome('done', null, $run, $courseids[0]);
    }
}
