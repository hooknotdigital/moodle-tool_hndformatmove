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

/**
 * Lets browser tests create courses in Tiles, pictures, icons and hidden blocks.
 *
 * @package    tool_hndformatmove
 * @category   test
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_tool_hndformatmove_generator extends behat_generator_base {
    #[\Override]
    protected function get_creatable_entities(): array {
        return [
            'tiles courses' => [
                'singular' => 'tiles course',
                'datagenerator' => 'tiles_course',
                'required' => ['fullname', 'shortname'],
                'switchids' => ['category' => 'category'],
            ],
            'pictures' => [
                'singular' => 'picture',
                'datagenerator' => 'picture',
                'required' => ['course', 'section'],
                'switchids' => ['course' => 'courseid'],
            ],
            'icons' => [
                'singular' => 'icon',
                'datagenerator' => 'icon',
                'required' => ['course', 'section'],
                'switchids' => ['course' => 'courseid'],
            ],
            'hidden blocks' => [
                'singular' => 'hidden block',
                'datagenerator' => 'hidden_block',
                'required' => ['course', 'block'],
                'switchids' => ['course' => 'courseid'],
            ],
            'backup rows' => [
                'singular' => 'backup row',
                'datagenerator' => 'backup_row',
                'required' => ['course'],
                'switchids' => ['course' => 'itemid'],
            ],
        ];
    }
}
