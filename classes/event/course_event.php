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

use tool_hndformatmove\local\copy;

/**
 * What the events about one course and one copy have in common.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class course_event extends \core\event\base {
    /**
     * Create the event.
     *
     * @param copy $copy The copy of the course.
     * @param array $other Anything else to note. Never a name or a text from the course.
     * @return static
     */
    public static function create_from_copy(copy $copy, array $other = []): static {
        return static::create([
            'context' => \context_course::instance($copy->record->courseid),
            'objectid' => $copy->record->id,
            'other' => ['copyid' => (int) $copy->record->id] + $other,
        ]);
    }

    #[\Override]
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = copy::TABLE;
    }

    #[\Override]
    public function get_url() {
        return new \moodle_url('/course/view.php', ['id' => $this->courseid]);
    }

    /**
     * Copies are not in course backups.
     *
     * @return int
     */
    public static function get_objectid_mapping() {
        return \core\event\base::NOT_MAPPED;
    }

    /**
     * Copies and runs are not in course backups.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
