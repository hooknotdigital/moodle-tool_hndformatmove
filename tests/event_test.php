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

use tool_hndformatmove\event\copy_deleted;
use tool_hndformatmove\event\course_moved;
use tool_hndformatmove\event\course_put_back;
use tool_hndformatmove\local\controller;
use tool_hndformatmove\local\copy;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/move_testcase.php');

#[\PHPUnit\Framework\Attributes\CoversClass(course_moved::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(course_put_back::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(copy_deleted::class)]
/**
 * Tests of the events.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\event\course_moved
 * @covers \tool_hndformatmove\event\course_put_back
 * @covers \tool_hndformatmove\event\copy_deleted
 */
final class event_test extends move_testcase {
    /**
     * Catch the events of this tool while something happens.
     *
     * @param callable $do What happens.
     * @return array The events.
     */
    private function catch_events(callable $do): array {
        $sink = $this->redirectEvents();
        $do();
        $events = array_filter($sink->get_events(), static fn($event) => $event->component === 'tool_hndformatmove');
        $sink->close();
        return array_values($events);
    }

    /**
     * Moving, going back and deleting a copy each leave one event in the log of the course.
     */
    public function test_events(): void {
        $course = $this->generator->create_tiles_course();
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 1]);
        $run = null;
        $moved = $this->catch_events(function () use ($course, &$run) {
            $run = $this->move($course->id);
        });
        $copy = copy::get_newest($course->id, 'tiles');
        $back = $this->catch_events(fn() => $this->go_back($run));
        $deleted = $this->catch_events(fn() => (new controller())->delete_copy($copy->record->id));

        $expected = [
            [course_moved::class, $moved, ['from' => 'tiles', 'to' => 'topics'], 'u'],
            [course_put_back::class, $back, ['from' => 'topics', 'to' => 'tiles'], 'u'],
            [copy_deleted::class, $deleted, ['pictures' => 0, 'icons' => 1], 'd'],
        ];
        foreach ($expected as [$class, $events, $other, $crud]) {
            $this->assertCount(1, $events, $class);
            $event = $events[0];
            $this->assertInstanceOf($class, $event);
            $this->assertEquals(\context_course::instance($course->id), $event->get_context());
            $this->assertEquals($copy->record->id, $event->objectid);
            $this->assertSame($crud, $event->crud);
            $this->assertEquals($other, array_intersect_key($event->other, $other));
            $this->assertStringContainsString("'$course->id'", $event->get_description());
            $this->assertStringContainsString("id=$course->id", $event->get_url()->out(false));
            $this->assertNotEmpty($event::get_name());
            // Names and texts of the course have no place in the log of an event.
            $this->assertStringNotContainsString($course->fullname, json_encode($event->get_data()));
        }
    }
}
