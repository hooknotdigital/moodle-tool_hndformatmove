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

#[\PHPUnit\Framework\Attributes\CoversClass(course_report::class)]
/**
 * Tests of the list of courses and its numbers.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\local\course_report
 */
final class course_report_test extends move_testcase {
    /**
     * Read one row of the full list.
     *
     * @param int $courseid Which course.
     * @return \stdClass
     */
    private function get_report_row(int $courseid): \stdClass {
        return (new course_report([]))->get_rows(0, 100)[$courseid];
    }

    /**
     * Pictures and icons are counted once for each section, wherever they are stored.
     */
    public function test_counts_pictures_and_icons_of_both_stores(): void {
        $course = $this->generator->create_tiles_course(['numsections' => 5]);
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 2]);
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 3, 'store' => 'old']);
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 4, 'store' => 'old']);
        // The same picture is still in the old store as well.
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1, 'store' => 'old', 'withfile' => 0]);

        $counts = $this->get_report_row($course->id)->counts;
        $this->assertSame([2, 2, 0, true], [$counts->pictures, $counts->icons, $counts->missing, $counts->oldstore]);
    }

    /**
     * A picture without its file is not counted as a picture.
     */
    public function test_a_picture_without_its_file_is_missing(): void {
        $course = $this->generator->create_tiles_course();
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1, 'withfile' => 0]);

        $counts = $this->get_report_row($course->id)->counts;
        $this->assertSame([0, 0, 1, false], [$counts->pictures, $counts->icons, $counts->missing, $counts->oldstore]);
    }

    /**
     * What is left of a deleted section is not counted.
     */
    public function test_items_of_deleted_sections_are_left_out(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 1]);
        $DB->set_field(\tool_hndformatmove_generator::TABLE, 'elementid', 99999999, ['courseid' => $course->id]);

        $this->assertSame(0, $this->get_report_row($course->id)->counts->icons);
    }

    /**
     * The first section has a name of its own, and the section inside a subsection activity is named after the activity.
     */
    public function test_counts_sections_without_a_name(): void {
        \core\plugininfo\mod::enable_plugin('subsection', 1);
        $course = $this->generator->create_tiles_course(['names' => ['Alarms', '', 'Exits']]);
        $this->getDataGenerator()->create_module('subsection', ['course' => $course->id, 'section' => 1]);

        $counts = $this->get_report_row($course->id)->counts;
        $this->assertSame([3, 1], [$counts->sections, $counts->unnamed]);
    }

    /**
     * For a format that the tool cannot read, the numbers of pictures and icons are not known.
     */
    public function test_items_of_other_formats_are_not_known(): void {
        $course = $this->getDataGenerator()->create_course(['format' => 'weeks']);

        $counts = $this->get_report_row($course->id)->counts;
        $this->assertNull($counts->pictures);
        $this->assertNull($counts->icons);
    }

    /**
     * Only people with a graded role in the course itself count, and only when they were there in the last 90 days.
     */
    public function test_counts_learners_of_the_last_90_days(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $course = $this->generator->create_tiles_course();
        $days = ['recent' => 89, 'old' => 91, 'teacher' => 1, 'both' => 1];
        foreach ($days as $name => $ago) {
            $user = $generator->create_user(['username' => $name]);
            $generator->enrol_user($user->id, $course->id, $name === 'teacher' ? 'editingteacher' : 'student');
            $DB->insert_record('user_lastaccess', (object) [
                'userid' => $user->id,
                'courseid' => $course->id,
                'timeaccess' => time() - $ago * DAYSECS,
            ]);
        }
        // A second graded role does not make a second person.
        $context = \context_course::instance($course->id);
        $roleid = $generator->create_role();
        role_assign($roleid, $user->id, $context->id);
        set_config('gradebookroles', get_config('core', 'gradebookroles') . ',' . $roleid);
        // This one has the role in the category only.
        $user = $generator->create_user();
        $student = $DB->get_field('role', 'id', ['shortname' => 'student']);
        role_assign($student, $user->id, $context->get_parent_context()->id);
        $DB->insert_record('user_lastaccess', (object) [
            'userid' => $user->id,
            'courseid' => $course->id,
            'timeaccess' => time(),
        ]);

        $this->assertSame(2, $this->get_report_row($course->id)->counts->active);

        // Moodle removes these rows when it deletes an account. An old one may still be there.
        $DB->set_field('user', 'deleted', 1, ['username' => 'recent']);
        $this->assertSame(1, $this->get_report_row($course->id)->counts->active);

        set_config('gradebookroles', '');
        $this->assertNull($this->get_report_row($course->id)->counts->active);
    }

    /**
     * Each filter keeps the courses it should.
     */
    public function test_filters(): void {
        $generator = $this->getDataGenerator();
        $parent = $generator->create_category();
        $child = $generator->create_category(['parent' => $parent->id]);
        $plain = $generator->create_course(['fullname' => 'Plain 100% done', 'format' => 'topics']);
        $picture = $this->generator->create_tiles_course([
            'fullname' => 'With_a picture',
            'category' => $child->id,
            'names' => ['One', 'Two', 'Three'],
            'visible' => 0,
        ]);
        $this->generator->create_picture(['courseid' => $picture->id, 'section' => 1]);
        $old = $this->generator->create_tiles_course(['fullname' => 'Old store', 'shortname' => 'WITHxa']);
        $this->generator->create_icon(['courseid' => $old->id, 'section' => 1, 'store' => 'old']);
        $empty = $this->generator->create_tiles_course(['fullname' => 'Empty', 'category' => $parent->id]);
        $source = formats::instance()->get_source('tiles');
        (new copier())->take($old->id, $source);

        $expected = [
            [[], [$plain, $picture, $old, $empty]],
            [['format' => course_report::ALLFORMATS], [$plain, $picture, $old, $empty]],
            [['format' => 'tiles'], [$picture, $old, $empty]],
            [['category' => $parent->id], [$picture, $empty]],
            [['category' => $child->id], [$picture]],
            [['name' => '100%'], [$plain]],
            [['name' => 'with_a'], [$picture]],
            [['name' => 'withxa'], [$old]],
            [['show' => 'items'], [$picture, $old]],
            [['show' => 'nocopy'], [$plain, $picture, $empty]],
            [['show' => 'nocopy', 'format' => 'tiles'], [$picture, $empty]],
            [['show' => 'unnamed'], [$plain, $old, $empty]],
            [['show' => 'moved'], []],
        ];
        foreach ($expected as [$filters, $courses]) {
            $report = new course_report($filters);
            $ids = array_map(static fn($course) => (int) $course->id, $courses);
            $this->assertEqualsCanonicalizing($ids, array_keys($report->get_rows(0, 100)), json_encode($filters));
            $this->assertSame(count($ids), $report->count(), json_encode($filters));
            $movable = array_diff($ids, [(int) $plain->id]);
            $this->assertEqualsCanonicalizing($movable, $report->get_movable_ids(100), json_encode($filters));
            $this->assertSame(count($movable), $report->count(true), json_encode($filters));
            if ($report->is_all_movable()) {
                $this->assertSame($report->count(), $report->count(true), json_encode($filters));
            }
        }

        $this->move($picture->id);
        $this->assertEquals([$picture->id], array_keys((new course_report(['show' => 'moved']))->get_rows(0, 100)));
    }

    /**
     * The second count is left out only where it cannot differ from the first.
     */
    public function test_knows_when_all_courses_can_be_moved(): void {
        $expected = [
            [[], false],
            [['format' => course_report::ALLFORMATS], false],
            [['format' => 'weeks'], false],
            [['format' => 'tiles'], true],
            [['format' => 'tiles', 'show' => 'nocopy'], true],
            [['show' => 'items'], true],
            [['show' => 'unnamed'], false],
        ];
        foreach ($expected as [$filters, $isall]) {
            $this->assertSame($isall, (new course_report($filters))->is_all_movable(), json_encode($filters));
        }
    }

    /**
     * Courses in other formats do not use up the limit.
     */
    public function test_the_limit_counts_only_courses_that_can_be_moved(): void {
        $this->getDataGenerator()->create_course(['format' => 'weeks']);
        $this->getDataGenerator()->create_course(['format' => 'topics']);
        $tiles = [$this->generator->create_tiles_course()->id, $this->generator->create_tiles_course()->id];
        $this->assertEquals($tiles, (new course_report([]))->get_movable_ids(2));
        $this->assertEquals([$tiles[0]], (new course_report([]))->get_movable_ids(1));
    }

    /**
     * The newest copy is shown only when it still says something about the course.
     */
    public function test_shows_the_copy_that_belongs_to_the_course(): void {
        $course = $this->generator->create_tiles_course();
        $this->assertNull($this->get_report_row($course->id)->copy);

        $run = $this->move($course->id);
        $this->assertTrue($this->get_report_row($course->id)->copy->ismoved);
        $this->assertSame(0, course_report::count_copied('tiles'));

        $this->go_back($run);
        $this->assertFalse($this->get_report_row($course->id)->copy->ismoved);
        $this->assertSame(1, course_report::count_copied('tiles'));
    }

    /**
     * The downloaded list has every course once, also when it is longer than one group, or just as long.
     */
    public function test_the_whole_list_has_every_course_once(): void {
        foreach (range(1, 3) as $number) {
            $this->generator->create_tiles_course(['fullname' => "Course $number"]);
        }
        foreach ([1, 2, 3, 4] as $size) {
            $names = [];
            foreach ((new course_report([]))->get_all_rows($size) as $row) {
                $names[] = $row->fullname;
            }
            $this->assertSame(['Course 1', 'Course 2', 'Course 3'], $names, "Groups of $size");
        }
    }

    /**
     * A long list costs as many queries as a short one.
     */
    public function test_queries_do_not_grow_with_the_list(): void {
        global $DB;

        $courses = [];
        foreach (range(1, 12) as $number) {
            $courses[] = $course = $this->generator->create_tiles_course();
            $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
        }
        $report = new course_report(['format' => 'tiles']);
        $report->get_rows(0, 1);

        $counts = [];
        foreach ([1, 12] as $limit) {
            $before = $DB->perf_get_reads();
            $this->assertCount($limit, $report->get_rows(0, $limit));
            $counts[] = $DB->perf_get_reads() - $before;
        }
        $this->assertSame($counts[0], $counts[1]);
    }
}
