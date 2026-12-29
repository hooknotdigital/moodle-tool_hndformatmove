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

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../../lib/behat/behat_base.php');

use tool_hndformatmove\output\links;

/**
 * The pages of the tool, for browser tests.
 *
 * @package    tool_hndformatmove
 * @category   test
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_tool_hndformatmove extends behat_base {
    /**
     * Turn the name of a page into its address.
     *
     * | Courses     | The list of courses   |
     * | Runs        | The list of runs      |
     * | Kept copies | The list of copies    |
     *
     * @param string $page The name of the page.
     * @return moodle_url
     */
    protected function resolve_page_url(string $page): moodle_url {
        return match (strtolower($page)) {
            'courses' => links::to('index'),
            'runs' => links::to('runs'),
            'kept copies' => links::to('kept'),
            default => throw new coding_exception('There is no page with this name: ' . $page),
        };
    }
}
