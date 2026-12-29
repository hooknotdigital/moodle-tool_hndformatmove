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

namespace tool_hndformatmove;

use tool_hndformatmove\local\copier;
use tool_hndformatmove\local\copy;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/move_testcase.php');

#[\PHPUnit\Framework\Attributes\CoversClass(observer::class)]
/**
 * Tests of keeping copies in step with courses.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\observer
 */
final class observer_test extends move_testcase {
    /**
     * With a section goes what the copies have of it.
     */
    public function test_a_deleted_section_leaves_the_copies(): void {
        $course = $this->generator->create_tiles_course();
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 2]);
        $copy = (new copier())->take($course->id, $this->tiles);
        $this->move($course->id);

        course_delete_section(get_course($course->id), 1, true);
        $copy = copy::get($copy->record->id);
        $this->assertSame([0, 1], [(int) $copy->record->pictures, (int) $copy->record->icons]);
        $this->assertSame([], $copy->get_files());
    }

    /**
     * When all content of a course goes, or the course itself, its copies go, and those of other courses stay.
     */
    public function test_an_emptied_or_deleted_course_leaves_no_copy(): void {
        global $DB;

        $courses = array_map(fn() => $this->generator->create_tiles_course(), range(1, 3));
        foreach ($courses as $course) {
            $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
            (new copier())->take($course->id, $this->tiles);
        }
        remove_course_contents($courses[0]->id, false);
        delete_course($courses[1], false);

        $this->assertEquals([$courses[2]->id], array_values($DB->get_fieldset_select(copy::TABLE, 'courseid', '1 = 1')));
        $this->assertSame(
            1,
            $DB->count_records_select('files', "component = 'tool_hndformatmove' AND filename = 'photo.png'")
        );
    }

    /**
     * For a course without a copy, one query is all that a deleted section costs.
     */
    public function test_costs_one_query_without_a_copy(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $section = get_fast_modinfo($course)->get_section_info(1);
        $event = \core\event\course_section_deleted::create([
            'objectid' => $section->id,
            'courseid' => $course->id,
            'context' => \context_course::instance($course->id),
            'other' => ['sectionnum' => 1, 'sectionname' => 'One'],
        ]);
        // On a real site the columns of the table are in a cache.
        $DB->get_columns(copy::TABLE);
        $before = $DB->perf_get_queries();
        observer::section_deleted($event);
        $this->assertSame(1, $DB->perf_get_queries() - $before);
    }
}
