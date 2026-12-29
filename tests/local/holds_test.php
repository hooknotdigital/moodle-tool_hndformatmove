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

#[\PHPUnit\Framework\Attributes\CoversClass(holds::class)]
/**
 * Tests of the reasons to leave a course alone.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\local\holds
 */
final class holds_test extends move_testcase {
    /**
     * Ask why courses of a run would be held.
     *
     * @param array $courseids Which courses.
     * @param string $action The kind of run.
     * @param array $copies Course id => copy.
     * @param int $userid Who started it. 0 is the administrator.
     * @return array Course id => key of a reason.
     */
    private function check(array $courseids, string $action = run::MOVE, array $copies = [], int $userid = 0): array {
        $run = $this->generator->create_run([
            'courseids' => $courseids,
            'action' => $action,
            'userid' => $userid ?: get_admin()->id,
        ]);
        return (new holds())->check((new planner())->get_courses($courseids), $run, $copies);
    }

    /**
     * A course that can go on has no reason.
     */
    public function test_an_ordinary_course_is_free(): void {
        $course = $this->generator->create_tiles_course();
        $this->assertSame([], $this->check([$course->id]));
        $this->assertSame([], $this->check([$course->id], run::COPY));
    }

    /**
     * Reasons that lie in the course.
     */
    public function test_reasons_in_the_course(): void {
        $other = $this->getDataGenerator()->create_course(['format' => 'weeks']);
        $gone = $other->id + 1000;
        $this->assertSame(
            [$other->id => 'wrongformat', $gone => 'coursegone', SITEID => 'coursegone'],
            array_replace([$other->id => null, $gone => null, SITEID => null], $this->check([$other->id, $gone, SITEID]))
        );
    }

    /**
     * The person who started the run must be able to change the course.
     */
    public function test_permission_is_checked_for_the_person_of_the_run(): void {
        $course = $this->generator->create_tiles_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->assertSame([], $this->check([$course->id], run::MOVE, [], $teacher->id));
        $this->assertSame([$course->id => 'nopermission'], $this->check([$course->id], run::MOVE, [], $learner->id));
    }

    /**
     * Newer versions of Moodle mark a course that is being deleted. Older ones do not have the field.
     */
    public function test_a_course_that_is_being_deleted_is_held(): void {
        $course = $this->generator->create_tiles_course();
        $run = $this->generator->create_run(['courseids' => [$course->id]]);
        $courses = (new planner())->get_courses([$course->id]);
        unset($courses[$course->id]->deletioninprogress);
        $this->assertSame([], (new holds())->check($courses, $run));

        $courses[$course->id]->deletioninprogress = 1;
        $this->assertSame([$course->id => 'deleting'], (new holds())->check($courses, $run));
    }

    /**
     * Without the format to go to, nothing moves. Copies can still be taken.
     */
    public function test_the_target_must_be_ready(): void {
        $course = $this->generator->create_tiles_course();
        set_config('disabled', 1, 'format_topics');
        $this->assertSame([$course->id => 'targetnotready'], $this->check([$course->id]));
        $this->assertSame([], $this->check([$course->id], run::COPY));
    }

    /**
     * A real backup that somebody asked for, and that waits for cron, holds the course.
     */
    public function test_a_backup_that_waits_for_cron_holds_the_course(): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        $CFG->backup_file_logger_level = \backup::LOG_NONE;
        $course = $this->generator->create_tiles_course();
        $controller = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_ASYNC,
            get_admin()->id
        );
        $where = ['backupid' => $controller->get_backupid()];
        $controller->destroy();
        $this->assertEquals(\backup::STATUS_AWAITING, $DB->get_field('backup_controllers', 'status', $where));
        $this->assertSame([$course->id => 'backuprunning'], $this->check([$course->id]));

        // One that has waited for days is dead.
        $DB->set_field('backup_controllers', 'timecreated', time() - 3 * DAYSECS, $where);
        $this->assertSame([], $this->check([$course->id]));
    }

    /**
     * Backups and restores of a course, a section or an activity hold the course they belong to.
     */
    public function test_a_running_backup_or_restore_holds_its_own_course(): void {
        global $CFG;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        [$whole, $section, $activity, $restore, $free] = array_map(
            fn() => (int) $this->generator->create_tiles_course()->id,
            range(1, 5)
        );
        $sectionid = $this->generator->get_section_id($section, 1);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $activity]);
        $this->generator->create_backup_row(['itemid' => $whole]);
        $this->generator->create_backup_row(['itemid' => $sectionid, 'type' => \backup::TYPE_1SECTION]);
        $this->generator->create_backup_row(['itemid' => $page->cmid, 'type' => \backup::TYPE_1ACTIVITY]);
        // A restore of one activity notes the course, not the activity.
        $this->generator->create_backup_row([
            'itemid' => $restore,
            'operation' => \backup::OPERATION_RESTORE,
            'type' => \backup::TYPE_1ACTIVITY,
        ]);

        $held = $this->check([$whole, $section, $activity, $restore, $free]);
        ksort($held);
        $this->assertSame(array_fill_keys([$whole, $section, $activity, $restore], 'backuprunning'), $held);
    }

    /**
     * The number of a section or an activity can be the same as the number of a course that has nothing to do with it.
     */
    public function test_equal_numbers_do_not_hold_another_course(): void {
        global $CFG;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        $course = $this->generator->create_tiles_course();
        $this->generator->create_backup_row(['itemid' => $course->id, 'type' => \backup::TYPE_1ACTIVITY]);
        $this->generator->create_backup_row(['itemid' => $course->id, 'type' => \backup::TYPE_1SECTION]);
        // The section with this number, if there is one, is not in this course.
        $this->assertNotEquals($course->id, $this->generator->get_section_id($course->id, 0));
        $this->assertSame([], $this->check([$course->id]));
    }

    /**
     * Backups that are finished, or that stopped long ago, hold nothing.
     */
    public function test_finished_and_dead_backups_do_not_hold(): void {
        global $CFG;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        $course = $this->generator->create_tiles_course();
        $this->generator->create_backup_row(['itemid' => $course->id, 'status' => \backup::STATUS_FINISHED_OK]);
        $this->generator->create_backup_row(['itemid' => $course->id, 'status' => \backup::STATUS_FINISHED_ERR]);
        $this->generator->create_backup_row(['itemid' => $course->id, 'timemodified' => time() - 3 * DAYSECS]);
        $this->assertSame([], $this->check([$course->id]));
    }

    /**
     * Pictures that Tiles is still moving hold a course, unless that can no longer happen.
     */
    public function test_a_waiting_migration_holds(): void {
        $course = $this->generator->create_tiles_course();
        $this->generator->create_migration_task(['courseid' => $course->id]);
        $this->assertSame([$course->id => 'migrationwaiting'], $this->check([$course->id]));

        $this->tiles->directory = null;
        $this->assertSame([], $this->check([$course->id]));
    }

    /**
     * Reasons that only matter on the way back.
     */
    public function test_reasons_on_the_way_back(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $this->move($course->id);
        $copy = copy::get_newest($course->id, 'tiles');
        $copies = [$course->id => $copy];
        $this->assertSame([], $this->check([$course->id], run::BACK, $copies));
        $this->assertSame([$course->id => 'nocopy'], $this->check([$course->id], run::BACK));

        $DB->set_field('course_sections', 'visible', 0, ['course' => $course->id, 'section' => 0]);
        $this->assertSame([$course->id => 'firstsectionhidden'], $this->check([$course->id], run::BACK, $copies));
        $DB->set_field('course_sections', 'visible', 1, ['course' => $course->id, 'section' => 0]);

        $this->tiles->notready = 'sourcedisabled';
        $this->assertSame([$course->id => 'sourcedisabled'], $this->check([$course->id], run::BACK, $copies));
        $this->tiles->directory = null;
        $this->assertSame([$course->id => 'sourcefilesmissing'], $this->check([$course->id], run::BACK, $copies));
    }

    /**
     * A course can go back from any format of Moodle itself, and not from one that the tool cannot save.
     */
    public function test_the_present_format_on_the_way_back(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $this->move($course->id);
        $copies = [$course->id => copy::get_newest($course->id, 'tiles')];
        foreach (['weeks' => [], 'tiles' => [], 'somebodyelses' => [$course->id => 'otherformat']] as $format => $held) {
            $DB->set_field('course', 'format', $format, ['id' => $course->id]);
            $this->assertSame($held, $this->check([$course->id], run::BACK, $copies), $format);
        }
    }
}
