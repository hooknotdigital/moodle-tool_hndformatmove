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

use tool_hndformatmove\move_testcase;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../move_testcase.php');

#[\PHPUnit\Framework\Attributes\CoversClass(copier::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(copy::class)]
/**
 * Tests of safe copies.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\local\copier
 * @covers \tool_hndformatmove\local\copy
 */
final class copier_test extends move_testcase {
    /**
     * Every row and file is in the copy, also what nothing shows.
     */
    public function test_keeps_every_row_and_file(): void {
        $course = $this->generator->create_tiles_course();
        $sectionid = $this->generator->get_section_id($course->id, 1);
        $photo = $this->generator->create_picture(['courseid' => $course->id, 'section' => 1, 'name' => 'ünïcode photo.png']);
        $unused = $this->generator->create_file($course->id, $sectionid, 'unused.png');
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 2]);
        $this->generator->set_options($course->id, 'tiles', ['tileoutcomeid' => '7'], $sectionid);

        $copy = (new copier())->take($course->id, $this->tiles);

        $this->assertSame(copy::COMPLETE, $copy->record->status);
        $this->assertSame([1, 1], [(int) $copy->record->pictures, (int) $copy->record->icons]);
        $count = count(\tool_hndformatmove_generator::OPTIONS) + 3;
        $this->assertCount($count, $copy->get_values());

        $files = [];
        foreach ($copy->get_files() as $file) {
            $files[$file->get_filename()] = $file;
        }
        $this->assertEqualsCanonicalizing(['ünïcode photo.png', 'unused.png'], array_keys($files));
        $this->assertSame($photo->get_content(), $files['ünïcode photo.png']->get_content());
        $this->assertSame($unused->get_contenthash(), $files['unused.png']->get_contenthash());
        $this->assertSame("/$sectionid/", $files['unused.png']->get_filepath());
        $this->assertNull($files['unused.png']->get_userid());
        $this->assertSame(['Photo Author', 'cc-4.0'], [$files['unused.png']->get_author(), $files['unused.png']->get_license()]);
    }

    /**
     * A picture that is only a link to a file elsewhere becomes a file of its own, and outlives the other one.
     */
    public function test_an_alias_becomes_a_real_file(): void {
        global $CFG;

        require_once($CFG->dirroot . '/repository/lib.php');
        $course = $this->generator->create_tiles_course();
        $sectionid = $this->generator->get_section_id($course->id, 1);
        $storage = get_file_storage();
        $place = [
            'contextid' => \context_user::instance(get_admin()->id)->id,
            'component' => 'user',
            'filearea' => 'private',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'original.png',
        ];
        $original = $storage->create_file_from_string($place, 'The content of the picture');
        $repositories = \repository::get_instances(['type' => 'user']);
        $alias = $storage->create_file_from_reference([
            'contextid' => \context_course::instance($course->id)->id,
            'component' => 'format_tiles',
            'filearea' => 'tilephoto',
            'itemid' => $sectionid,
            'filepath' => '/tilephoto/',
            'filename' => 'alias.png',
            'author' => 'Photo Author',
            'license' => 'cc-4.0',
        ], reset($repositories)->id, $storage->pack_reference($place));
        $this->assertTrue($alias->is_external_file());

        $copy = (new copier())->take($course->id, $this->tiles);
        $original->delete();
        [$file] = $copy->get_files();
        $this->assertFalse($file->is_external_file());
        $this->assertSame('The content of the picture', $file->get_content());
        $this->assertSame(["/$sectionid/", 'alias.png'], [$file->get_filepath(), $file->get_filename()]);
        $this->assertSame(['Photo Author', 'cc-4.0'], [$file->get_author(), $file->get_license()]);
    }

    /**
     * Taking a copy changes nothing in the course.
     */
    public function test_leaves_the_course_alone(): void {
        $course = $this->generator->create_tiles_course();
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
        $before = [$this->get_items($course->id), $this->get_options($course->id, 'tiles'), get_course($course->id)];

        (new copier())->take($course->id, $this->tiles);
        $this->assertEquals(
            $before,
            [$this->get_items($course->id), $this->get_options($course->id, 'tiles'), get_course($course->id)]
        );
    }

    /**
     * The same content gives no second copy, and a small change does.
     */
    public function test_a_new_copy_only_when_something_changed(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 2, 'icon' => 'bell']);
        $copier = new copier();
        $first = $copier->take($course->id, $this->tiles);
        $files = $DB->count_records('files', ['component' => 'tool_hndformatmove']);

        $this->assertSame($first->record->id, $copier->take($course->id, $this->tiles)->record->id);
        $this->assertSame(1, $DB->count_records(copy::TABLE));
        $this->assertSame($files, $DB->count_records('files', ['component' => 'tool_hndformatmove']));

        $DB->set_field(\tool_hndformatmove_generator::TABLE, 'optionvalue', 'book', ['courseid' => $course->id, 'optiontype' => 3]);
        $second = $copier->take($course->id, $this->tiles);
        $this->assertNotSame($first->record->id, $second->record->id);
        $this->assertSame($second->record->id, copy::get_newest($course->id, 'tiles')->record->id);
    }

    /**
     * A copy that does not match what was read is thrown away as a whole.
     */
    public function test_a_failed_copy_leaves_nothing_behind(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
        $copier = new class () extends copier {
            #[\Override]
            protected function copy_files(copy $copy, source $source): array {
                return parent::copy_files($copy, $source) + ['/1/lost.png' => sha1('lost')];
            }
        };
        try {
            $copier->take($course->id, $this->tiles);
            $this->fail('The copy was accepted.');
        } catch (\moodle_exception $error) {
            $this->assertSame('reason_copyfailed', $error->errorcode);
            $DB->force_transaction_rollback();
        }
        $this->assertSame(0, $DB->count_records(copy::TABLE));
        $this->assertSame(0, $DB->count_records(copy::VALUES));
        $this->assertSame(0, $DB->count_records('files', ['component' => 'tool_hndformatmove']));
    }

    /**
     * What a worker left unfinished goes when the next copy is taken.
     */
    public function test_an_unfinished_copy_is_cleared_away(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $DB->insert_record(copy::TABLE, (object) [
            'courseid' => $course->id,
            'sourceformat' => 'tiles',
            'status' => copy::WRITING,
            'timecreated' => time(),
        ]);
        $this->assertNull(copy::get_newest($course->id, 'tiles'));

        $copy = (new copier())->take($course->id, $this->tiles);
        $this->assertSame([$copy->record->id], array_map(
            static fn($record) => $record->id,
            array_values($DB->get_records(copy::TABLE))
        ));
    }

    /**
     * Deleting one section leaves the others, and a row for an activity with the same number.
     */
    public function test_delete_section_takes_only_that_section(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $first = $this->generator->get_section_id($course->id, 1);
        $second = $this->generator->get_section_id($course->id, 2);
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 2]);
        $this->generator->set_options($course->id, 'tiles', ['tileoutcomeid' => '7'], $first);
        $DB->insert_record(\tool_hndformatmove_generator::TABLE, (object) [
            'courseid' => $course->id,
            'optiontype' => 9,
            'elementid' => $first,
            'optionvalue' => 'for an activity',
        ]);
        $copy = (new copier())->take($course->id, $this->tiles);

        $copy->delete_section($first);
        $left = [];
        foreach ($copy->get_values() as $value) {
            if ($value->sectionid) {
                $left[] = [(int) $value->sectionid, $value->name];
            }
        }
        $this->assertEqualsCanonicalizing([[$second, '3'], [$first, '9']], $left);
        $this->assertSame([], $copy->get_files());
        $this->assertSame([0, 1], [$copy->record->pictures, $copy->record->icons]);
    }

    /**
     * Nothing of a deleted copy is left, and the pictures of the course stay.
     */
    public function test_delete_takes_rows_and_files(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
        $copy = (new copier())->take($course->id, $this->tiles);
        $copy->delete();

        $this->assertNull(copy::get($copy->record->id));
        $this->assertSame(0, $DB->count_records(copy::VALUES));
        $this->assertSame(0, $DB->count_records('files', ['component' => 'tool_hndformatmove']));
        $this->assertSame(1, $DB->count_records('files', ['component' => 'format_tiles', 'filename' => 'photo.png']));
    }
}
