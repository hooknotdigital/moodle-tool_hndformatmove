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
use tool_hndformatmove\local\fault;

/**
 * Tiles. It keeps pictures and icons in a table of its own, and in older versions among the ordinary options.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tiles extends plain {
    /** @var string The table of the format. */
    private const TABLE = 'format_tiles_tile_options';

    /** @var int The type of a row in that table which names a picture. */
    private const PICTURE = 1;

    /** @var int The type of a row in that table which names an icon. */
    private const ICON = 3;

    /** @var array Names in the old store => type in the table. */
    private const OLDNAMES = ['tilephoto' => self::PICTURE, 'tileicon' => self::ICON];

    /** @var string The component that owns the original files. */
    private const COMPONENT = 'format_tiles';

    /** @var string The file area of the pictures. */
    private const AREA = 'tilephoto';

    /** @var string The background task that moves pictures from the old store to the table. */
    private const MIGRATION = '\format_tiles\task\migrate_legacy_data';

    /** @var int The most that is read of one file of the format, in bytes. */
    private const READLIMIT = 512000;

    /**
     * Name the format.
     */
    public function __construct() {
        parent::__construct('tiles');
    }

    #[\Override]
    public function get_name(): string {
        return get_string('source_tiles', 'tool_hndformatmove');
    }

    #[\Override]
    public function get_faults(): array {
        $faults = [];
        $removed = $this->has_modal_factory() ? fault::AHEAD : fault::NOW;
        $opens = get_config(self::COMPONENT, 'modalmodules') || get_config(self::COMPONENT, 'modalresources');
        if ($opens && $where = $this->find_in_script('course_mod_modal', 'core/modal_factory')) {
            $faults[] = new fault('activitywindow', $removed, $where);
        }
        if ($where = $this->find_in_script('edit_icon_picker', 'core/modal_factory')) {
            $faults[] = new fault('picker', $removed, $where);
        }
        $styles = 'classes/local/dynamic_styles.php';
        if (!$this->has_mustache_alias() && $this->find_in_file($styles, '\Mustache_Engine')) {
            $faults[] = new fault('pagestops', fault::NOW, $styles);
        }
        return $faults;
    }

    /**
     * Whether this Moodle still has the script that the format uses to open windows.
     *
     * @return bool
     */
    protected function has_modal_factory(): bool {
        global $CFG;

        return file_exists($CFG->libdir . '/amd/src/modal_factory.js');
    }

    /**
     * Whether the old name of the template class can be used here.
     *
     * @return bool
     */
    protected function has_mustache_alias(): bool {
        return class_exists('\Mustache_Engine');
    }

    /**
     * Look for a text in a script of the format, or in its built file when the source is not there.
     *
     * @param string $name The name of the script.
     * @param string $text What to look for.
     * @return string|null The file that has it.
     */
    private function find_in_script(string $name, string $text): ?string {
        $directory = $this->get_directory();
        foreach (["amd/src/$name.js", "amd/build/$name.min.js"] as $file) {
            if ($directory !== null && file_exists("$directory/$file")) {
                return $this->find_in_file($file, $text) ? $file : null;
            }
        }
        return null;
    }

    /**
     * Look for a text in a file of the format. The file is read and never run.
     *
     * @param string $file The path inside the format.
     * @param string $text What to look for.
     * @return bool
     */
    private function find_in_file(string $file, string $text): bool {
        $path = $this->get_directory() . '/' . $file;
        return $this->get_directory() !== null && is_readable($path)
            && str_contains((string) file_get_contents($path, false, null, 0, self::READLIMIT), $text);
    }

    /**
     * Whether the table of the format is there. It goes when the format is uninstalled.
     *
     * @return bool
     */
    private function has_table(): bool {
        global $DB;

        return $DB->get_manager()->table_exists(self::TABLE);
    }

    #[\Override]
    public function count_items(array $courseids): array {
        global $DB;

        if (!$courseids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $table = [];
        if ($this->has_table()) {
            $rows = $DB->get_recordset_sql(
                "SELECT t.id, t.courseid, t.elementid, t.optiontype, t.optionvalue
                   FROM {" . self::TABLE . "} t
                   JOIN {course_sections} cs ON cs.id = t.elementid AND cs.course = t.courseid
                  WHERE t.courseid $insql AND t.optiontype IN (:picture, :icon)",
                $params + ['picture' => self::PICTURE, 'icon' => self::ICON]
            );
            foreach ($rows as $row) {
                $table[$row->courseid][$row->elementid][$row->optiontype] = $row->optionvalue;
            }
            $rows->close();
        }

        $old = [];
        [$namesql, $nameparams] = $DB->get_in_or_equal(array_keys(self::OLDNAMES), SQL_PARAMS_NAMED, 'name');
        $rows = $DB->get_recordset_sql(
            "SELECT o.id, o.courseid, o.sectionid, o.name, o.value
               FROM {course_format_options} o
               JOIN {course_sections} cs ON cs.id = o.sectionid AND cs.course = o.courseid
              WHERE o.courseid $insql AND o.format = :format AND o.name $namesql",
            $params + $nameparams + ['format' => $this->format]
        );
        foreach ($rows as $row) {
            if ((string) $row->value !== '') {
                $old[$row->courseid][$row->sectionid][self::OLDNAMES[$row->name]] = $row->value;
            }
        }
        $rows->close();

        $files = [];
        $rows = $DB->get_recordset_sql(
            "SELECT f.id, ctx.instanceid, f.itemid, f.filename
               FROM {files} f
               JOIN {context} ctx ON ctx.id = f.contextid AND ctx.contextlevel = :level
              WHERE ctx.instanceid $insql AND f.component = :component AND f.filearea = :area AND f.filesize > 0",
            $params + ['level' => CONTEXT_COURSE, 'component' => self::COMPONENT, 'area' => self::AREA]
        );
        foreach ($rows as $row) {
            $files[$row->instanceid][$row->itemid][$row->filename] = true;
        }
        $rows->close();

        $counts = [];
        foreach (array_unique([...array_keys($table), ...array_keys($old)]) as $courseid) {
            $shown = $this->choose($table[$courseid] ?? [], $old[$courseid] ?? [], $files[$courseid] ?? []);
            $counts[$courseid] = (object) [
                'pictures' => count(array_filter($shown, static fn($item) => $item->type === 'picture')),
                'icons' => count(array_filter($shown, static fn($item) => $item->type === 'icon')),
                'missing' => count(array_filter($shown, static fn($item) => $item->missing)),
                'oldstore' => (bool) array_diff_key($old[$courseid] ?? [], $table[$courseid] ?? []),
            ];
        }
        return $counts;
    }

    /**
     * Decide what each tile shows. A section with a row in the table uses only the table. Any other section uses the old
     * store. In both, a picture whose file is there comes before an icon.
     *
     * @param array $table Section id => type => value, from the table.
     * @param array $old The same from the old store.
     * @param array $files Section id => file name => anything, for the files that exist.
     * @return array Section id => object with type (picture, icon or none), value and missing.
     */
    private function choose(array $table, array $old, array $files): array {
        $shown = [];
        foreach ($table + $old as $sectionid => $values) {
            $picture = $values[self::PICTURE] ?? '';
            $found = $picture !== '' && isset($files[$sectionid][$picture]);
            $icon = $values[self::ICON] ?? '';
            $shown[$sectionid] = (object) [
                'type' => $found ? 'picture' : ($icon !== '' ? 'icon' : 'none'),
                'value' => $found ? $picture : $icon,
                'missing' => $picture !== '' && !$found,
            ];
        }
        return $shown;
    }

    #[\Override]
    public function get_items_condition(string $course): array {
        global $DB;

        [$namesql, $params] = $DB->get_in_or_equal(array_keys(self::OLDNAMES), SQL_PARAMS_NAMED, 'itemname');
        $conditions = ["EXISTS (SELECT 1
                                  FROM {course_format_options} io
                                  JOIN {course_sections} ios ON ios.id = io.sectionid AND ios.course = io.courseid
                                 WHERE io.courseid = $course.id AND io.format = :itemformat AND io.name $namesql
                                       AND " . $DB->sql_isnotempty('course_format_options', 'io.value', true, true) . ")"];
        $params['itemformat'] = $this->format;
        if ($this->has_table()) {
            $conditions[] = "EXISTS (SELECT 1
                                       FROM {" . self::TABLE . "} it
                                       JOIN {course_sections} its ON its.id = it.elementid AND its.course = it.courseid
                                      WHERE it.courseid = $course.id AND it.optiontype IN (:itempicture, :itemicon))";
            $params += ['itempicture' => self::PICTURE, 'itemicon' => self::ICON];
        }
        $params['itemcourseformat'] = $this->format;
        return ["$course.format = :itemcourseformat AND (" . implode(' OR ', $conditions) . ')', $params];
    }

    #[\Override]
    public function get_migrations(array $courseids): array {
        global $DB;

        $found = ['waiting' => [], 'stuck' => []];
        // Core can only give the task itself when the class is there, so the table is read directly.
        $rows = $DB->get_recordset('task_adhoc', ['classname' => self::MIGRATION], 'id', 'id, customdata, attemptsavailable');
        $wanted = array_flip($courseids);
        foreach ($rows as $row) {
            $courseid = (int) (json_decode((string) $row->customdata)?->courseid ?? 0);
            if (!isset($wanted[$courseid])) {
                continue;
            }
            $willrun = $this->are_files_present() && ($row->attemptsavailable === null || $row->attemptsavailable > 0);
            $found[$willrun ? 'waiting' : 'stuck'][] = $courseid;
        }
        $rows->close();
        return ['waiting' => $found['waiting'], 'stuck' => array_values(array_diff($found['stuck'], $found['waiting']))];
    }

    #[\Override]
    public function get_file_areas(): array {
        return [self::AREA => '/tilephoto/'];
    }

    #[\Override]
    public function read_values(int $courseid): array {
        global $DB;

        $values = parent::read_values($courseid);
        if ($this->has_table()) {
            $rows = $DB->get_records(self::TABLE, ['courseid' => $courseid], 'id');
            foreach ($rows as $row) {
                $values[] = (object) [
                    'store' => copy::STORE_OWN,
                    'sectionid' => (int) $row->elementid,
                    'name' => (string) $row->optiontype,
                    'value' => $row->optionvalue,
                ];
            }
        }
        return $values;
    }

    #[\Override]
    public function get_section_names(): array {
        return [(string) self::PICTURE, (string) self::ICON];
    }

    #[\Override]
    public function handles_option(string $name): bool {
        return isset(self::OLDNAMES[$name]) && $this->has_table();
    }

    #[\Override]
    public function check_return(array $courseids): array {
        global $DB;

        if (!$courseids) {
            return [];
        }
        // The format shows the first section again when a course enters it.
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $hidden = $DB->get_records_select_menu(
            'course_sections',
            "course $insql AND section = 0 AND visible = 0",
            $params,
            '',
            'course, id'
        );
        return array_fill_keys(array_keys($hidden), 'firstsectionhidden');
    }

    #[\Override]
    public function put_back(int $courseid, copy $copy): void {
        global $DB;

        $sections = $DB->get_records_menu('course_sections', ['course' => $courseid], '', 'id, section');
        $files = get_file_storage();
        $contextid = \context_course::instance($courseid)->id;
        foreach ($copy->get_files() as $file) {
            $sectionid = (int) trim($file->get_filepath(), '/');
            $place = [$contextid, self::COMPONENT, self::AREA, $sectionid, '/tilephoto/', $file->get_filename()];
            if (isset($sections[$sectionid]) && !$files->file_exists(...$place)) {
                $files->create_file_from_storedfile(
                    array_combine(['contextid', 'component', 'filearea', 'itemid', 'filepath', 'filename'], $place),
                    $file
                );
            }
        }

        if ($this->has_table()) {
            [$insql, $params] = $DB->get_in_or_equal([self::PICTURE, self::ICON], SQL_PARAMS_NAMED);
            $present = $DB->get_records_select_menu(
                self::TABLE,
                "courseid = :courseid AND optiontype $insql",
                $params + ['courseid' => $courseid],
                '',
                'id, elementid'
            );
            // A row that is there is newer than the copy, so it stays.
            $wanted = array_diff_key($this->describe($copy), array_flip($present));
            foreach (array_intersect_key($wanted, $sections) as $sectionid => $item) {
                if ($item->type === 'none') {
                    continue;
                }
                $DB->insert_record(self::TABLE, (object) [
                    'courseid' => $courseid,
                    'optiontype' => $item->type === 'picture' ? self::PICTURE : self::ICON,
                    'elementid' => $sectionid,
                    'optionvalue' => $item->value,
                ]);
            }
        }
    }

    #[\Override]
    public function clear_caches(int $courseid): void {
        $class = '\format_tiles\local\format_option';
        if (method_exists($class, 'clear_caches_course')) {
            $class::clear_caches_course($courseid);
            return;
        }
        // Older versions of the format do not have these stores, and core refuses to empty one that does not exist.
        foreach (['formatoptions', 'formatoptionelementids'] as $area) {
            if (\core_cache\config::instance()->get_definition_by_id(self::COMPONENT . '/' . $area)) {
                \cache_helper::purge_by_definition(self::COMPONENT, $area);
            }
        }
    }

    #[\Override]
    public function describe(copy $copy): array {
        $table = [];
        $old = [];
        foreach ($copy->get_values() as $value) {
            if ($value->store === copy::STORE_OWN && in_array((int) $value->name, [self::PICTURE, self::ICON], true)) {
                $table[$value->sectionid][(int) $value->name] = $value->value;
                continue;
            }
            $isold = $value->store === copy::STORE_CORE && isset(self::OLDNAMES[$value->name]);
            if ($isold && $value->sectionid && (string) $value->value !== '') {
                $old[$value->sectionid][self::OLDNAMES[$value->name]] = $value->value;
            }
        }
        $files = [];
        foreach ($copy->get_files() as $file) {
            $files[(int) trim($file->get_filepath(), '/')][$file->get_filename()] = true;
        }
        return $this->choose($table, $old, $files);
    }
}
