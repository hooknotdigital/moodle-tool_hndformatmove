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
 * The formats that the tool knows.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class formats {
    /** @var source[] Formats that courses can leave, by name. */
    protected array $sources = [];

    /** @var target[] Formats that courses can go to, by name. */
    protected array $targets = [];

    /**
     * Fill the two lists.
     */
    public function __construct() {
        $this->add(new source\tiles(), new target\customsections());
    }

    /**
     * Get the lists. Tests can put their own in the container.
     *
     * @return self
     */
    public static function instance(): self {
        return \core\di::get(self::class);
    }

    /**
     * Add formats to the lists.
     *
     * @param source|target ...$formats Which formats.
     */
    protected function add(source|target ...$formats): void {
        foreach ($formats as $format) {
            if ($format instanceof source) {
                $this->sources[$format->get_format()] = $format;
            } else {
                $this->targets[$format->get_format()] = $format;
            }
        }
    }

    /**
     * The formats that courses can leave.
     *
     * @return source[] By name.
     */
    public function get_sources(): array {
        return $this->sources;
    }

    /**
     * One of the formats that courses can leave.
     *
     * @param string $format The name of the format.
     * @return source|null
     */
    public function get_source(string $format): ?source {
        return $this->sources[$format] ?? null;
    }

    /**
     * A format whose settings can be saved. That is any format from Moodle itself, and the ones the tool knows well.
     *
     * @param string $format The name of the format.
     * @return source|null
     */
    public function get_readable(string $format): ?source {
        return $this->get_source($format) ?? ($this->is_from_moodle($format) ? new source\plain($format) : null);
    }

    /**
     * One of the formats that courses can go to.
     *
     * @param string $format The name of the format.
     * @return target|null
     */
    public function get_target(string $format): ?target {
        return $this->targets[$format] ?? null;
    }

    /**
     * The format that courses go to when nobody chooses.
     *
     * @return target
     */
    public function get_default_target(): target {
        return reset($this->targets);
    }

    /**
     * Whether a format is part of Moodle.
     *
     * @param string $format The name of the format.
     * @return bool
     */
    public function is_from_moodle(string $format): bool {
        return in_array($format, \core_plugin_manager::standard_plugins_list('format') ?: [], true);
    }

    /**
     * The name of any format for people, also when its files are gone.
     *
     * @param string $format The name of the format.
     * @return string
     */
    public function get_name(string $format): string {
        $known = $this->sources[$format] ?? $this->targets[$format] ?? null;
        if ($known) {
            return $known->get_name();
        }
        if (get_string_manager()->string_exists('pluginname', 'format_' . $format)) {
            return get_string('pluginname', 'format_' . $format);
        }
        return $format;
    }

    /**
     * Whether a format is installed for an older Moodle than this one.
     *
     * @param string $format The name of the format.
     * @return bool
     */
    public function is_not_declared(string $format): bool {
        global $CFG;

        if ($this->is_from_moodle($format)) {
            return false;
        }
        $supported = \core_plugin_manager::instance()->get_plugin_info('format_' . $format)?->pluginsupported;
        return !empty($supported) && (int) end($supported) < (int) $CFG->branch;
    }
}
