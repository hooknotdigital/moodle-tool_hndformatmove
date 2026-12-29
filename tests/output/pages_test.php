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

use core\output\renderer_base;
use tool_hndformatmove\local\controller;
use tool_hndformatmove\local\copier;
use tool_hndformatmove\local\copy;
use tool_hndformatmove\local\course_report;
use tool_hndformatmove\local\run;
use tool_hndformatmove\local\words;
use tool_hndformatmove\move_testcase;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../move_testcase.php');

#[\PHPUnit\Framework\Attributes\CoversClass(report_page::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(run_page::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(runs_page::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(kept_page::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(copy_page::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(links::class)]
/**
 * Tests of what the pages say.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\output\report_page
 * @covers \tool_hndformatmove\output\run_page
 * @covers \tool_hndformatmove\output\runs_page
 * @covers \tool_hndformatmove\output\kept_page
 * @covers \tool_hndformatmove\output\copy_page
 * @covers \tool_hndformatmove\output\links
 */
final class pages_test extends move_testcase {
    /** @var array Filters that let everything through. */
    private const NOFILTERS = ['format' => course_report::ALLFORMATS, 'category' => 0, 'name' => '', 'show' => 'all'];

    /** @var renderer_base What draws the pages. */
    private renderer_base $output;

    #[\Override]
    protected function setUp(): void {
        global $PAGE;

        parent::setUp();
        $PAGE->set_url(links::to('index'));
        $PAGE->set_context(\context_system::instance());
        $this->output = $PAGE->get_renderer('core');
    }

    /**
     * Draw a page.
     *
     * @param string $template Its template.
     * @param \core\output\templatable $page The page.
     * @return string HTML.
     */
    private function draw(string $template, \core\output\templatable $page): string {
        return $this->output->render_from_template("tool_hndformatmove/$template", $page->export_for_template($this->output));
    }

    /**
     * Sign in as somebody who may read the pages and change nothing.
     */
    private function become_reader(): void {
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('tool/hndformatmove:view', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $user->id, \context_system::instance());
        $this->setUser($user);
    }

    /**
     * Count the queries of a page when nothing about its courses is in memory.
     *
     * @param callable $export What makes the data of the page.
     * @return int
     */
    private function count_queries(callable $export): int {
        global $DB;

        // The first time fills the caches that do not depend on the courses.
        $export();
        \context_helper::reset_caches();
        \context_system::instance();
        $before = $DB->perf_get_queries();
        $export();
        return $DB->perf_get_queries() - $before;
    }

    /**
     * The list has courses in every format, and a tick box only where something can be done.
     */
    public function test_the_list_of_courses(): void {
        $tiles = $this->generator->create_tiles_course(['fullname' => 'Fire & safety', 'names' => ['Alarms', '']]);
        $this->generator->create_picture(['courseid' => $tiles->id, 'section' => 1]);
        $weeks = $this->getDataGenerator()->create_course(['format' => 'weeks', 'fullname' => 'Other']);

        $html = $this->draw('report', new report_page(self::NOFILTERS, 0));
        $this->assertStringContainsString('Fire &amp; safety', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
        $this->assertStringContainsString('Do not uninstall Tiles while courses use it.', $html);
        $this->assertStringContainsString('Courses with a safe copy: 0. Courses without one: 1.', $html);
        $this->assertStringContainsString("tool_hndformatmove-course-$tiles->id", $html);
        $this->assertStringNotContainsString("tool_hndformatmove-course-$weeks->id", $html);
        $this->assertStringContainsString('value="trymoveall"', $html);

        $this->become_reader();
        $html = $this->draw('report', new report_page(self::NOFILTERS, 0));
        $this->assertStringContainsString('Fire &amp; safety', $html);
        $this->assertStringNotContainsString('type="checkbox"', $html);
        $this->assertStringNotContainsString('value="trymove', $html);
    }

    /**
     * The buttons for the whole list count the courses that can be moved, also on a page that shows none of them.
     */
    public function test_buttons_for_the_whole_list(): void {
        for ($number = 0; $number < links::PERPAGE; $number++) {
            $this->getDataGenerator()->create_course(['format' => 'weeks', 'fullname' => "A plain course $number"]);
        }
        $this->generator->create_tiles_course(['fullname' => 'The last course']);

        $html = $this->draw('report', new report_page(self::NOFILTERS, 0));
        $this->assertStringContainsString('Try a move for the 1 course in this list', $html);
        $this->assertStringContainsString('Take a safe copy of the 1 course in this list', $html);
        $this->assertStringNotContainsString('value="trymove"', $html);
        $this->assertStringNotContainsString('type="checkbox"', $html);
        $this->assertStringContainsString('value="trymove"', $this->draw('report', new report_page(self::NOFILTERS, 1)));

        $filters = ['name' => 'plain'] + self::NOFILTERS;
        $this->assertStringNotContainsString('value="trymoveall"', $this->draw('report', new report_page($filters, 0)));
    }

    /**
     * Next to the number of courses with a copy, the page says that a copy can be out of date.
     */
    public function test_says_that_copies_get_old(): void {
        $course = $this->generator->create_tiles_course();
        $sentence = 'A copy holds what was there on its day.';
        $this->assertStringNotContainsString($sentence, $this->draw('report', new report_page(self::NOFILTERS, 0)));
        (new copier())->take($course->id, $this->tiles);
        $this->assertStringContainsString($sentence, $this->draw('report', new report_page(self::NOFILTERS, 0)));
    }

    /**
     * The box about uninstalling asks people to keep the list.
     */
    public function test_asks_to_keep_the_list_before_an_uninstall(): void {
        $sentence = 'download this list and keep it.';
        $this->assertStringNotContainsString($sentence, $this->draw('report', new report_page(self::NOFILTERS, 0)));
        $this->generator->create_tiles_course();
        $this->assertStringContainsString($sentence, $this->draw('report', new report_page(self::NOFILTERS, 0)));
    }

    /**
     * When the default format is the one to leave, core refuses to uninstall it, and the page says why.
     */
    public function test_warns_when_new_courses_start_in_the_format(): void {
        $this->generator->create_tiles_course();
        set_config('format', 'tiles', 'moodlecourse');
        $boxes = (new report_page(self::NOFILTERS, 0))->export_for_template($this->output)['boxes'];
        $this->assertStringContainsString('Moodle refuses to uninstall it', $boxes[0]['lines'][0]);
        $this->assertSame('New courses still start in Tiles.', $boxes[1]['title']);
    }

    /**
     * When the files are gone, that comes first.
     */
    public function test_warns_when_the_files_are_missing(): void {
        $this->generator->create_tiles_course();
        $this->tiles->directory = null;
        $boxes = (new report_page(self::NOFILTERS, 0))->export_for_template($this->output)['boxes'];
        $this->assertSame('The files of Tiles are missing.', $boxes[0]['title']);
    }

    /**
     * A list shows 50 courses at a time.
     */
    public function test_pages_of_fifty(): void {
        $courseids = [];
        for ($number = 0; $number < 53; $number++) {
            $courseids[] = $this->generator->create_tiles_course()->id;
        }
        $page = static fn($object, $output) => $object->export_for_template($output)['rows'];
        $this->assertCount(50, $page(new report_page(self::NOFILTERS, 0), $this->output));
        $this->assertCount(3, $page(new report_page(self::NOFILTERS, 1), $this->output));

        $run = $this->generator->create_run(['courseids' => $courseids]);
        $this->assertCount(50, $page(new run_page($run, 0), $this->output));
        $this->assertCount(3, $page(new run_page($run, 1), $this->output));
    }

    /**
     * More courses on a page do not mean more queries.
     */
    public function test_queries_do_not_grow_with_the_list(): void {
        $courseids = [];
        $counts = [];
        foreach ([2, 12] as $number) {
            while (count($courseids) < $number) {
                $course = $this->generator->create_tiles_course();
                $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
                (new copier())->take($course->id, $this->tiles);
                $courseids[] = $course->id;
            }
            $run = $this->generator->create_run(['courseids' => $courseids]);
            $counts[] = array_map(fn($make) => $this->count_queries(
                fn() => $make()->export_for_template($this->output)
            ), [
                'courses' => static fn() => new report_page(self::NOFILTERS, 0),
                'run' => static fn() => new run_page($run, 0),
                'runs' => static fn() => new runs_page(0),
                'kept' => static fn() => new kept_page('', 0),
            ]);
        }
        $this->assertSame($counts[0], $counts[1]);
    }

    /**
     * The trial of a move says what stays, what is not shown, and offers two layouts.
     */
    public function test_the_trial_of_a_move(): void {
        $course = $this->generator->create_tiles_course(['fullname' => 'Fire & safety', 'names' => ['Alarms', '', 'Exits']]);
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 2, 'withfile' => 0]);
        $run = (new controller())->try_courses(run::MOVE, [$course->id]);

        $html = $this->draw('run', new run_page($run, 0));
        $sentences = [
            'Trial run: move 1 course from Tiles to Custom sections',
            'Nothing has been changed yet.',
            'Pictures: 1. Icons: 0. Custom sections cannot show them.',
            '1 section has no name.',
            '1 picture is named but its file is missing.',
            'One section on each page',
            'All sections on one page',
            'Start the move',
        ];
        foreach ($sentences as $sentence) {
            $this->assertStringContainsString($sentence, $html);
        }
        $this->assertStringNotContainsString('&amp;amp;', $html);

        $this->become_reader();
        $html = $this->draw('run', new run_page($run, 0));
        $this->assertStringNotContainsString('<button', $html);
        $this->assertStringNotContainsString('type="radio"', $html);
    }

    /**
     * The trial of a return names every change and lets somebody decide course by course.
     */
    public function test_the_trial_of_a_return(): void {
        $course = $this->generator->create_tiles_course();
        $run = $this->move($course->id);
        $html = $this->draw('run', new run_page($run, 0));
        $this->assertStringContainsString('Go back to Tiles for the moved course in this run', $html);

        $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $trial = (new controller())->try_back($run->record->id);
        $html = $this->draw('run', new run_page($trial, 0));
        $this->assertStringContainsString('1 activity added. It stays as it is now.', $html);
        $this->assertStringContainsString("tool_hndformatmove-course-$course->id", $html);
        $this->assertStringContainsString('Include the course that needs a decision', $html);
        $this->assertStringNotContainsString('type="radio"', $html);
    }

    /**
     * Each state of a run has its own buttons.
     */
    public function test_the_buttons_of_each_state(): void {
        $course = $this->generator->create_tiles_course();
        $expected = [
            run::PREPARING => ['new', ['discard']],
            run::READY => ['ready', ['startmove', 'discard']],
            run::RUNNING => ['waiting', ['stop']],
            run::STOPPED => ['waiting', ['carryon', 'end']],
            run::FINISHED => ['failed', ['tryagain']],
        ];
        foreach ($expected as $status => [$state, $buttons]) {
            $run = $this->generator->create_run(['courseids' => [$course->id], 'status' => $status, 'state' => $state]);
            $context = (new run_page($run, 0))->export_for_template($this->output);
            $this->assertSame($buttons, array_column($context['buttons'], 'action'), $status);
            $this->draw('run', new run_page($run, 0));
        }
    }

    /**
     * Only courses that can go back are counted and get a tick box. Deleted ones and those that are back do not.
     */
    public function test_counts_the_courses_that_can_go_back(): void {
        global $DB;

        $courses = array_map(fn() => $this->generator->create_tiles_course(), range(1, 3));
        $run = $this->move(...array_map(static fn($course) => (int) $course->id, $courses));
        delete_course($courses[0], false);
        $DB->set_field('course', 'format', 'tiles', ['id' => $courses[1]->id]);

        $context = (new run_page($run, 0))->export_for_template($this->output);
        $this->assertSame(
            ['back', 'Go back to Tiles for the moved course in this run'],
            [$context['buttons'][0]['action'], $context['buttons'][1]['text']]
        );
        $this->assertSame([false, false, true], array_column($context['rows'], 'cantick'));
    }

    /**
     * When every failed course did change its format, there is nothing to try again.
     */
    public function test_no_button_to_try_again_for_changed_courses(): void {
        global $DB;

        $course = $this->generator->create_tiles_course();
        $run = $this->generator->create_run(['courseids' => [$course->id], 'status' => run::FINISHED, 'state' => 'failed']);
        $DB->set_field(run::COURSES, 'reason', 'failedafter', ['runid' => $run->record->id]);
        $DB->set_field('course', 'format', 'topics', ['id' => $course->id]);
        $buttons = (new run_page($run, 0))->export_for_template($this->output)['buttons'];
        $this->assertSame(['back', 'backall'], array_column($buttons, 'action'));
    }

    /**
     * The trial of an older run says when the newer copy was made.
     */
    public function test_names_the_day_of_a_newer_copy(): void {
        $course = $this->generator->create_tiles_course();
        $first = $this->move($course->id);
        $this->go_back($first);
        $this->generator->set_options($course->id, 'tiles', ['basecolour' => '#ffffff']);
        $this->move($course->id);
        $day = words::day(copy::get_newest($course->id, 'tiles')->record->timecreated);

        $html = $this->draw('run', new run_page((new controller())->try_back($first->record->id), 0));
        $this->assertStringContainsString("This course was moved again later, with a newer copy of $day.", $html);
        $this->assertStringContainsString('Pictures and icons that are newer than it stay.', $html);
    }

    /**
     * A trial that was given up says so.
     */
    public function test_a_trial_that_was_given_up(): void {
        $course = $this->generator->create_tiles_course();
        $run = $this->generator->create_run(['courseids' => [$course->id], 'status' => run::PREPARING, 'state' => 'new']);
        $run->give_up();
        $context = (new run_page($run, 0))->export_for_template($this->output);
        $this->assertStringContainsString('No course was changed.', $context['reason']);
        $this->assertSame([], $context['buttons']);
    }

    /**
     * When nothing happens for a while, the page says to look at cron.
     */
    public function test_says_when_nothing_happens(): void {
        $course = $this->generator->create_tiles_course();
        $run = $this->generator->create_run([
            'courseids' => [$course->id],
            'status' => run::RUNNING,
            'state' => 'waiting',
        ]);
        $this->assertStringNotContainsString('Nothing has happened', $this->draw('run', new run_page($run, 0)));
        $run->record->timeactive = time() - 25 * MINSECS;
        $this->assertStringContainsString('Nothing has happened for 25 minutes.', $this->draw('run', new run_page($run, 0)));
    }

    /**
     * A course that is gone keeps its place in the run, without a link.
     */
    public function test_a_deleted_course_in_a_run(): void {
        $course = $this->generator->create_tiles_course();
        $run = $this->move($course->id);
        delete_course($course, false);
        $rows = (new run_page($run, 0))->export_for_template($this->output)['rows'];
        $this->assertSame(['Deleted course', null, false], [$rows[0]['name'], $rows[0]['url'], $rows[0]['cantick']]);
    }

    /**
     * The list of runs says who started each, and copes with people who are gone.
     */
    public function test_the_list_of_runs(): void {
        global $DB;

        $this->assertStringContainsString('No runs yet.', $this->draw('runs', new runs_page(0)));
        $course = $this->generator->create_tiles_course();
        $user = $this->getDataGenerator()->create_user(['firstname' => 'Sam', 'lastname' => 'Taylor']);
        $this->generator->create_run(['courseids' => [$course->id], 'userid' => $user->id]);
        $run = $this->generator->create_run(['courseids' => [$course->id]]);
        $DB->set_field(run::TABLE, 'userid', 0, ['id' => $run->record->id]);
        $rows = (new runs_page(0))->export_for_template($this->output)['rows'];
        $this->assertSame(['Unknown', 'Sam Taylor'], array_column($rows, 'who'));
        $this->assertStringContainsString('Trial ready', $this->draw('runs', new runs_page(0)));
    }

    /**
     * The list of copies can be searched, and one copy shows its pictures and icons.
     */
    public function test_the_copies(): void {
        $this->assertStringContainsString('No copies here.', $this->draw('kept', new kept_page('', 0)));
        $course = $this->generator->create_tiles_course(['fullname' => 'Fire & safety', 'names' => ['Bells & alarms']]);
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
        $this->generator->create_icon(['courseid' => $course->id, 'section' => 2]);
        $copy = (new copier())->take($course->id, $this->tiles);

        $html = $this->draw('kept', new kept_page('FIRE', 0));
        $this->assertStringContainsString('Fire &amp; safety', $html);
        $this->assertStringContainsString('Copy only', $html);
        $this->assertStringContainsString('No copies here.', $this->draw('kept', new kept_page('water', 0)));

        $html = $this->draw('keptcopy', new copy_page($copy));
        $this->assertStringContainsString('Bells &amp; alarms', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
        $sectionid = $this->generator->get_section_id($course->id, 1);
        $this->assertStringContainsString("/tilephoto/{$copy->record->id}/$sectionid/photo.png", $html);
        $this->assertStringContainsString('Icon: bell', $html);
        $this->assertStringContainsString('Section 2, without a name', $html);
        $this->assertStringContainsString('Put the saved settings back', $html);

        $this->become_reader();
        $this->assertStringNotContainsString('<button', $this->draw('keptcopy', new copy_page($copy)));
    }

    /**
     * The downloaded list has plain text and a cell for every heading.
     */
    public function test_the_downloaded_list(): void {
        $course = $this->generator->create_tiles_course(['fullname' => 'Fire & safety']);
        $weeks = $this->getDataGenerator()->create_course(['format' => 'weeks']);
        (new copier())->take($course->id, $this->tiles);
        $rows = iterator_to_array((new course_report(self::NOFILTERS))->get_all_rows());
        $row = report_page::get_download_row($rows[$course->id], [$course->category => 'Health &amp; safety']);
        $this->assertSame(array_keys(report_page::get_download_columns()), array_keys($row));
        $this->assertSame(['Fire & safety', 'Health & safety'], [$row['fullname'], $row['category']]);
        $this->assertNotSame('', $row['copied']);
        $this->assertSame('', $row['moved']);
        // Nobody counted the pictures of a format that the tool does not know, so the cell must not say 0.
        $this->assertSame('', report_page::get_download_row($rows[$weeks->id], [])['pictures']);
    }
}
