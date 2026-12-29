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

namespace tool_hndformatmove\local\target;

use tool_hndformatmove\local\copy;
use tool_hndformatmove\local\target;
use tool_hndformatmove\local\words;

/**
 * Custom sections, the plain list of sections that is part of Moodle.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class customsections implements target {
    #[\Override]
    public function get_format(): string {
        return 'topics';
    }

    #[\Override]
    public function get_name(): string {
        return get_string('target_topics', 'tool_hndformatmove');
    }

    #[\Override]
    public function is_ready(): ?string {
        $ready = \core_component::get_plugin_directory('format', 'topics') !== null
            && get_config('format_topics', 'version')
            && !get_config('format_topics', 'disabled');
        return $ready ? null : 'targetnotready';
    }

    #[\Override]
    public function shows_pictures(): bool {
        return false;
    }

    #[\Override]
    public function get_course_data(array $settings): array {
        // The names of hidden sections stay hidden, because the tiles never show them.
        return [
            'hiddensections' => 1,
            'coursedisplay' => empty($settings['onepage']) ? COURSE_DISPLAY_MULTIPAGE : COURSE_DISPLAY_SINGLEPAGE,
        ];
    }

    #[\Override]
    public function get_changes(\stdClass $totals): array {
        $lines = [get_string('lookdifferent_topics', 'tool_hndformatmove')];
        if ($totals->unnamed) {
            $lines[] = words::counted('unnamed_topics', $totals->unnamed);
        }
        if ($totals->hiddenlisted) {
            $lines[] = words::counted('hiddenlisted_topics', $totals->hiddenlisted);
        }
        return $lines;
    }

    #[\Override]
    public function after_move(int $courseid, copy $copy): void {
    }

    #[\Override]
    public function before_return(int $courseid, copy $copy): void {
    }
}
