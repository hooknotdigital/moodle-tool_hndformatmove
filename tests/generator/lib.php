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

use core_courseformat\base as course_format;
use tool_hndformatmove\local\run;

/**
 * Makes courses in Tiles for tests, also on a site without Tiles.
 *
 * It writes the rows and files that Tiles would have written.
 *
 * @package    tool_hndformatmove
 * @category   test
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tool_hndformatmove_generator extends component_generator_base {
    /** @var string The table of Tiles. */
    public const TABLE = 'format_tiles_tile_options';

    /** @var string The smallest picture that a browser can show. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @var array The settings that a new course in Tiles has. */
    public const OPTIONS = [
        'hiddensections' => '1',
        'coursedisplay' => '1',
        'defaulttileicon' => 'pie-chart',
        'basecolour' => '#1670CC',
        'courseusesubtiles' => '0',
        'usesubtilesseczero' => '0',
        'courseshowtileprogress' => '0',
        'displayfilterbar' => '0',
        'courseusebarforheadings' => '1',
    ];

    /** @var string[] Two of the colours that an administrator allows in a new Tiles. It takes no others from the form. */
    public const COLOURS = ['#1670CC', '#D13C3C'];

    /**
     * Make the table of Tiles when Tiles is not installed.
     */
    public function prepare_tiles(): void {
        global $DB;

        $manager = $DB->get_manager();
        // After it drops a temporary table, Moodle still has it in its list of tables until the list is read again.
        $DB->get_tables(false);
        if ($manager->table_exists(self::TABLE)) {
            return;
        }
        $table = new xmldb_table(self::TABLE);
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('optiontype', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL);
        $table->add_field('elementid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('optionvalue', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('courseelementtype', XMLDB_INDEX_UNIQUE, ['courseid', 'elementid', 'optiontype']);
        if (PHPUNIT_TEST) {
            $manager->create_temp_table($table);
            return;
        }
        // In a browser test other requests must see the table as well. With this version number the site looks as it does
        // when Tiles was installed and its files are gone.
        $manager->create_table($table);
        set_config('version', '2025010100', 'format_tiles');
        core_plugin_manager::reset_caches();
    }

    /**
     * Create a course in Tiles.
     *
     * @param array|stdClass $record The course. It can also have "options" (settings of Tiles by name; null leaves one out)
     *                               and "names" (names of the sections in order, or one text with commas between them).
     * @return stdClass The course record.
     */
    public function create_tiles_course(array|stdClass $record = []): stdClass {
        global $DB;

        $this->prepare_tiles();
        $record = (array) $record;
        $options = array_replace(self::OPTIONS, $record['options'] ?? []);
        $names = $record['names'] ?? [];
        $names = is_array($names) ? $names : array_map('trim', explode(',', $names));
        unset($record['options'], $record['names']);

        $course = $this->datagenerator->create_course(['format' => 'topics'] + $record + ['numsections' => max(3, count($names))]);
        foreach ($names as $place => $name) {
            $conditions = ['course' => $course->id, 'section' => $place + 1];
            $DB->set_field('course_sections', 'name', $name === '' ? null : $name, $conditions);
        }
        $this->set_options($course->id, 'tiles', array_filter($options, static fn($value) => $value !== null));
        $DB->delete_records('course_format_options', ['courseid' => $course->id, 'format' => 'topics']);
        $DB->set_field('course', 'format', 'tiles', ['id' => $course->id]);
        rebuild_course_cache($course->id, true);
        course_format::reset_course_cache($course->id);
        return get_course($course->id, false);
    }

    /**
     * Write settings of a course format straight into the database.
     *
     * @param int $courseid Which course.
     * @param string $format Which format.
     * @param array $options Name => value.
     * @param int $sectionid Which section, or 0 for the course.
     */
    public function set_options(int $courseid, string $format, array $options, int $sectionid = 0): void {
        global $DB;

        foreach ($options as $name => $value) {
            $row = ['courseid' => $courseid, 'format' => $format, 'sectionid' => $sectionid, 'name' => $name];
            $DB->delete_records('course_format_options', $row);
            $DB->insert_record('course_format_options', (object) ($row + ['value' => $value]));
        }
    }

    /**
     * Give a section a picture.
     *
     * @param array|stdClass $record Has courseid, section (its number) and optionally name, store ("table" or "old") and
     *                               withfile (0 leaves the file out).
     * @return stored_file|null
     */
    public function create_picture(array|stdClass $record): ?stored_file {
        $record = (array) $record + ['name' => 'photo.png', 'store' => 'table', 'withfile' => 1];
        $sectionid = $this->create_item($record, 1, 'tilephoto', $record['name']);
        return $record['withfile'] ? $this->create_file($record['courseid'], $sectionid, $record['name']) : null;
    }

    /**
     * Give a section an icon.
     *
     * @param array|stdClass $record Has courseid, section (its number) and optionally icon and store ("table" or "old").
     */
    public function create_icon(array|stdClass $record): void {
        $record = (array) $record + ['icon' => 'bell', 'store' => 'table'];
        $this->create_item($record, 3, 'tileicon', $record['icon']);
    }

    /**
     * Write a picture or an icon into one of the two stores of Tiles.
     *
     * @param array $record Has courseid, section and store.
     * @param int $type The type in the table.
     * @param string $name The name in the old store.
     * @param string $value What to store.
     * @return int The id of the section.
     */
    private function create_item(array $record, int $type, string $name, string $value): int {
        global $DB;

        $this->prepare_tiles();
        $courseid = (int) $record['courseid'];
        $sectionid = $this->get_section_id($courseid, (int) $record['section']);
        if ($record['store'] === 'old') {
            $this->set_options($courseid, 'tiles', [$name => $value], $sectionid);
        } else {
            $DB->insert_record(self::TABLE, (object) [
                'courseid' => $courseid,
                'optiontype' => $type,
                'elementid' => $sectionid,
                'optionvalue' => $value,
            ]);
        }
        return $sectionid;
    }

    /**
     * Get the id of a section.
     *
     * @param int $courseid Which course.
     * @param int $number The number of the section in its course.
     * @return int
     */
    public function get_section_id(int $courseid, int $number): int {
        global $DB;

        return (int) $DB->get_field('course_sections', 'id', ['course' => $courseid, 'section' => $number], MUST_EXIST);
    }

    /**
     * Store a picture where Tiles keeps them. Every name gives another content.
     *
     * @param int $courseid Which course.
     * @param int $sectionid Which section.
     * @param string $name The name of the file.
     * @return stored_file
     */
    public function create_file(int $courseid, int $sectionid, string $name): stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => context_course::instance($courseid)->id,
            'component' => 'format_tiles',
            'filearea' => 'tilephoto',
            'itemid' => $sectionid,
            'filepath' => '/tilephoto/',
            'filename' => $name,
            'userid' => get_admin()->id,
            'author' => 'Photo Author',
            'license' => 'cc-4.0',
        ], base64_decode(self::PNG) . $name);
    }

    /**
     * Add a block to a course and hide it on the main page, as somebody does with the eye there.
     *
     * @param array|stdClass $record Has courseid and block, the name of a kind of block.
     * @return int The id of the block.
     */
    public function create_hidden_block(array|stdClass $record): int {
        global $DB;

        $record = (array) $record;
        $contextid = context_course::instance($record['courseid'])->id;
        $block = $this->datagenerator->create_block($record['block'], [
            'parentcontextid' => $contextid,
            'pagetypepattern' => 'course-view-*',
            'defaultregion' => 'side-pre',
        ]);
        $DB->insert_record('block_positions', (object) [
            'blockinstanceid' => $block->id,
            'contextid' => $contextid,
            'pagetype' => 'course-view-tiles',
            'subpage' => '',
            'visible' => 0,
            'region' => $block->defaultregion,
            'weight' => $block->defaultweight,
        ]);
        return (int) $block->id;
    }

    /**
     * Queue the task with which Tiles moves pictures from its old store.
     *
     * @param array|stdClass $record Has courseid and optionally attempts, which is null or how many are left.
     * @return int The id of the task.
     */
    public function create_migration_task(array|stdClass $record): int {
        global $DB;

        $record = (array) $record + ['attempts' => 12];
        return $DB->insert_record('task_adhoc', (object) [
            'component' => 'format_tiles',
            'classname' => '\format_tiles\task\migrate_legacy_data',
            'nextruntime' => time() + DAYSECS,
            'customdata' => json_encode(['courseid' => (int) $record['courseid']]),
            'blocking' => 0,
            'timecreated' => time(),
            'attemptsavailable' => $record['attempts'],
        ]);
    }

    /**
     * Note a backup or a restore, as Moodle does while one is running.
     *
     * @param array|stdClass $record Fields of the table backup_controllers. The item id is needed.
     * @return int The id of the row.
     */
    public function create_backup_row(array|stdClass $record): int {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        return $DB->insert_record('backup_controllers', (object) ((array) $record + [
            'backupid' => md5(uniqid('', true)),
            'operation' => backup::OPERATION_BACKUP,
            'type' => backup::TYPE_1COURSE,
            'format' => backup::FORMAT_MOODLE,
            'interactive' => backup::INTERACTIVE_NO,
            'purpose' => backup::MODE_GENERAL,
            'userid' => get_admin()->id,
            'status' => backup::STATUS_EXECUTING,
            'execution' => backup::EXECUTION_INMEDIATE,
            'executiontime' => 0,
            'checksum' => md5(''),
            'timecreated' => time(),
            'timemodified' => time(),
            'progress' => 0,
            'controller' => '',
        ]));
    }

    /**
     * Create a finished or a stopped run, or a trial, without doing any work.
     *
     * @param array|stdClass $record Has courseids (a list) and optionally action, status, userid and state (of its courses).
     * @return run
     */
    public function create_run(array|stdClass $record): run {
        global $DB;

        $record = (array) $record + [
            'action' => run::MOVE,
            'status' => run::READY,
            'userid' => get_admin()->id,
            'state' => 'ready',
        ];
        $target = $record['action'] === run::MOVE ? 'topics' : null;
        $courses = array_fill_keys($record['courseids'], null);
        $run = run::create($record['action'], 'tiles', $target, $courses, $record['userid']);
        $DB->set_field(run::COURSES, 'status', $record['state'], ['runid' => $run->record->id]);
        $DB->set_field(run::TABLE, 'status', $record['status'], ['id' => $run->record->id]);
        return run::get($run->record->id);
    }
}
