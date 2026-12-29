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

namespace tool_hndformatmove\task;

use tool_hndformatmove\local\run;
use tool_hndformatmove\local\worker;

/**
 * Starts the work again when a worker died, and deletes trials that nobody started.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class keep_going extends \core\task\scheduled_task {
    #[\Override]
    public function get_name() {
        return get_string('task_keepgoing', 'tool_hndformatmove');
    }

    #[\Override]
    public function execute() {
        global $DB;

        worker::revive();
        $old = $DB->get_records_select(
            run::TABLE,
            'status IN (:preparing, :ready) AND timecreated < :before',
            ['preparing' => run::PREPARING, 'ready' => run::READY, 'before' => time() - 30 * DAYSECS]
        );
        foreach ($old as $record) {
            (new run($record))->discard();
        }
    }
}
