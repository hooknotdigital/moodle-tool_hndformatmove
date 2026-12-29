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

use tool_hndformatmove\local\copier;
use tool_hndformatmove\local\copy;
use tool_hndformatmove\local\fault;
use tool_hndformatmove\local\formats;
use tool_hndformatmove\move_testcase;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../move_testcase.php');

#[\PHPUnit\Framework\Attributes\CoversClass(tiles::class)]
/**
 * Tests of what the tool reads from Tiles, and puts back.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\local\source\tiles
 */
final class tiles_test extends move_testcase {
    /**
     * Make a folder that looks like the one of Tiles.
     *
     * @param array $files Path => content.
     * @return string
     */
    private function make_directory(array $files): string {
        $directory = make_request_directory();
        foreach ($files as $path => $content) {
            make_writable_directory(dirname("$directory/$path"));
            file_put_contents("$directory/$path", $content);
        }
        return $directory;
    }

    /**
     * List the faults in short.
     *
     * @return array Fault => when and where.
     */
    private function list_faults(): array {
        $faults = [];
        foreach ($this->tiles->get_faults() as $fault) {
            $faults[$fault->key] = [$fault->when, $fault->where];
        }
        return $faults;
    }

    /**
     * Faults are found in the files of the format, for this Moodle and for a later one.
     */
    public function test_finds_faults_in_the_files(): void {
        set_config('modalmodules', 'page', 'format_tiles');
        $this->tiles->directory = $this->make_directory([
            'amd/src/course_mod_modal.js' => 'define(["core/modal_factory"], function() {});',
            'amd/src/edit_icon_picker.js' => 'require(["core/modal_factory"]);',
            'classes/local/dynamic_styles.php' => '<?php $m = new \Mustache_Engine();',
        ]);
        $this->assertSame([
            'activitywindow' => [fault::AHEAD, 'amd/src/course_mod_modal.js'],
            'picker' => [fault::AHEAD, 'amd/src/edit_icon_picker.js'],
        ], $this->list_faults());

        $this->tiles->hasmodalfactory = false;
        $this->tiles->hasmustachealias = false;
        $this->assertSame([
            'activitywindow' => [fault::NOW, 'amd/src/course_mod_modal.js'],
            'picker' => [fault::NOW, 'amd/src/edit_icon_picker.js'],
            'pagestops' => [fault::NOW, 'classes/local/dynamic_styles.php'],
        ], $this->list_faults());
    }

    /**
     * When nothing opens in a window by the settings of Tiles, a broken window is no fault.
     */
    public function test_the_window_counts_only_when_it_is_used(): void {
        $this->tiles->hasmodalfactory = false;
        $this->tiles->directory = $this->make_directory(['amd/src/course_mod_modal.js' => 'core/modal_factory']);
        set_config('modalmodules', '', 'format_tiles');
        set_config('modalresources', '', 'format_tiles');
        $this->assertSame([], $this->list_faults());

        set_config('modalresources', 'pdf', 'format_tiles');
        $this->assertArrayHasKey('activitywindow', $this->list_faults());
    }

    /**
     * The built script is read only when there is no source.
     */
    public function test_reads_the_built_script_without_the_source(): void {
        $built = ['amd/build/edit_icon_picker.min.js' => 'core/modal_factory'];
        $this->tiles->directory = $this->make_directory($built);
        $this->assertSame(['picker' => [fault::AHEAD, 'amd/build/edit_icon_picker.min.js']], $this->list_faults());

        $this->tiles->directory = $this->make_directory($built + ['amd/src/edit_icon_picker.js' => 'core/modal']);
        $this->assertSame([], $this->list_faults());
    }

    /**
     * Without any files there is nothing to find.
     */
    public function test_no_faults_without_files(): void {
        $this->tiles->directory = null;
        $this->tiles->hasmodalfactory = false;
        $this->tiles->hasmustachealias = false;
        $this->assertSame([], $this->list_faults());
    }

    /**
     * For each section one rule decides what it shows, and the count, the page of a copy and the return all follow it.
     */
    public function test_one_rule_decides_between_the_two_stores(): void {
        $course = $this->generator->create_tiles_course(['numsections' => 6]);
        $id = fn($number) => $this->generator->get_section_id($course->id, $number);
        // Section 1: an icon in the table is newer than a picture in the old store.
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 1, 'icon' => 'new']);
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1, 'store' => 'old', 'name' => 'old.png']);
        // Section 2: only the old store, with a picture and an icon.
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 2, 'store' => 'old', 'name' => 'two.png']);
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 2, 'store' => 'old', 'icon' => 'two']);
        // Section 3: the file of the picture is gone, and there is an icon.
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 3, 'withfile' => 0]);
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 3, 'icon' => 'three']);
        // Section 4: the file of the picture is gone, and there is nothing else.
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 4, 'withfile' => 0]);
        // Section 5: a file that nothing names.
        $this->generator->create_file($course->id, $id(5), 'unused.png');

        $expected = [
            $id(1) => ['icon', 'new', false],
            $id(2) => ['picture', 'two.png', false],
            $id(3) => ['icon', 'three', true],
            $id(4) => ['none', '', true],
        ];
        $copy = (new copier())->take($course->id, $this->tiles);
        $described = array_map(static fn($item) => [$item->type, $item->value, $item->missing], $this->tiles->describe($copy));
        ksort($described);
        $this->assertSame($expected, $described);

        $counts = $this->tiles->count_items([$course->id])[$course->id];
        $this->assertSame([1, 2, 2], [$counts->pictures, $counts->icons, $counts->missing]);
        $this->assertSame([1, 2], [(int) $copy->record->pictures, (int) $copy->record->icons]);

        global $DB;
        $DB->delete_records(\tool_hndformatmove_generator::TABLE, ['courseid' => $course->id]);
        get_file_storage()->delete_area_files(\context_course::instance($course->id)->id, 'format_tiles');
        $this->tiles->put_back($course->id, $copy);
        $this->assertSame(
            [$id(1) . ':3' => 'new', $id(2) . ':1' => 'two.png', $id(3) . ':3' => 'three'],
            $this->get_items($course->id)
        );
    }

    /**
     * What is in the course now is newer than the copy, and no section gets a picture and an icon.
     */
    public function test_put_back_leaves_newer_items_alone(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $sectionid = $this->generator->get_section_id($course->id, 1);
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
        $copy = (new copier())->take($course->id, $this->tiles);
        $DB->delete_records(\tool_hndformatmove_generator::TABLE, ['courseid' => $course->id]);
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 1, 'icon' => 'newer']);

        $this->tiles->put_back($course->id, $copy);
        $this->assertSame(["$sectionid:3" => 'newer'], $this->get_items($course->id));
    }

    /**
     * Nothing goes back to a section that is gone.
     */
    public function test_put_back_passes_over_deleted_sections(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 3]);
        $copy = (new copier())->take($course->id, $this->tiles);
        $sectionid = $this->generator->get_section_id($course->id, 3);
        $DB->delete_records('course_sections', ['id' => $sectionid]);
        $DB->delete_records(\tool_hndformatmove_generator::TABLE, ['courseid' => $course->id]);
        $contextid = \context_course::instance($course->id)->id;
        get_file_storage()->delete_area_files($contextid, 'format_tiles');

        $this->tiles->put_back($course->id, $copy);
        $this->assertSame([], $this->get_items($course->id));
        $this->assertSame([], get_file_storage()->get_area_files($contextid, 'format_tiles', 'tilephoto', false, 'id', false));
    }

    /**
     * A task that will still run holds a course. One without attempts, or without the files of Tiles, does not.
     */
    public function test_tells_waiting_from_stuck_migrations(): void {
        [$waiting, $forever, $stuck, $none] = array_map(
            fn() => (int) $this->generator->create_tiles_course()->id,
            range(1, 4)
        );
        $this->generator->create_migration_task(['courseid' => $waiting]);
        $this->generator->create_migration_task(['courseid' => $forever, 'attempts' => null]);
        $this->generator->create_migration_task(['courseid' => $stuck, 'attempts' => 0]);
        $all = [$waiting, $forever, $stuck, $none];
        $this->assertSame(['waiting' => [$waiting, $forever], 'stuck' => [$stuck]], $this->tiles->get_migrations($all));

        $this->tiles->directory = null;
        $this->assertSame(['waiting' => [], 'stuck' => [$waiting, $forever, $stuck]], $this->tiles->get_migrations($all));
    }

    /**
     * Without its table, as after an uninstall, the old store is still read and nothing stops.
     */
    public function test_works_without_the_table(): void {
        global $DB;

        if (get_config('format_tiles', 'version')) {
            $this->markTestSkipped('Tiles is installed here, so its table stays.');
        }
        $course = $this->generator->create_tiles_course();
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 1, 'store' => 'old']);
        $DB->get_manager()->drop_table(new \xmldb_table(\tool_hndformatmove_generator::TABLE));
        // Moodle keeps a dropped temporary table in its list of tables until the list is read again.
        $DB->get_tables(false);

        $this->assertSame(1, $this->tiles->count_items([$course->id])[$course->id]->icons);
        $copy = (new copier())->take($course->id, $this->tiles);
        $this->assertSame(1, (int) $copy->record->icons);
        $this->assertFalse($this->tiles->handles_option('tileicon'));
        $this->tiles->put_back($course->id, $copy);
    }

    /**
     * The real reader finds out by itself whether Tiles can be used.
     */
    public function test_notices_that_tiles_is_not_there(): void {
        if (get_config('format_tiles', 'version')) {
            $this->markTestSkipped('Tiles is installed here.');
        }
        $tiles = new tiles();
        $this->assertFalse($tiles->are_files_present());
        $this->assertSame('sourcefilesmissing', $tiles->is_ready_for_return());
        $this->assertSame([], $tiles->get_faults());
    }

    /**
     * Any format of Moodle itself can be saved, and an unknown one cannot.
     */
    public function test_formats_of_moodle_can_be_saved(): void {
        $formats = formats::instance();
        $this->assertSame($this->tiles, $formats->get_readable('tiles'));
        $this->assertSame('weeks', $formats->get_readable('weeks')->get_format());
        $this->assertNull($formats->get_source('weeks'));
        $this->assertNull($formats->get_readable('somebodyelses'));

        $course = $this->getDataGenerator()->create_course(['format' => 'weeks']);
        $copy = (new copier())->take($course->id, $formats->get_readable('weeks'));
        $this->assertSame(copy::COMPLETE, $copy->record->status);
        $this->assertNotEmpty($copy->get_values());
    }
}
