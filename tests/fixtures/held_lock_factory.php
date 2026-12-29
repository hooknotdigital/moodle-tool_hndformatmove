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

/**
 * Locks for tests. It refuses the ones that somebody else holds.
 *
 * @package    tool_hndformatmove
 * @category   test
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class held_lock_factory extends \core\lock\db_record_lock_factory {
    /** @var string[] The locks that are not free. */
    public static array $held = [];

    #[\Override]
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        return in_array($resource, self::$held, true) ? false : parent::get_lock($resource, $timeout, $maxlifetime);
    }
}
