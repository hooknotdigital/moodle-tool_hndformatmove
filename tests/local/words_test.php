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

#[\PHPUnit\Framework\Attributes\CoversClass(words::class)]
/**
 * Tests of the words.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\local\words
 */
final class words_test extends move_testcase {
    /**
     * A sentence has the right form for none, one and more.
     */
    public function test_forms_and_numbers(): void {
        $this->assertSame('No courses', words::counted('coursecount', 0));
        $this->assertSame('1 course', words::counted('coursecount', 1));
        $this->assertSame('1,200 courses', words::counted('coursecount', 1200));
    }

    /**
     * Every kind of change, every filter and every state of a run has words.
     */
    public function test_every_key_has_words(): void {
        $keys = array_map(static fn($show) => "show_$show", course_report::SHOW);
        foreach (shape::CHANGES as $change) {
            $forms = in_array($change, ['format', 'already', 'newer', 'notours']) ? [''] : ['_none', '_one', '_many'];
            foreach ($forms as $form) {
                $keys[] = "change_$change$form";
            }
        }
        foreach ([run::PREPARING, run::READY, run::RUNNING, run::STOPPED, run::FINISHED] as $status) {
            $keys[] = "runstate_$status";
        }
        foreach ([run::MOVE, run::COPY, run::BACK] as $action) {
            array_push($keys, "action_$action", "button_start$action", "trial_{$action}_many", "run_{$action}_many");
        }
        foreach ($keys as $key) {
            $this->assertTrue(get_string_manager()->string_exists($key, 'tool_hndformatmove'), $key);
        }
    }
}
