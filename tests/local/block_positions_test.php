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

#[\PHPUnit\Framework\Attributes\CoversClass(block_positions::class)]
/**
 * Tests of hidden and moved blocks when courses change format.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\local\block_positions
 */
final class block_positions_test extends move_testcase {
    /**
     * Create a course with one block.
     *
     * @return array The course and the id of the block.
     */
    private function create_course_with_block(): array {
        $course = $this->generator->create_tiles_course();
        $block = $this->getDataGenerator()->create_block('online_users', [
            'parentcontextid' => \context_course::instance($course->id)->id,
            'pagetypepattern' => 'course-view-*',
            'defaultregion' => 'side-pre',
            'defaultweight' => 2,
        ]);
        return [$course, (int) $block->id];
    }

    /**
     * Hide, show or move a block on the pages of one format.
     *
     * @param int $courseid Which course.
     * @param int $blockid Which block.
     * @param string $pagetype The type of the page.
     * @param int $visible Whether it shows.
     * @param int $weight Its place.
     * @return int The id of the position.
     */
    private function place(int $courseid, int $blockid, string $pagetype, int $visible, int $weight = 2): int {
        global $DB;

        $contextid = \context_course::instance($courseid)->id;
        $where = ['blockinstanceid' => $blockid, 'contextid' => $contextid, 'pagetype' => $pagetype, 'subpage' => ''];
        $fields = ['visible' => $visible, 'region' => 'side-pre', 'weight' => $weight];
        $id = $DB->get_field('block_positions', 'id', $where);
        if ($id) {
            $DB->update_record('block_positions', (object) (['id' => $id] + $fields));
            return $id;
        }
        return $DB->insert_record('block_positions', (object) ($where + $fields));
    }

    /**
     * Read the positions of a block.
     *
     * @param int $blockid Which block.
     * @return array Type of page => visible and weight.
     */
    private function read(int $blockid): array {
        global $DB;

        $positions = [];
        foreach ($DB->get_records('block_positions', ['blockinstanceid' => $blockid], 'pagetype') as $row) {
            $positions[$row->pagetype] = [(int) $row->visible, (int) $row->weight];
        }
        ksort($positions);
        return $positions;
    }

    /**
     * A hidden block stays hidden after the move, on both kinds of page, and nothing extra is left after going back.
     */
    public function test_a_hidden_block_stays_hidden(): void {
        [$course, $blockid] = $this->create_course_with_block();
        $this->place($course->id, $blockid, 'course-view-tiles', 0);
        $before = $this->read($blockid);

        $run = $this->move($course->id);
        $moved = ['course-view-section-topics' => [0, 2], 'course-view-tiles' => [0, 2], 'course-view-topics' => [0, 2]];
        $this->assertSame($moved, $this->read($blockid));

        // What the move itself hid is no change that somebody made.
        $trial = (new controller())->try_back($run->record->id);
        $this->assertSame([], $this->get_changes($trial, $course->id));
        $this->finish($trial);
        $this->assertSame($before, $this->read($blockid));

        $this->move($course->id);
        $this->assertSame($moved, $this->read($blockid));
    }

    /**
     * Learners do not get to see a hidden block on any page of the course, however long the way was.
     */
    public function test_learners_do_not_see_a_hidden_block_on_section_pages(): void {
        [$course, $blockid] = $this->create_course_with_block();
        $this->place($course->id, $blockid, 'course-view-tiles', 0);
        $this->setUser($this->getDataGenerator()->create_and_enrol($course));
        $this->assertFalse($this->is_shown($course->id, $blockid, 'course-view-tiles'));
        $sees = $this->is_shown($course->id, $blockid, 'course-view-section-tiles');

        $this->setAdminUser();
        $run = $this->move($course->id);
        $this->assertFalse($this->is_shown($course->id, $blockid, 'course-view-topics'));
        $this->assertFalse($this->is_shown($course->id, $blockid, 'course-view-section-topics'));

        $this->go_back($run);
        $this->assertFalse($this->is_shown($course->id, $blockid, 'course-view-tiles'));
        $this->assertSame($sees, $this->is_shown($course->id, $blockid, 'course-view-section-tiles'));

        $this->move($course->id);
        $this->assertFalse($this->is_shown($course->id, $blockid, 'course-view-topics'));
        $this->assertFalse($this->is_shown($course->id, $blockid, 'course-view-section-topics'));
    }

    /**
     * Ask Moodle whether a page shows a block to people who are not editing.
     *
     * @param int $courseid Which course.
     * @param int $blockid Which block.
     * @param string $pagetype The type of the page.
     * @return bool
     */
    private function is_shown(int $courseid, int $blockid, string $pagetype): bool {
        $page = new \moodle_page();
        $page->set_context(\context_course::instance($courseid));
        $page->set_pagetype($pagetype);
        $page->blocks->add_region('side-pre', false);
        $page->blocks->set_default_region('side-pre');
        $page->blocks->load_blocks(false);
        $shown = array_map(static fn($block) => $block->instance->id, $page->blocks->get_blocks_for_region('side-pre'));
        return in_array($blockid, $shown);
    }

    /**
     * A block without a position needs none after the move.
     */
    public function test_a_block_in_its_own_place_needs_nothing(): void {
        [$course, $blockid] = $this->create_course_with_block();
        $this->move($course->id);
        $this->assertSame([], $this->read($blockid));
    }

    /**
     * A course that was in Custom sections long ago still has positions from then. They are used, and come back.
     */
    public function test_old_positions_of_the_new_format_come_back(): void {
        [$course, $blockid] = $this->create_course_with_block();
        $this->place($course->id, $blockid, 'course-view-topics', 0, 7);
        $this->place($course->id, $blockid, 'course-view-tiles', 1, 3);
        $before = $this->read($blockid);

        $run = $this->move($course->id);
        $this->assertSame([1, 3], $this->read($blockid)['course-view-topics']);
        $this->go_back($run);
        $this->assertSame($before, $this->read($blockid));
    }

    /**
     * A block that is shown in Tiles without a position must also show when an old position hides it.
     */
    public function test_an_old_position_does_not_hide_a_block(): void {
        [$course, $blockid] = $this->create_course_with_block();
        $this->place($course->id, $blockid, 'course-view-topics', 0, 7);

        $run = $this->move($course->id);
        $this->assertSame([1, 2], $this->read($blockid)['course-view-topics']);
        $this->go_back($run);
        $this->assertSame(['course-view-topics' => [0, 7]], $this->read($blockid));
    }

    /**
     * What somebody hides after the move is still hidden after going back.
     */
    public function test_a_block_hidden_after_the_move_stays_hidden(): void {
        [$course, $blockid] = $this->create_course_with_block();
        $run = $this->move($course->id);
        $this->place($course->id, $blockid, 'course-view-topics', 0);

        $trial = (new controller())->try_back($run->record->id);
        $this->assertSame(['blocks' => 1], $this->get_changes($trial, $course->id));
        $this->finish($trial, [$course->id]);
        $this->assertSame([0, 2], $this->read($blockid)['course-view-tiles']);
    }

    /**
     * Pages of one section have positions of their own.
     */
    public function test_pages_of_one_section_are_carried_too(): void {
        [$course, $blockid] = $this->create_course_with_block();
        $this->place($course->id, $blockid, 'course-view-section-tiles', 0);
        $this->move($course->id);
        $this->assertSame(['course-view-section-tiles' => [0, 2], 'course-view-section-topics' => [0, 2]], $this->read($blockid));
    }

    /**
     * A block that somebody set to show on the pages of single sections shows there after the move too.
     */
    public function test_a_position_of_its_own_on_section_pages_counts(): void {
        [$course, $blockid] = $this->create_course_with_block();
        $this->place($course->id, $blockid, 'course-view-tiles', 0);
        $this->place($course->id, $blockid, 'course-view-section-tiles', 1, 5);
        $before = $this->read($blockid);

        $run = $this->move($course->id);
        $this->assertSame([0, 2], $this->read($blockid)['course-view-topics']);
        $this->assertSame([1, 5], $this->read($blockid)['course-view-section-topics']);
        $this->go_back($run);
        $this->assertSame($before, $this->read($blockid));
    }

    /**
     * An old position on the section pages of the new format does not show a hidden block, and comes back.
     */
    public function test_an_old_position_on_section_pages_does_not_show_a_block(): void {
        [$course, $blockid] = $this->create_course_with_block();
        $this->place($course->id, $blockid, 'course-view-tiles', 0);
        $this->place($course->id, $blockid, 'course-view-section-topics', 1, 7);
        $before = $this->read($blockid);

        $run = $this->move($course->id);
        $this->assertSame([0, 2], $this->read($blockid)['course-view-section-topics']);
        $this->go_back($run);
        $this->assertSame($before, $this->read($blockid));
    }

    /**
     * What somebody shows again on the section pages with the eye is a change of theirs. It is counted and kept.
     */
    public function test_a_block_shown_on_section_pages_after_the_move(): void {
        [$course, $blockid] = $this->create_course_with_block();
        $this->place($course->id, $blockid, 'course-view-tiles', 0);
        $run = $this->move($course->id);
        $this->place($course->id, $blockid, 'course-view-section-topics', 1);
        $this->check_shown_on_section_pages($run, $course->id, $blockid);
    }

    /**
     * The same, but in the settings of the block. Moodle deletes the position then.
     */
    public function test_a_block_shown_in_its_settings_after_the_move(): void {
        global $DB;

        [$course, $blockid] = $this->create_course_with_block();
        $this->place($course->id, $blockid, 'course-view-tiles', 0);
        $run = $this->move($course->id);
        $page = ['blockinstanceid' => $blockid, 'pagetype' => 'course-view-section-topics'];
        $this->assertTrue($DB->record_exists('block_positions', $page));
        $DB->delete_records('block_positions', $page);
        $this->check_shown_on_section_pages($run, $course->id, $blockid);
    }

    /**
     * Go back and move again, and check that a block is hidden on the main page only.
     *
     * @param run $run The run that moved the course.
     * @param int $courseid Which course.
     * @param int $blockid Which block.
     */
    private function check_shown_on_section_pages(run $run, int $courseid, int $blockid): void {
        $trial = (new controller())->try_back($run->record->id);
        $this->assertSame(['blocks' => 1], $this->get_changes($trial, $courseid));
        $this->finish($trial, [$courseid]);
        $this->assertSame(['course-view-section-tiles' => [1, 2], 'course-view-tiles' => [0, 2]], $this->read($blockid));

        $this->move($courseid);
        $this->assertFalse($this->is_shown($courseid, $blockid, 'course-view-topics'));
        $this->assertTrue($this->is_shown($courseid, $blockid, 'course-view-section-topics'));
    }

    /**
     * When somebody shows the block on the main page after the move, only that is counted and kept.
     */
    public function test_a_block_shown_on_the_main_page_after_the_move(): void {
        [$course, $blockid] = $this->create_course_with_block();
        $this->place($course->id, $blockid, 'course-view-tiles', 0);
        $run = $this->move($course->id);
        $this->place($course->id, $blockid, 'course-view-topics', 1);

        $trial = (new controller())->try_back($run->record->id);
        // The block shows on one kind of page and not on the other.
        $this->assertSame(['blocks' => 1], $this->get_changes($trial, $course->id));
        $this->finish($trial, [$course->id]);
        $this->assertSame(['course-view-tiles' => [1, 2]], $this->read($blockid));
    }

    /**
     * Doing the work twice, as after a worker was cut off, still brings back what was there first.
     */
    public function test_carrying_over_twice_remembers_the_first_state(): void {
        [$course, $blockid] = $this->create_course_with_block();
        $this->place($course->id, $blockid, 'course-view-topics', 0, 7);
        $this->place($course->id, $blockid, 'course-view-tiles', 1, 3);
        $before = $this->read($blockid);
        $copy = (new copier())->take($course->id, $this->tiles);

        $positions = new block_positions();
        $positions->carry_over($course->id, 'tiles', 'topics', $copy);
        $positions->carry_over($course->id, 'tiles', 'topics', $copy);
        $this->assertNotSame($before, $this->read($blockid));
        $positions->tidy($course->id);
        $this->assertSame($before, $this->read($blockid));
    }
}
