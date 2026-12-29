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

namespace tool_hndformatmove\event;

/**
 * A course was moved to another format.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_moved extends course_event {
    #[\Override]
    public static function get_name() {
        return get_string('event_course_moved', 'tool_hndformatmove');
    }

    #[\Override]
    public function get_description() {
        return "The user with id '$this->userid' moved the course with id '$this->courseid' "
            . "from the format '{$this->other['from']}' to '{$this->other['to']}'.";
    }
}
