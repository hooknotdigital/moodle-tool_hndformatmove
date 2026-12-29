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

use core\output\renderable;
use core\output\renderer_base;
use core\output\templatable;
use core\url;
use tool_hndformatmove\local\controller;
use tool_hndformatmove\local\copy;
use tool_hndformatmove\local\formats;
use tool_hndformatmove\local\words;

/**
 * The page about one safe copy.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class copy_page implements renderable, templatable {
    /**
     * Set what the page shows.
     *
     * @param copy $copy The copy.
     */
    public function __construct(
        /** @var copy The copy. */
        private readonly copy $copy,
    ) {
    }

    #[\Override]
    public function export_for_template(renderer_base $output) {
        $record = $this->copy->record;
        $course = get_course($record->courseid);
        $settings = [];
        foreach ($this->copy->get_values() as $value) {
            if ($value->store === copy::STORE_CORE && !$value->sectionid) {
                $settings[] = ['name' => $value->name, 'value' => (string) $value->value];
            }
        }
        $isthere = $course->format === $record->sourceformat;
        $a = ['from' => formats::instance()->get_name($record->sourceformat)];
        return [
            'course' => links::course_name($course),
            'courseurl' => (new url('/course/view.php', ['id' => $course->id]))->out(false),
            'format' => $a['from'],
            'when' => words::moment($record->timecreated),
            'state' => kept_page::get_state($record),
            'pictures' => words::number($record->pictures),
            'icons' => words::number($record->icons),
            'settings' => $settings,
            'hassettings' => (bool) $settings,
            'sections' => $this->get_sections(),
            'canmove' => has_capability(controller::CAPABILITY, \context_system::instance()),
            'action' => links::to('kept', ['id' => $record->id])->out(false),
            'sesskey' => sesskey(),
            'backtext' => $isthere
                ? get_string('button_putback', 'tool_hndformatmove')
                : get_string('button_startback', 'tool_hndformatmove', $a),
            'listurl' => links::to('kept')->out(false),
        ];
    }

    /**
     * The sections with a picture or an icon. Those that are gone are left out.
     *
     * @return array
     */
    private function get_sections(): array {
        global $DB;

        $items = $this->copy->get_source()?->describe($this->copy) ?? [];
        $files = [];
        foreach ($this->copy->get_files() as $file) {
            $files[(int) trim($file->get_filepath(), '/')][$file->get_filename()] = $file;
        }
        $sections = $DB->get_records(
            'course_sections',
            ['course' => $this->copy->record->courseid],
            'section',
            'id, section, name'
        );
        $rows = [];
        foreach (array_intersect_key($sections, $items) as $section) {
            $item = $items[$section->id];
            $file = $item->type === 'picture' ? $files[$section->id][$item->value] : null;
            $rows[] = [
                'name' => (string) $section->name !== ''
                    ? format_string($section->name, true, ['context' => \context_course::instance($this->copy->record->courseid)])
                    : get_string('sectionnumber', 'tool_hndformatmove', $section->section),
                'picture' => $file ? url::make_pluginfile_url(
                    $file->get_contextid(),
                    $file->get_component(),
                    $file->get_filearea(),
                    $file->get_itemid(),
                    $file->get_filepath(),
                    $file->get_filename()
                )->out(false) : null,
                'icon' => $item->type === 'icon' ? $item->value : null,
                'missing' => $item->missing,
            ];
        }
        return $rows;
    }
}
