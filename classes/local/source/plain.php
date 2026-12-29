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

namespace tool_hndformatmove\local\source;

use tool_hndformatmove\local\copy;
use tool_hndformatmove\local\formats;
use tool_hndformatmove\local\source;

/**
 * A format that keeps nothing but the ordinary options, like every format in Moodle itself.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class plain implements source {
    /**
     * Name the format.
     *
     * @param string $format The name in the database.
     */
    public function __construct(
        /** @var string The name in the database. */
        protected readonly string $format,
    ) {
    }

    #[\Override]
    public function get_format(): string {
        return $this->format;
    }

    #[\Override]
    public function get_name(): string {
        return formats::instance()->get_name($this->format);
    }

    /**
     * The folder of the format on the server.
     *
     * @return string|null
     */
    protected function get_directory(): ?string {
        return \core_component::get_plugin_directory('format', $this->format);
    }

    #[\Override]
    public function are_files_present(): bool {
        return $this->get_directory() !== null;
    }

    #[\Override]
    public function is_ready_for_return(): ?string {
        if (!$this->are_files_present()) {
            return 'sourcefilesmissing';
        }
        $plugin = \core_plugin_manager::instance()->get_plugin_info('format_' . $this->format);
        if (!$plugin?->is_installed_and_upgraded()) {
            return 'sourcenotinstalled';
        }
        return get_config('format_' . $this->format, 'disabled') ? 'sourcedisabled' : null;
    }

    #[\Override]
    public function get_faults(): array {
        return [];
    }

    #[\Override]
    public function count_items(array $courseids): array {
        return [];
    }

    #[\Override]
    public function get_items_condition(string $course): array {
        return ['1 = 0', []];
    }

    #[\Override]
    public function get_migrations(array $courseids): array {
        return ['waiting' => [], 'stuck' => []];
    }

    #[\Override]
    public function get_file_areas(): array {
        return [];
    }

    #[\Override]
    public function read_values(int $courseid): array {
        global $DB;

        $rows = $DB->get_records(
            'course_format_options',
            ['courseid' => $courseid, 'format' => $this->format],
            'id',
            'id, sectionid, name, value'
        );
        return array_map(static fn($row) => (object) [
            'store' => copy::STORE_CORE,
            'sectionid' => (int) $row->sectionid,
            'name' => $row->name,
            'value' => $row->value,
        ], array_values($rows));
    }

    #[\Override]
    public function get_section_names(): array {
        return [];
    }

    #[\Override]
    public function handles_option(string $name): bool {
        return false;
    }

    #[\Override]
    public function check_return(array $courseids): array {
        return [];
    }

    #[\Override]
    public function put_back(int $courseid, copy $copy): void {
    }

    #[\Override]
    public function clear_caches(int $courseid): void {
    }

    #[\Override]
    public function describe(copy $copy): array {
        return [];
    }
}
