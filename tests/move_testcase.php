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

namespace tool_hndformatmove;

use tool_hndformatmove\local\controller;
use tool_hndformatmove\local\formats;
use tool_hndformatmove\local\run;
use tool_hndformatmove\local\worker;

/**
 * What the tests of this tool have in common.
 *
 * @package    tool_hndformatmove
 * @category   test
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class move_testcase extends \advanced_testcase {
    /** @var test_tiles The source that the tool uses in the test. */
    protected test_tiles $tiles;

    /** @var \tool_hndformatmove_generator The generator of this tool. */
    protected \tool_hndformatmove_generator $generator;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // The worker rolls back when a course fails, and the table of Tiles must not go with it.
        $this->preventResetByRollback();
        $this->setAdminUser();

        require_once(__DIR__ . '/fixtures/test_tiles.php');
        require_once(__DIR__ . '/fixtures/test_formats.php');
        $this->generator = $this->getDataGenerator()->get_plugin_generator('tool_hndformatmove');
        if (\core_component::get_plugin_directory('format', 'tiles') === null) {
            require_once(__DIR__ . '/fixtures/format_tiles.php');
        }
        $this->generator->prepare_tiles();
        $this->tiles = new test_tiles();
        \core\di::set(formats::class, new test_formats($this->tiles));
    }

    /**
     * Create somebody with one role, which counts on the whole site.
     *
     * @param string ...$capabilities What the role allows.
     * @return array The user and the id of the role.
     */
    protected function create_person(string ...$capabilities): array {
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        foreach ($capabilities as $capability) {
            assign_capability($capability, CAP_ALLOW, $roleid, \context_system::instance());
        }
        role_assign($roleid, $user->id, \context_system::instance());
        return [$user, $roleid];
    }

    /**
     * Let the worker do everything that is waiting.
     *
     * @param int $taskid The id of the task that would run it.
     * @return string What it wrote for the log.
     */
    protected function work(int $taskid = 0): string {
        ob_start();
        try {
            (new worker())->run($taskid);
        } finally {
            $log = ob_get_clean();
        }
        $this->setAdminUser();
        return $log;
    }

    /**
     * Start a trial and do its work.
     *
     * @param run $run The trial.
     * @param array $ticked Courses that need a decision and get a yes.
     * @param bool $onepage Whether all sections come on one page.
     * @return run The finished run.
     */
    protected function finish(run $run, array $ticked = [], bool $onepage = false): run {
        (new controller())->start($run->record->id, $ticked, $onepage);
        $this->work();
        return run::get($run->record->id);
    }

    /**
     * Move courses to Custom sections.
     *
     * @param int ...$courseids Which courses.
     * @return run The finished run.
     */
    protected function move(int ...$courseids): run {
        return $this->finish((new controller())->try_courses(run::MOVE, $courseids));
    }

    /**
     * Take the courses of a run back, whatever changed in them.
     *
     * @param run $run The run that moved them.
     * @return run The finished run.
     */
    protected function go_back(run $run): run {
        $back = (new controller())->try_back($run->record->id);
        $back->include_courses();
        return $this->finish($back);
    }

    /**
     * Get the record of a course in a run.
     *
     * @param run $run The run.
     * @param int $courseid Which course.
     * @return \stdClass
     */
    protected function get_row(run $run, int $courseid): \stdClass {
        global $DB;

        return $DB->get_record(run::COURSES, ['runid' => $run->record->id, 'courseid' => $courseid], '*', MUST_EXIST);
    }

    /**
     * Check the state of a course in a run.
     *
     * @param string $status The state.
     * @param string|null $reason The key of the reason.
     * @param run $run The run.
     * @param int $courseid Which course.
     */
    protected function assert_outcome(string $status, ?string $reason, run $run, int $courseid): void {
        $row = $this->get_row($run, $courseid);
        $this->assertSame([$status, $reason], [$row->status, $row->reason], (string) $row->errortype);
    }

    /**
     * What the trial says has changed in a course.
     *
     * @param run $run The trial.
     * @param int $courseid Which course.
     * @return array
     */
    protected function get_changes(run $run, int $courseid): array {
        return json_decode($this->get_row($run, $courseid)->details, true)['changes'];
    }

    /**
     * Get the format of a course from the database.
     *
     * @param int $courseid Which course.
     * @return string
     */
    protected function get_format(int $courseid): string {
        global $DB;

        return $DB->get_field('course', 'format', ['id' => $courseid], MUST_EXIST);
    }

    /**
     * Get settings of a course format as they are stored.
     *
     * @param int $courseid Which course.
     * @param string $format Which format.
     * @param int $sectionid Which section, or 0 for the course.
     * @return array Name => value, by name.
     */
    protected function get_options(int $courseid, string $format, int $sectionid = 0): array {
        global $DB;

        $options = $DB->get_records_menu(
            'course_format_options',
            ['courseid' => $courseid, 'format' => $format, 'sectionid' => $sectionid],
            'name',
            'name, value'
        );
        ksort($options);
        return $options;
    }

    /**
     * Read the pictures and icons of a course from the table of Tiles.
     *
     * @param int $courseid Which course.
     * @return array "section id:type" => value.
     */
    protected function get_items(int $courseid): array {
        global $DB;

        $items = [];
        $table = \tool_hndformatmove_generator::TABLE;
        foreach ($DB->get_records($table, ['courseid' => $courseid], 'elementid, optiontype') as $row) {
            $items["$row->elementid:$row->optiontype"] = $row->optionvalue;
        }
        return $items;
    }
}
