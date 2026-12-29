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

#[\PHPUnit\Framework\Attributes\CoversClass(mover::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(target\customsections::class)]
/**
 * Tests of moving courses, and of what stays the same.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\local\mover
 * @covers \tool_hndformatmove\local\target\customsections
 */
final class mover_test extends move_testcase {
    /** @var string[] The fields of a course that a change of format changes by its nature. */
    private const CHANGING = ['format', 'timemodified', 'cacherev'];

    /**
     * Read everything that a move must leave alone.
     *
     * @param int $courseid Which course.
     * @return array Table => rows.
     */
    private function read_everything(int $courseid): array {
        global $DB;

        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $contextid = \context_course::instance($courseid)->id;
        $everything = ['course' => array_diff_key((array) $course, array_flip(self::CHANGING))];
        foreach (['course_sections', 'course_modules', 'enrol'] as $table) {
            $field = $table === 'enrol' ? 'courseid' : 'course';
            $everything[$table] = $DB->get_records($table, [$field => $courseid], 'id');
        }
        $everything['grade_items'] = $DB->get_records('grade_items', ['courseid' => $courseid], 'id');
        $everything['groups'] = $DB->get_records('groups', ['courseid' => $courseid], 'id');
        $everything['block_instances'] = $DB->get_records('block_instances', ['parentcontextid' => $contextid], 'id');
        $everything['role_assignments'] = $DB->get_records('role_assignments', ['contextid' => $contextid], 'id');
        $modules = array_keys($everything['course_modules']);
        $everything['completion'] = $DB->get_records_list('course_modules_completion', 'coursemoduleid', $modules, 'id');
        $everything['grades'] = $DB->get_records_list('grade_grades', 'itemid', array_keys($everything['grade_items']), 'id');
        $everything['enrolments'] = $DB->get_records_list('user_enrolments', 'enrolid', array_keys($everything['enrol']), 'id');
        return $everything;
    }

    /**
     * Create a course with some of everything in it.
     *
     * @return \stdClass
     */
    private function create_full_course(): \stdClass {
        global $CFG, $DB;

        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->libdir . '/gradelib.php');
        \core\plugininfo\mod::enable_plugin('subsection', 1);
        $generator = $this->getDataGenerator();
        $course = $this->generator->create_tiles_course([
            'names' => ['Alarms', '', 'Hidden one', 'Restricted'],
            'enablecompletion' => 1,
            'newsitems' => 3,
            'visible' => 0,
        ]);
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 2]);
        $DB->set_field('course_sections', 'visible', 0, ['course' => $course->id, 'section' => 3]);
        $availability = json_encode(\core_availability\tree::get_root_json([
            \availability_date\condition::get_json(\availability_date\condition::DIRECTION_FROM, time() + DAYSECS),
        ]));
        $DB->set_field('course_sections', 'availability', $availability, ['course' => $course->id, 'section' => 4]);
        rebuild_course_cache($course->id, true);

        $learner = $generator->create_and_enrol($course, 'student');
        $group = $generator->create_group(['courseid' => $course->id]);
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $learner->id]);
        $assign = $generator->create_module('assign', ['course' => $course->id, 'section' => 1, 'completion' => 1]);
        $generator->create_module('subsection', ['course' => $course->id, 'section' => 1]);
        $item = \grade_item::fetch(['itemmodule' => 'assign', 'iteminstance' => $assign->id, 'courseid' => $course->id]);
        $item->update_final_grade($learner->id, 80);
        [, $module] = get_course_and_cm_from_cmid($assign->cmid);
        (new \completion_info($course))->update_state($module, COMPLETION_COMPLETE, $learner->id);
        $generator->create_block('online_users', ['parentcontextid' => \context_course::instance($course->id)->id]);
        grade_regrade_final_grades($course->id);
        return $course;
    }

    /**
     * After a move, and again after going back, nothing but the format is different.
     */
    public function test_everything_else_stays_the_same(): void {
        $course = $this->create_full_course();
        $before = $this->read_everything($course->id);
        $options = $this->get_options($course->id, 'tiles');
        $items = $this->get_items($course->id);
        $this->assertNotEmpty($before['completion']);
        $this->assertNotEmpty($before['grades']);

        $run = $this->move($course->id);
        $this->assert_outcome('done', null, $run, $course->id);
        $this->assertSame('topics', $this->get_format($course->id));
        $this->assertEquals($before, $this->read_everything($course->id));
        $this->assertSame([], $this->get_options($course->id, 'tiles'));

        $back = $this->go_back($run);
        $this->assert_outcome('done', null, $back, $course->id);
        $this->assertSame('tiles', $this->get_format($course->id));
        $this->assertEquals($before, $this->read_everything($course->id));
        $this->assertSame($options, $this->get_options($course->id, 'tiles'));
        $this->assertSame($items, $this->get_items($course->id));
    }

    /**
     * Each course of a run keeps its own settings.
     */
    public function test_courses_of_one_run_do_not_mix(): void {
        global $DB;

        $hidden = $this->generator->create_tiles_course(['visible' => 0, 'newsitems' => 2]);
        $open = $this->generator->create_tiles_course(['visible' => 1, 'newsitems' => 5]);
        $this->move($hidden->id, $open->id);

        $fields = 'id, visible, newsitems, format';
        $this->assertEquals(
            (object) ['id' => $hidden->id, 'visible' => 0, 'newsitems' => 2, 'format' => 'topics'],
            $DB->get_record('course', ['id' => $hidden->id], $fields)
        );
        $this->assertEquals(
            (object) ['id' => $open->id, 'visible' => 1, 'newsitems' => 5, 'format' => 'topics'],
            $DB->get_record('course', ['id' => $open->id], $fields)
        );
    }

    /**
     * The layout is the one that was chosen, whatever the course had and whatever the site gives to new courses.
     */
    public function test_the_chosen_layout_is_used(): void {
        set_config('hiddensections', 0, 'moodlecourse');
        foreach ([false, true] as $onepage) {
            $wanted = $onepage ? COURSE_DISPLAY_SINGLEPAGE : COURSE_DISPLAY_MULTIPAGE;
            set_config('coursedisplay', $wanted ? 0 : 1, 'moodlecourse');
            $options = ['hiddensections' => '0', 'coursedisplay' => $wanted ? '0' : '1'];
            $course = $this->generator->create_tiles_course(['options' => $options]);
            $this->finish((new controller())->try_courses(run::MOVE, [$course->id]), [], $onepage);

            $given = $this->get_options($course->id, 'topics');
            $this->assertEquals([1, $wanted], [$given['hiddensections'], $given['coursedisplay']]);
        }
    }

    /**
     * Tiles never lists hidden sections. After the move their names must not come out, whatever the course has stored.
     */
    public function test_learners_do_not_see_names_of_hidden_sections(): void {
        global $DB, $PAGE;

        $course = $this->generator->create_tiles_course([
            'names' => ['Open one', 'Secret one'],
            'options' => ['hiddensections' => '0'],
        ]);
        $DB->set_field('course_sections', 'visible', 0, ['course' => $course->id, 'section' => 2]);
        rebuild_course_cache($course->id, true);
        $trial = (new controller())->try_courses(run::MOVE, [$course->id]);
        $this->assertTrue(json_decode($this->get_row($trial, $course->id)->details)->hiddenlisted);
        $this->finish($trial, [], true);

        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($learner);
        $course = get_course($course->id);
        $PAGE->set_url('/course/view.php', ['id' => $course->id]);
        $PAGE->set_course($course);
        $format = course_get_format($course);
        $renderer = $format->get_renderer($PAGE);
        $class = $format->get_output_classname('content');
        $html = $renderer->render(new $class($format));
        $this->assertStringContainsString('Open one', $html);
        $this->assertStringNotContainsString('Secret one', $html);
    }

    /**
     * The files of Tiles are not needed to leave it.
     */
    public function test_moves_a_course_when_the_files_are_gone(): void {
        $this->tiles->directory = null;
        $course = $this->generator->create_tiles_course();
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);

        $run = $this->move($course->id);
        $this->assert_outcome('done', null, $run, $course->id);
        $this->assertSame(1, (int) copy::get_newest($course->id, 'tiles')->record->pictures);
    }

    /**
     * When the copy cannot be made, the course stays where it is.
     */
    public function test_no_move_without_a_copy(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
        $trial = (new controller())->try_courses(run::MOVE, [$course->id]);
        $source = new class () extends \tool_hndformatmove\test_tiles {
            /** @var bool Whether the files were copied. */
            private bool $iscopied = false;

            #[\Override]
            public function get_file_areas(): array {
                // The files are there when they are copied, and cannot be found when the copy is checked.
                $areas = $this->iscopied ? [] : parent::get_file_areas();
                $this->iscopied = true;
                return $areas;
            }
        };
        \core\di::set(formats::class, new \tool_hndformatmove\test_formats($source));
        $run = $this->finish($trial);

        $this->assert_outcome('failed', 'copyfailed', $run, $course->id);
        $this->assertSame('tiles', $this->get_format($course->id));
        $this->assertSame(0, $DB->count_records(copy::TABLE));
    }

    /**
     * A safe copy changes nothing in the course.
     */
    public function test_a_copy_run_leaves_the_course_in_its_format(): void {
        $course = $this->generator->create_tiles_course();
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 1]);
        $before = $this->read_everything($course->id);

        $run = $this->finish((new controller())->try_courses(run::COPY, [$course->id]));
        $this->assert_outcome('done', null, $run, $course->id);
        $this->assertSame('tiles', $this->get_format($course->id));
        $this->assertEquals($before, $this->read_everything($course->id));
        $copy = copy::get($this->get_row($run, $course->id)->copyid);
        $this->assertSame(1, (int) $copy->record->icons);
        $this->assertFalse($copy->is_moved());
    }

    /**
     * What another plugin changes during the move is noticed.
     */
    public function test_notices_a_change_during_the_move(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $target = new class () extends target\customsections {
            #[\Override]
            public function after_move(int $courseid, copy $copy): void {
                global $DB;

                $DB->set_field('course_sections', 'visible', 0, ['course' => $courseid, 'section' => 1]);
            }
        };
        \core\di::set(formats::class, new class ($this->tiles, $target) extends formats {
            /**
             * Use these two.
             *
             * @param source $source The source.
             * @param target $target The target.
             */
            public function __construct(source $source, target $target) {
                $this->add($source, $target);
            }
        });
        $run = $this->move($course->id);
        $this->assert_outcome('done', 'changedwhilemoving', $run, $course->id);
    }
}
