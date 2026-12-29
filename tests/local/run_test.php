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

use tool_hndformatmove\move_testcase;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../move_testcase.php');

#[\PHPUnit\Framework\Attributes\CoversClass(run::class)]
/**
 * Tests of the states of a run.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\local\run
 */
final class run_test extends move_testcase {
    /**
     * Create a run in some state, with one course that waits.
     *
     * @param string $status The state.
     * @return run
     */
    private function create(string $status): run {
        $course = $this->generator->create_tiles_course();
        $state = in_array($status, [run::RUNNING, run::STOPPED]) ? 'waiting' : 'ready';
        return $this->generator->create_run(['courseids' => [$course->id], 'status' => $status, 'state' => $state]);
    }

    /**
     * Each action works in the states where it makes sense, and does nothing in the others.
     */
    public function test_every_change_of_state(): void {
        $allowed = [
            'start' => [[run::READY], run::RUNNING],
            'stop' => [[run::RUNNING], run::STOPPED],
            'carry_on' => [[run::STOPPED], run::RUNNING],
            'end' => [[run::STOPPED], run::FINISHED],
            'set_ready' => [[run::PREPARING], run::READY],
            'give_up' => [[run::PREPARING], run::FINISHED],
            'discard' => [[run::PREPARING, run::READY], null],
        ];
        $arguments = ['start' => [[], (int) get_admin()->id], 'carry_on' => [(int) get_admin()->id]];
        foreach ($allowed as $action => [$from, $to]) {
            foreach ([run::PREPARING, run::READY, run::RUNNING, run::STOPPED, run::FINISHED] as $status) {
                $run = $this->create($status);
                $works = in_array($status, $from, true);
                $this->assertSame($works, $run->$action(...($arguments[$action] ?? [])), "$action when $status");
                $this->assertSame($works ? $to : $status, run::get($run->record->id)?->record->status, "$action when $status");
            }
        }
    }

    /**
     * When two people press the button, the run starts once, with the choice and the name of the first.
     */
    public function test_starting_twice_starts_once(): void {
        $run = $this->create(run::READY);
        $second = run::get($run->record->id);
        [$first, $other] = [$this->getDataGenerator()->create_user(), $this->getDataGenerator()->create_user()];
        $this->assertTrue($run->start(['onepage' => true], $first->id));
        $this->assertFalse($second->start(['onepage' => false], $other->id));
        $started = run::get($run->record->id);
        $this->assertSame(['onepage' => true], $started->get_settings());
        $this->assertEquals($first->id, $started->record->userid);
    }

    /**
     * Held courses and courses without a decision do not start.
     */
    public function test_only_ready_courses_start(): void {
        global $DB;

        $courseids = array_map(fn() => (int) $this->generator->create_tiles_course()->id, range(1, 4));
        $run = $this->generator->create_run(['courseids' => $courseids]);
        $DB->set_field(run::COURSES, 'status', 'held', ['courseid' => $courseids[1]]);
        $DB->set_field(run::COURSES, 'status', 'ask', ['courseid' => $courseids[2]]);
        $DB->set_field(run::COURSES, 'status', 'ask', ['courseid' => $courseids[3]]);
        $run->include_courses([$courseids[1], $courseids[2]]);
        $run->start([], get_admin()->id);

        $states = array_map(fn($courseid) => $this->get_row($run, $courseid)->status, $courseids);
        $this->assertSame(['waiting', 'held', 'waiting', 'left'], $states);
        $this->assertSame(['held' => 1, 'left' => 1, 'waiting' => 2], array_replace(
            ['held' => 0, 'left' => 0, 'waiting' => 0],
            $run->count_states()
        ));
    }

    /**
     * A course that waits in one run cannot be started in another, until the first is ended.
     */
    public function test_a_course_is_in_one_run_at_a_time(): void {
        $first = $this->create(run::STOPPED);
        $courseid = (int) array_key_first((new planner())->get_courses([$this->get_only_course($first)]));
        $second = (new controller())->try_courses(run::MOVE, [$courseid]);
        $this->assert_outcome('held', 'inanotherrun', $second, $courseid);

        $first->end();
        $third = (new controller())->try_courses(run::MOVE, [$courseid]);
        $this->assert_outcome('ready', null, $third, $courseid);
    }

    /**
     * Two trials of the same course can be ready. Only the one that starts first gets the course.
     */
    public function test_the_first_of_two_trials_gets_the_course(): void {
        $course = $this->generator->create_tiles_course();
        $first = (new controller())->try_courses(run::MOVE, [$course->id]);
        $second = (new controller())->try_courses(run::MOVE, [$course->id]);
        $this->assertTrue($first->start([], get_admin()->id));
        $this->assertFalse($second->start([], get_admin()->id));
        $this->assert_outcome('held', 'inanotherrun', $second, $course->id);
    }

    /**
     * Get the course of a run with one course.
     *
     * @param run $run The run.
     * @return int
     */
    private function get_only_course(run $run): int {
        global $DB;

        return (int) $DB->get_field(run::COURSES, 'courseid', ['runid' => $run->record->id], MUST_EXIST);
    }

    /**
     * Ending a run says which courses were not reached, and which were cut off.
     */
    public function test_ending_a_run_sorts_the_rest(): void {
        global $DB;

        [$waiting, $cutoff] = array_map(fn() => (int) $this->generator->create_tiles_course()->id, range(1, 2));
        $run = $this->generator->create_run([
            'courseids' => [$waiting, $cutoff],
            'status' => run::STOPPED,
            'state' => 'waiting',
        ]);
        $DB->set_field(run::COURSES, 'attempts', 1, ['courseid' => $cutoff]);
        $this->assertTrue($run->end());
        $this->assert_outcome('left', null, $run, $waiting);
        $this->assert_outcome('failed', 'cutoff', $run, $cutoff);
    }

    /**
     * A run that was stopped during its last course is finished when that course is.
     */
    public function test_a_stopped_run_without_work_is_finished(): void {
        global $DB;

        $run = $this->create(run::STOPPED);
        $run->finish_when_done();
        $this->assertSame(run::STOPPED, run::get($run->record->id)->record->status);

        $DB->set_field(run::COURSES, 'status', 'done', ['runid' => $run->record->id]);
        $run->finish_when_done();
        $this->assertSame(run::FINISHED, run::get($run->record->id)->record->status);
    }

    /**
     * A run has at least one course, and not too many.
     */
    public function test_the_size_of_a_run(): void {
        $sizes = ['nothingticked' => [], 'toomany' => array_fill_keys(range(1, run::MAXCOURSES + 1), null)];
        foreach ($sizes as $error => $courses) {
            try {
                run::create(run::MOVE, 'tiles', 'topics', $courses, get_admin()->id);
                $this->fail("$error was accepted.");
            } catch (\moodle_exception $exception) {
                $this->assertSame($error, $exception->errorcode);
            }
        }
    }
}
