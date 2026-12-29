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

namespace tool_hndformatmove\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use tool_hndformatmove\local\run;

#[\PHPUnit\Framework\Attributes\CoversClass(provider::class)]
/**
 * Tests of what the tool knows about people.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_hndformatmove\privacy\provider
 */
final class provider_test extends \core_privacy\tests\provider_testcase {
    /** @var \stdClass[] Two people. */
    private array $users;

    /** @var run[] User id => a run that each of them started. */
    private array $runs;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        foreach (range(0, 1) as $number) {
            $user = $this->getDataGenerator()->create_user();
            $this->users[$number] = $user;
            $this->runs[$user->id] = $this->getDataGenerator()->get_plugin_generator('tool_hndformatmove')->create_run([
                'courseids' => [$course->id],
                'userid' => $user->id,
                'status' => run::RUNNING,
                'state' => 'waiting',
            ]);
        }
    }

    /**
     * Who started each run, and what state it is in.
     *
     * @return array
     */
    private function read_runs(): array {
        return array_values(array_map(static function ($run) {
            $record = run::get($run->record->id)->record;
            return [(int) $record->userid, $record->status];
        }, $this->runs));
    }

    /**
     * The table and the files are named.
     */
    public function test_get_metadata(): void {
        $items = provider::get_metadata(new collection('tool_hndformatmove'))->get_collection();
        $names = array_map(static fn($item) => $item->get_name(), $items);
        $this->assertSame([run::TABLE, 'core_files'], $names);
        foreach ($items[0]->get_privacy_fields() as $string) {
            $this->assertTrue(get_string_manager()->string_exists($string, 'tool_hndformatmove'), $string);
        }
    }

    /**
     * People who started a run are found, and nobody else.
     */
    public function test_finds_people(): void {
        $context = \context_system::instance();
        $found = provider::get_contexts_for_userid($this->users[0]->id)->get_contextids();
        $this->assertEquals([$context->id], $found);
        $this->assertEmpty(provider::get_contexts_for_userid(get_admin()->id)->get_contextids());

        $userlist = new userlist($context, 'tool_hndformatmove');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing(array_column($this->users, 'id'), $userlist->get_userids());
    }

    /**
     * People get a list of their own runs.
     */
    public function test_export(): void {
        $context = \context_system::instance();
        $this->export_context_data_for_user($this->users[0]->id, $context, 'tool_hndformatmove');
        $data = writer::with_context($context)->get_data([get_string('pluginname', 'tool_hndformatmove')]);
        $this->assertCount(1, $data->runs);
        $this->assertSame(['Move', 'Working', 1], [$data->runs[0]->action, $data->runs[0]->status, $data->runs[0]->courses]);

        // Every field of the run that people get is also named in the privacy statement. The number of courses is counted.
        [$table] = provider::get_metadata(new collection('tool_hndformatmove'))->get_collection();
        $this->assertEqualsCanonicalizing(
            array_keys($table->get_privacy_fields()),
            array_merge(['userid'], array_diff(array_keys((array) $data->runs[0]), ['courses']))
        );
    }

    /**
     * Deleting takes the person off the run. The run stays, and stops because nobody is left to do its work.
     */
    public function test_delete_one_person(): void {
        $context = \context_system::instance();
        $contextlist = new approved_contextlist($this->users[0], 'tool_hndformatmove', [$context->id]);
        provider::delete_data_for_user($contextlist);
        $second = (int) $this->users[1]->id;
        $this->assertSame([[0, run::STOPPED], [$second, run::RUNNING]], $this->read_runs());

        provider::delete_data_for_users(new approved_userlist($context, 'tool_hndformatmove', [$second]));
        $this->assertSame([[0, run::STOPPED], [0, run::STOPPED]], $this->read_runs());
    }

    /**
     * Deleting for everybody leaves no name.
     */
    public function test_delete_everybody(): void {
        provider::delete_data_for_all_users_in_context(\context_system::instance());
        $this->assertSame([[0, run::STOPPED], [0, run::STOPPED]], $this->read_runs());
    }
}
