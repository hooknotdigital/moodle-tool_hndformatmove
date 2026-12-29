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
 * A course format that the tool can move courses to.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface target {
    /**
     * The name of the format in the database.
     *
     * @return string
     */
    public function get_format(): string;

    /**
     * The name of the format for people.
     *
     * @return string
     */
    public function get_name(): string;

    /**
     * Whether courses can be moved to this format now.
     *
     * @return string|null Null when they can, otherwise the key of a reason.
     */
    public function is_ready(): ?string;

    /**
     * Whether the format shows pictures and icons for sections.
     *
     * @return bool
     */
    public function shows_pictures(): bool;

    /**
     * The options of the format that every moved course gets.
     *
     * @param array $settings What was chosen for the run.
     * @return array Name => value.
     */
    public function get_course_data(array $settings): array;

    /**
     * Sentences about what people will see differently.
     *
     * @param \stdClass $totals The totals of a trial.
     * @return string[]
     */
    public function get_changes(\stdClass $totals): array;

    /**
     * Anything the format needs after a course has moved to it.
     *
     * @param int $courseid Which course.
     * @param copy $copy What was saved before the move.
     */
    public function after_move(int $courseid, copy $copy): void;

    /**
     * Anything the format needs before a course leaves it again.
     *
     * @param int $courseid Which course.
     * @param copy $copy What was saved before the move.
     */
    public function before_return(int $courseid, copy $copy): void;
}
