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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/format/lib.php');

/**
 * Stands in for Tiles in tests on a site without it. It has the same settings, and shows a hidden first section again.
 *
 * @package    tool_hndformatmove
 * @category   test
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class format_tiles extends core_courseformat\base {
    #[\Override]
    public function uses_sections() {
        return true;
    }

    #[\Override]
    public function supports_news() {
        return true;
    }

    #[\Override]
    public function course_format_options($foreditform = false) {
        $options = [];
        foreach (tool_hndformatmove_generator::OPTIONS as $name => $default) {
            $options[$name] = ['default' => $default, 'type' => ctype_digit($default) ? PARAM_INT : PARAM_TEXT];
        }
        if ($foreditform) {
            // Core drops a value that is not in such a list.
            $colours = tool_hndformatmove_generator::COLOURS;
            $options['basecolour'] += [
                'label' => 'Colour',
                'element_type' => 'select',
                'element_attributes' => [array_combine($colours, $colours)],
            ];
        }
        return $options;
    }

    #[\Override]
    public function update_course_format_options($data, $oldcourse = null) {
        global $DB;

        if (has_capability('moodle/course:update', context_course::instance($this->courseid))) {
            $DB->set_field('course_sections', 'visible', 1, ['course' => $this->courseid, 'section' => 0]);
        }
        return $this->update_format_options($data);
    }
}
