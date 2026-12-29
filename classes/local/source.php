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
 * A course format that the tool can read, keep a copy of and put back.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface source {
    /**
     * The name of the format in the database.
     *
     * @return string
     */
    public function get_format(): string;

    /**
     * The name of the format for people. It works when the format's files are missing.
     *
     * @return string
     */
    public function get_name(): string;

    /**
     * Whether the code of the format is on the server.
     *
     * @return bool
     */
    public function are_files_present(): bool;

    /**
     * Whether a course can be put back into this format now.
     *
     * @return string|null Null when it can, otherwise the key of a reason.
     */
    public function is_ready_for_return(): ?string;

    /**
     * What is wrong with the installed copy of the format, found in its files.
     *
     * @return fault[]
     */
    public function get_faults(): array;

    /**
     * Count the pictures and icons that the sections of some courses show.
     *
     * @param array $courseids Which courses.
     * @return array Course id => object with pictures, icons, missing and oldstore. Courses with nothing are left out.
     */
    public function count_items(array $courseids): array;

    /**
     * A condition that holds for courses with a picture or an icon.
     *
     * @param string $course The alias of the course table.
     * @return array The condition and its named parameters.
     */
    public function get_items_condition(string $course): array;

    /**
     * Courses whose pictures the format itself has not yet moved to its present store.
     *
     * @param array $courseids Which courses to look at.
     * @return array Two lists of course ids: "waiting" will still be done, "stuck" will not.
     */
    public function get_migrations(array $courseids): array;

    /**
     * The file areas of the format, in the course context.
     *
     * @return array Name of the area => path of the files in it.
     */
    public function get_file_areas(): array;

    /**
     * Read everything that the database holds for this format in a course.
     *
     * @param int $courseid Which course.
     * @return array Objects with store, sectionid, name and value.
     */
    public function read_values(int $courseid): array;

    /**
     * The names of saved values from the format's own table that belong to a section. Others belong to an activity.
     *
     * @return string[]
     */
    public function get_section_names(): array;

    /**
     * Whether put_back() takes care of a stored option, so that it must not go back as an ordinary one.
     *
     * @param string $name The name of the option.
     * @return bool
     */
    public function handles_option(string $name): bool;

    /**
     * Courses that must not enter this format as they are.
     *
     * @param array $courseids Which courses.
     * @return array Course id => key of a reason.
     */
    public function check_return(array $courseids): array;

    /**
     * Put back what the format keeps outside the ordinary options: its own table and files.
     *
     * @param int $courseid Which course.
     * @param copy $copy What was saved.
     */
    public function put_back(int $courseid, copy $copy): void;

    /**
     * Let the format forget what it remembers about a course. Call it after put_back(), when the changes are committed.
     *
     * @param int $courseid Which course.
     */
    public function clear_caches(int $courseid): void;

    /**
     * What a copy shows for each section.
     *
     * @param copy $copy The copy.
     * @return array Section id => object with type (picture or icon), value and missing.
     */
    public function describe(copy $copy): array;
}
