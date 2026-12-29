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

#[\PHPUnit\Framework\Attributes\CoversClass(shape::class)]
/**
 * Tests of noticing what changed in a course.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\local\shape
 */
final class shape_test extends move_testcase {
    /**
     * Compare a course before and after a change.
     *
     * @param \stdClass $course The course. It must be in Custom sections.
     * @param callable $change What to do to it.
     * @return array Kind of change => number.
     */
    private function compare(\stdClass $course, callable $change): array {
        $shape = new shape();
        $read = static fn() => $shape->read([$course->id => 'topics'])[$course->id];
        $before = $read();
        $copy = new copy((object) [
            'sourceformat' => 'tiles',
            'movedto' => 'topics',
            'shape' => $shape->encode($before, $before->options, ''),
        ]);
        $change();
        return $shape->get_changes($course, $copy, $read(), 0);
    }

    /**
     * Move a section, in the way of this Moodle.
     *
     * @param \stdClass $course The course.
     * @param int $from The number of the section.
     * @param int $to The number that it gets.
     */
    private function move_section(\stdClass $course, int $from, int $to): void {
        $actions = formatactions::section($course);
        if (method_exists($actions, 'move_at')) {
            $actions->move_at(get_fast_modinfo($course)->get_section_info($from), $to);
        } else {
            // Moodle 4.5 has only this function, which later versions call old.
            move_section_to($course, $from, $to);
        }
    }

    /**
     * Adding or deleting a section renumbers the others, which is no edit.
     */
    public function test_new_numbers_are_no_edits(): void {
        $course = $this->getDataGenerator()->create_course(['numsections' => 10]);
        $this->assertSame(['deleted' => 1], $this->compare($course, static function () use ($course) {
            course_delete_section($course, 1, true);
        }));
        $this->assertSame(['added' => 1], $this->compare($course, static function () use ($course) {
            course_create_section($course->id, 1);
        }));
    }

    /**
     * Moving one section counts once, however far it goes.
     */
    public function test_a_moved_section_counts_once(): void {
        $course = $this->getDataGenerator()->create_course(['numsections' => 10]);
        foreach ([[1, 10], [10, 1], [3, 4]] as [$from, $to]) {
            $this->assertSame(['edited' => 1], $this->compare($course, function () use ($course, $from, $to) {
                $this->move_section($course, $from, $to);
            }), "$from to $to");
        }
    }

    /**
     * A section that was moved and renamed still counts once.
     */
    public function test_two_changes_to_one_section_count_once(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['numsections' => 5]);
        $this->assertSame(['edited' => 1], $this->compare($course, function () use ($course, $DB) {
            $id = $DB->get_field('course_sections', 'id', ['course' => $course->id, 'section' => 1]);
            $DB->set_field('course_sections', 'name', 'Renamed', ['id' => $id]);
            $this->move_section($course, 1, 5);
        }));
    }

    /**
     * Adding an activity writes its number into the section. That does not make the section an edited one.
     */
    public function test_an_activity_does_not_edit_its_section(): void {
        $course = $this->getDataGenerator()->create_course();
        $this->assertSame(['activitiesadded' => 2], $this->compare($course, function () use ($course) {
            $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 1]);
            $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 2]);
        }));
    }

    /**
     * The fingerprint sees every change to sections and activities.
     */
    public function test_the_fingerprint_changes_with_the_content(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $shape = new shape();
        $seen = [$shape->get_fingerprint($course->id)];
        $this->assertSame($seen[0], $shape->get_fingerprint($course->id));

        $DB->set_field('course_modules', 'indent', 1, ['id' => $page->cmid]);
        $seen[] = $shape->get_fingerprint($course->id);
        $DB->set_field('course_sections', 'visible', 0, ['course' => $course->id, 'section' => 2]);
        $seen[] = $shape->get_fingerprint($course->id);
        $this->assertCount(3, array_unique($seen));
    }
}
