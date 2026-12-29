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

/**
 * One known fault of an installed course format.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class fault {
    /** @var string The fault is there on this Moodle. */
    public const NOW = 'now';

    /** @var string The fault comes with a later Moodle. */
    public const AHEAD = 'ahead';

    /**
     * Describe a fault.
     *
     * @param string $key Which fault. The language file has a sentence for it.
     * @param string $when NOW or AHEAD.
     * @param string $where The file in which the cause was found.
     */
    public function __construct(
        /** @var string Which fault. */
        public readonly string $key,
        /** @var string NOW or AHEAD. */
        public readonly string $when,
        /** @var string The file in which the cause was found. */
        public readonly string $where,
    ) {
    }
}
