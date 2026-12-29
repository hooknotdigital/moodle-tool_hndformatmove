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

use core_courseformat\formatactions;
use tool_hndformatmove\move_testcase;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../move_testcase.php');

#[\PHPUnit\Framework\Attributes\CoversClass(mover::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(planner::class)]
/**
 * Tests of taking courses back to their old format.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\local\mover
 * @covers \tool_hndformatmove\local\planner
 */
final class go_back_test extends move_testcase {
    /**
     * Try to take a course back, without doing it.
     *
     * @param run $run The run that moved it.
     * @return run
     */
    private function try_back(run $run): run {
        return (new controller())->try_back($run->record->id);
    }

    /**
     * Settings come back as they were, also those that the format does not offer at this moment.
     */
    public function test_settings_come_back_exactly(): void {
        $course = $this->generator->create_tiles_course([
            'options' => ['basecolour' => '#aa0011', 'courseusesubtiles' => null, 'defaulttileicon' => 'bell'],
        ]);
        $sectionid = $this->generator->get_section_id($course->id, 2);
        $this->generator->set_options($course->id, 'tiles', ['fromanolderversion' => 'yes', 'visible' => '0']);
        $this->generator->set_options($course->id, 'tiles', ['tileoutcomeid' => '7'], $sectionid);
        $before = $this->get_options($course->id, 'tiles');

        $this->assert_outcome('done', null, $this->go_back($this->move($course->id)), $course->id);

        // The format adds the setting that was not stored, with its default.
        $after = $this->get_options($course->id, 'tiles');
        unset($after['courseusesubtiles']);
        $this->assertSame($before, $after);
        $this->assertSame(['tileoutcomeid' => '7'], $this->get_options($course->id, 'tiles', $sectionid));
        // A stored setting with the name of a field of the course must not reach the course.
        $this->assertEquals(1, get_course($course->id)->visible);
    }

    /**
     * After an uninstall the table is empty and the pictures are gone. All of it comes from the copy.
     */
    public function test_everything_is_rebuilt_from_the_copy(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $photo = $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
        $content = $photo->get_content();
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 2]);
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 3, 'store' => 'old', 'name' => 'old.png']);
        $id = fn($number) => $this->generator->get_section_id($course->id, $number);
        $run = $this->move($course->id);

        $DB->delete_records(\tool_hndformatmove_generator::TABLE);
        $contextid = \context_course::instance($course->id)->id;
        get_file_storage()->delete_area_files($contextid, 'format_tiles');
        $this->assert_outcome('done', null, $this->go_back($run), $course->id);

        // The old store is not used again. Everything goes to the present one.
        $this->assertSame(
            [$id(1) . ':1' => 'photo.png', $id(2) . ':3' => 'bell', $id(3) . ':1' => 'old.png'],
            $this->get_items($course->id)
        );
        $this->assertSame([], $this->get_options($course->id, 'tiles', $id(3)));
        $file = get_file_storage()->get_file($contextid, 'format_tiles', 'tilephoto', $id(1), '/tilephoto/', 'photo.png');
        $this->assertSame($content, $file->get_content());
    }

    /**
     * An untouched course goes back without a question.
     */
    public function test_an_untouched_course_needs_no_decision(): void {
        $course = $this->generator->create_tiles_course();
        $trial = $this->try_back($this->move($course->id));
        $this->assert_outcome('ready', null, $trial, $course->id);
        $this->assertSame([], $this->get_changes($trial, $course->id));
    }

    /**
     * Every kind of change shows up in the trial, alone and with the right number.
     */
    public function test_each_change_is_named(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $changes = [
            'added' => static fn($course) => $generator->create_course_section(['course' => $course->id, 'section' => 4]),
            'deleted' => static fn($course) => course_delete_section($course, 3, true),
            'edited' => static fn($course) => $DB->set_field(
                'course_sections',
                'name',
                'Another name',
                ['course' => $course->id, 'section' => 2]
            ),
            'activitiesadded' => static fn($course) => $generator->create_module('page', ['course' => $course->id]),
            'settings' => static fn($course) => $DB->set_field(
                'course_format_options',
                'value',
                '0',
                ['courseid' => $course->id, 'format' => 'topics', 'name' => 'hiddensections']
            ),
        ];
        foreach ($changes as $kind => $change) {
            $course = $this->generator->create_tiles_course();
            $run = $this->move($course->id);
            $change(get_course($course->id));
            $trial = $this->try_back($run);
            $this->assertSame([$kind => 1], $this->get_changes($trial, $course->id), $kind);
            $this->assert_outcome('ask', null, $trial, $course->id);
        }

        $course = $this->generator->create_tiles_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $run = $this->move($course->id);
        $actions = formatactions::cm($course);
        if (method_exists($actions, 'delete')) {
            $actions->delete($page->cmid);
        } else {
            // Moodle 4.5 has only this function, which later versions call old.
            course_delete_module($page->cmid);
        }
        $this->assertSame(['activitiesremoved' => 1], $this->get_changes($this->try_back($run), $course->id));
    }

    /**
     * One new subsection is one new activity, and nothing else changed.
     */
    public function test_a_subsection_counts_as_an_activity(): void {
        \core\plugininfo\mod::enable_plugin('subsection', 1);
        $course = $this->generator->create_tiles_course();
        $run = $this->move($course->id);
        $this->getDataGenerator()->create_module('subsection', ['course' => $course->id, 'section' => 1]);
        $this->assertSame(['activitiesadded' => 1], $this->get_changes($this->try_back($run), $course->id));
    }

    /**
     * What was added after the move stays.
     */
    public function test_new_content_stays(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $run = $this->move($course->id);
        $section = $this->getDataGenerator()->create_course_section(['course' => $course->id, 'section' => 4]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 4]);

        $this->assert_outcome('done', null, $this->go_back($run), $course->id);
        $this->assertTrue($DB->record_exists('course_sections', ['id' => $section->id]));
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $page->cmid]));
    }

    /**
     * Courses that need a decision are left alone until somebody says yes.
     */
    public function test_a_changed_course_waits_for_a_yes(): void {
        global $DB;

        [$changed, $same] = [$this->generator->create_tiles_course(), $this->generator->create_tiles_course()];
        $run = $this->move($changed->id, $same->id);
        $DB->set_field('course_sections', 'name', 'New', ['course' => $changed->id, 'section' => 1]);

        $back = $this->finish($this->try_back($run));
        $this->assert_outcome('left', null, $back, $changed->id);
        $this->assert_outcome('done', null, $back, $same->id);
        $this->assertSame(['topics', 'tiles'], [$this->get_format($changed->id), $this->get_format($same->id)]);

        $back = $this->finish($this->try_back($run), [$changed->id]);
        $this->assert_outcome('done', null, $back, $changed->id);
    }

    /**
     * A change after the trial was not part of the decision, so the course is left alone.
     */
    public function test_a_change_after_the_trial_stops_the_return(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $trial = $this->try_back($this->move($course->id));
        $DB->set_field('course_sections', 'name', 'New', ['course' => $course->id, 'section' => 1]);

        $this->assert_outcome('skipped', 'changedaftertrial', $this->finish($trial), $course->id);
        $this->assertSame('topics', $this->get_format($course->id));
    }

    /**
     * Settings that somebody changed in Custom sections would be lost, so they are kept as a copy.
     */
    public function test_changed_settings_of_the_new_format_are_kept(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $run = $this->move($course->id);
        $where = ['courseid' => $course->id, 'format' => 'topics', 'name' => 'hiddensections'];
        $DB->set_field('course_format_options', 'value', '0', $where);
        $this->go_back($run);

        $values = array_column(copy::get_newest($course->id, 'topics')->get_values(), 'value', 'name');
        $this->assertSame('0', $values['hiddensections']);
    }

    /**
     * The same for a course that somebody put into another format of Moodle.
     */
    public function test_settings_of_another_format_are_kept(): void {
        $course = $this->generator->create_tiles_course();
        $run = $this->move($course->id);
        update_course((object) ['id' => $course->id, 'format' => 'weeks', 'automaticenddate' => 0]);

        $trial = $this->try_back($run);
        $changes = $this->get_changes($trial, $course->id);
        $this->assertSame('weeks', $changes['format']);
        $this->assertSame(count($this->get_options($course->id, 'weeks')), $changes['settings']);

        $back = $this->finish($trial, [$course->id]);
        $this->assert_outcome('done', null, $back, $course->id);
        $values = array_column(copy::get_newest($course->id, 'weeks')->get_values(), 'value', 'name');
        $this->assertSame('0', $values['automaticenddate']);
    }

    /**
     * A course can go back only to a copy, not to a format that this tool cannot save first.
     */
    public function test_another_unknown_format_is_held(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $run = $this->move($course->id);
        $DB->set_field('course', 'format', 'somebodyelses', ['id' => $course->id]);
        $this->assert_outcome('held', 'otherformat', $this->try_back($run), $course->id);
    }

    /**
     * When a late step fails, the course is in its old format without its settings. Trying again finishes the work.
     */
    public function test_a_return_that_failed_late_can_be_finished(): void {
        foreach (['before', 'after'] as $failure) {
            $course = $this->generator->create_tiles_course(['options' => ['basecolour' => '#00aa11']]);
            $sectionid = $this->generator->get_section_id($course->id, 1);
            $this->generator->create_picture(['courseid' => $course->id, 'section' => 1, 'store' => 'old']);
            $run = $this->move($course->id);

            $this->tiles->failure = $failure;
            $back = $this->go_back($run);
            $this->assert_outcome('failed', 'failedback', $back, $course->id);
            $this->assertSame('tiles', $this->get_format($course->id));
            $this->assertNotSame('#00aa11', $this->get_options($course->id, 'tiles')['basecolour']);
            $this->assertSame([], $this->get_items($course->id));

            $this->tiles->failure = null;
            $trial = (new controller())->try_again($back->record->id);
            $this->assert_outcome('ask', null, $trial, $course->id);
            $this->assertArrayHasKey('already', $this->get_changes($trial, $course->id));
            $again = $this->finish($trial, [$course->id]);
            $this->assert_outcome('done', null, $again, $course->id);
            $this->assertSame('#00aa11', $this->get_options($course->id, 'tiles')['basecolour']);
            $this->assertSame(["$sectionid:1" => 'photo.png'], $this->get_items($course->id));
        }
    }

    /**
     * When somebody already chose the old format by hand, the saved settings replace the present ones, which are kept.
     */
    public function test_a_course_that_is_back_already_gets_its_settings(): void {
        $course = $this->generator->create_tiles_course(['options' => ['basecolour' => '#00aa11']]);
        $this->move($course->id);
        $first = copy::get_newest($course->id, 'tiles');
        update_course((object) ['id' => $course->id, 'format' => 'tiles', 'basecolour' => '#D13C3C']);

        $trial = (new controller())->try_copy_back($first->record->id);
        $this->assertSame(['already' => 1], $this->get_changes($trial, $course->id));
        $this->assert_outcome('done', null, $this->finish($trial, [$course->id]), $course->id);

        $this->assertSame('#00aa11', $this->get_options($course->id, 'tiles')['basecolour']);
        $second = copy::get_newest($course->id, 'tiles');
        $this->assertNotSame($first->record->id, $second->record->id);
        $this->assertContains('#D13C3C', array_column($second->get_values(), 'value', 'name'));
    }

    /**
     * A course that was moved twice has two copies. The first run has the older one, so it asks before it uses that.
     */
    public function test_an_older_run_asks_before_it_uses_its_older_copy(): void {
        $course = $this->generator->create_tiles_course(['options' => ['basecolour' => '#00aa11']]);
        $first = $this->move($course->id);
        $this->go_back($first);
        $this->generator->set_options($course->id, 'tiles', ['basecolour' => '#ffffff']);
        $second = $this->move($course->id);
        $newer = copy::get($this->get_row($second, $course->id)->copyid);
        $this->assertTrue($newer->is_moved());

        $this->assertSame([], $this->get_changes($this->try_back($second), $course->id));
        $trial = $this->try_back($first);
        $this->assert_outcome('ask', null, $trial, $course->id);
        $this->assertSame(['newer' => (int) $newer->record->timecreated], $this->get_changes($trial, $course->id));

        $this->assert_outcome('done', null, $this->finish($trial, [$course->id]), $course->id);
        $this->assertSame('#00aa11', $this->get_options($course->id, 'tiles')['basecolour']);
        // The course is back, so the newer copy is not the copy of a moved course any more.
        $this->assertFalse(copy::get($newer->record->id)->is_moved());
    }

    /**
     * The format forgets what it remembers only after the change is there for everybody.
     */
    public function test_caches_are_emptied_after_the_change(): void {
        $course = $this->generator->create_tiles_course();
        $this->go_back($this->move($course->id));
        $this->assertSame([(int) $course->id => false], $this->tiles->emptied);
    }

    /**
     * A safe copy can be used for a course that somebody moved without this tool.
     */
    public function test_a_course_that_somebody_else_moved(): void {
        $course = $this->generator->create_tiles_course();
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 1, 'store' => 'old']);
        $sectionid = $this->generator->get_section_id($course->id, 1);
        $copy = (new copier())->take($course->id, $this->tiles);
        update_course((object) ['id' => $course->id, 'format' => 'topics']);

        $trial = (new controller())->try_copy_back($copy->record->id);
        $changes = $this->get_changes($trial, $course->id);
        $this->assertSame(['format', 'settings', 'notours'], array_keys($changes));
        $this->assert_outcome('done', null, $this->finish($trial, [$course->id]), $course->id);
        $this->assertSame(["$sectionid:3" => 'bell'], $this->get_items($course->id));
    }
}
