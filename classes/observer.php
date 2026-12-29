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

use tool_hndformatmove\local\copy;

/**
 * Keeps the copies in step when sections and courses are deleted.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {
    /**
     * A section is gone, so its picture and icon have nowhere to go back to.
     *
     * @param \core\event\course_section_deleted $event The event.
     */
    public static function section_deleted(\core\event\course_section_deleted $event): void {
        global $DB;

        foreach ($DB->get_records(copy::TABLE, ['courseid' => $event->courseid]) as $record) {
            (new copy($record))->delete_section($event->objectid);
        }
    }

    /**
     * Everything in a course is gone. New sections get new ids, so the copies are of no use.
     *
     * @param \core\event\base $event The event that the course or its contents were deleted.
     */
    public static function course_emptied(\core\event\base $event): void {
        copy::delete_for_course($event->objectid);
    }
}
