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

#[\PHPUnit\Framework\Attributes\CoversClass(controller::class)]
/**
 * Tests of what the buttons do, and for whom.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\local\controller
 */
final class controller_test extends move_testcase {
    /**
     * The courses of a run always have the same order. PostgreSQL has none of its own: a course can move when it is saved.
     */
    public function test_courses_have_a_fixed_order(): void {
        global $DB;

        $courseids = array_map(fn() => (int) $this->generator->create_tiles_course()->id, range(1, 3));
        // Saved in this order, the last one comes first in the table.
        foreach (array_reverse($courseids) as $courseid) {
            $DB->set_field('course', 'summary', 'Saved again', ['id' => $courseid]);
        }
        // An index gives them in order by chance. PostgreSQL has to read the table as it is.
        $scans = $DB->get_dbfamily() === 'postgres' ? ['enable_indexscan', 'enable_bitmapscan'] : [];
        foreach ($scans as $scan) {
            $DB->execute("SET $scan = off");
        }
        try {
            $run = (new controller())->try_courses(run::COPY, array_reverse($courseids));
        } finally {
            foreach ($scans as $scan) {
                $DB->execute("RESET $scan");
            }
        }
        $rows = $DB->get_records_menu(run::COURSES, ['runid' => $run->record->id], 'id', 'id, courseid');
        $this->assertEquals($courseids, array_values($rows));
    }

    /**
     * Without the permission every button is refused, also for somebody who may read the pages.
     */
    public function test_every_action_needs_the_permission(): void {
        $course = $this->generator->create_tiles_course();
        $run = $this->move($course->id);
        $runid = (int) $run->record->id;
        $copyid = (int) copy::get_newest($course->id, 'tiles')->record->id;

        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('tool/hndformatmove:view', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $user->id, \context_system::instance());
        $this->setUser($user);
        $controller = new controller();
        $calls = [
            'try_courses' => [run::MOVE, [$course->id]],
            'try_list' => [run::COPY, []],
            'try_back' => [$runid],
            'try_copy_back' => [$copyid],
            'try_again' => [$runid],
            'start' => [$runid, [], false],
            'include_courses' => [$runid, null],
            'stop' => [$runid],
            'carry_on' => [$runid],
            'end' => [$runid],
            'discard' => [$runid],
            'delete_copy' => [$copyid],
        ];
        $public = array_filter(
            (new \ReflectionClass(controller::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
            static fn($method) => !$method->isStatic()
        );
        $this->assertEqualsCanonicalizing(array_keys($calls), array_map(static fn($method) => $method->getName(), $public));
        foreach ($calls as $method => $arguments) {
            try {
                $controller->$method(...$arguments);
                $this->fail("$method was allowed.");
            } catch (\required_capability_exception $exception) {
                $this->assertSame('nopermissions', $exception->errorcode, $method);
            }
        }
        $this->assertNotNull(copy::get($copyid));
    }

    /**
     * Ticks on courses in other formats are passed over. With no course left there is no trial.
     */
    public function test_courses_in_other_formats_are_passed_over(): void {
        $tiles = $this->generator->create_tiles_course();
        $weeks = $this->getDataGenerator()->create_course(['format' => 'weeks']);
        $run = (new controller())->try_courses(run::COPY, [$weeks->id, $tiles->id]);
        $this->assertSame(1, array_sum($run->count_states()));

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('nothingticked', 'tool_hndformatmove'));
        (new controller())->try_courses(run::COPY, [$weeks->id]);
    }

    /**
     * A trial of the whole list has every course that the filters keep.
     */
    public function test_a_trial_of_the_whole_list(): void {
        foreach (['Fire', 'First aid', 'Other'] as $name) {
            $this->generator->create_tiles_course(['fullname' => $name]);
        }
        $run = (new controller())->try_list(run::MOVE, ['format' => 'tiles', 'name' => 'fir']);
        $this->assertSame(['ready' => 2], $run->count_states());
    }

    /**
     * Courses in other formats are no part of it when the list shows all formats.
     */
    public function test_a_trial_of_a_list_with_all_formats(): void {
        $this->getDataGenerator()->create_course(['format' => 'weeks']);
        $tiles = $this->generator->create_tiles_course();
        $run = (new controller())->try_list(run::COPY, ['format' => course_report::ALLFORMATS]);
        $this->assertSame(['ready' => 1], $run->count_states());
        $this->assert_outcome('ready', null, $run, $tiles->id);
    }

    /**
     * The rights and the name of the person who starts a run count, and not those of the person who made the trial.
     */
    public function test_a_run_belongs_to_the_person_who_starts_it(): void {
        $course = $this->generator->create_tiles_course();
        $trial = (new controller())->try_courses(run::MOVE, [$course->id]);
        $this->assert_outcome('ready', null, $trial, $course->id);

        [$user] = $this->create_person('tool/hndformatmove:view', 'tool/hndformatmove:move');
        $this->setUser($user);
        $run = $this->finish($trial);
        $this->assertEquals($user->id, $run->record->userid);
        $this->assert_outcome('skipped', 'nopermission', $run, $course->id);
        $this->assertSame('tiles', $this->get_format($course->id));
    }

    /**
     * Starting a trial in which nothing can be done says so.
     */
    public function test_starting_without_a_decision_says_so(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $run = $this->move($course->id);
        $DB->set_field('course_sections', 'name', 'New', ['course' => $course->id, 'section' => 1]);
        $trial = (new controller())->try_back($run->record->id);

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('nothingticked', 'tool_hndformatmove'));
        (new controller())->start($trial->record->id, [], false);
    }

    /**
     * Trying again takes only failed courses that are still in their old format.
     */
    public function test_trying_again_takes_the_failed_courses(): void {
        global $DB;

        $courseids = array_map(fn() => (int) $this->generator->create_tiles_course()->id, range(1, 3));
        $run = $this->generator->create_run(['courseids' => $courseids, 'status' => run::FINISHED, 'state' => 'failed']);
        $DB->set_field(run::COURSES, 'status', 'done', ['courseid' => $courseids[0]]);
        $DB->set_field('course', 'format', 'topics', ['id' => $courseids[1]]);

        $again = (new controller())->try_again($run->record->id);
        $this->assertSame(['ready' => 1], $again->count_states());
        $this->assert_outcome('ready', null, $again, $courseids[2]);
    }

    /**
     * Only courses that the run did move can go back with it.
     */
    public function test_going_back_takes_the_moved_courses(): void {
        $course = $this->generator->create_tiles_course();
        $other = $this->generator->create_tiles_course();
        $run = $this->move($course->id);
        $back = (new controller())->try_back($run->record->id, [(int) $course->id, (int) $other->id]);
        $this->assertSame(1, array_sum($back->count_states()));

        $this->expectException(\moodle_exception::class);
        (new controller())->try_back($back->record->id);
    }

    /**
     * A course that is in its old format again is not taken back a second time.
     */
    public function test_going_back_leaves_out_courses_that_are_back(): void {
        [$back, $moved] = [$this->generator->create_tiles_course(), $this->generator->create_tiles_course()];
        $run = $this->move($back->id, $moved->id);
        $this->finish((new controller())->try_back($run->record->id, [(int) $back->id]));

        $again = (new controller())->try_back($run->record->id);
        $this->assertSame(['ready' => 1], $again->count_states());
        $this->assert_outcome('ready', null, $again, $moved->id);
    }

    /**
     * A copy that an unfinished run may need cannot be deleted.
     */
    public function test_a_copy_in_use_is_not_deleted(): void {
        $course = $this->generator->create_tiles_course();
        $copy = (new copier())->take($course->id, $this->tiles);
        $run = $this->generator->create_run([
            'courseids' => [$course->id],
            'status' => run::STOPPED,
            'state' => 'waiting',
        ]);
        try {
            (new controller())->delete_copy($copy->record->id);
            $this->fail('The copy was deleted.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('copyinuse', $exception->errorcode);
        }
        $run->end();
        (new controller())->delete_copy($copy->record->id);
        $this->assertNull(copy::get($copy->record->id));
    }
}
