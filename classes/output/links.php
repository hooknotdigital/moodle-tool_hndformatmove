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

namespace tool_hndformatmove\output;

use core\output\tabobject;
use core\output\tabtree;
use core\url;

/**
 * Addresses and tabs of the pages.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class links {
    /** @var int How many rows a list shows on one page. */
    public const PERPAGE = 50;

    /**
     * The address of a page of the tool.
     *
     * @param string $page index, run, runs or kept.
     * @param array $params Parameters of the address.
     * @return url
     */
    public static function to(string $page, array $params = []): url {
        global $CFG;

        return new url("/$CFG->admin/tool/hndformatmove/$page.php", $params);
    }

    /**
     * The tabs above every page.
     *
     * @param string $selected The page that is open.
     * @return tabtree
     */
    public static function tabs(string $selected): tabtree {
        $tabs = [];
        foreach (['index' => 'tabcourses', 'runs' => 'tabruns', 'kept' => 'tabkept'] as $page => $string) {
            $tabs[] = new tabobject($page, self::to($page), get_string($string, 'tool_hndformatmove'), '', true);
        }
        return new tabtree($tabs, $selected);
    }

    /**
     * The name of a course for a page.
     *
     * @param \stdClass $course Object with id and fullname. Without a full name the course is gone.
     * @return string HTML.
     */
    public static function course_name(\stdClass $course): string {
        if ($course->fullname === null) {
            return get_string('deletedcourse', 'tool_hndformatmove');
        }
        return format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]);
    }
}
