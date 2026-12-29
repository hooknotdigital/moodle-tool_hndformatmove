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

use tool_hndformatmove\local\copy;
use tool_hndformatmove\local\source\tiles;

/**
 * The real reader of Tiles, with answers that a test can choose for what depends on the server.
 *
 * @package    tool_hndformatmove
 * @category   test
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class test_tiles extends tiles {
    /** @var string|null The folder that is taken for the one of Tiles. Null when its files are gone. */
    public ?string $directory = __DIR__;

    /** @var string|null Why courses cannot go back to Tiles. */
    public ?string $notready = null;

    /** @var bool Whether this Moodle has the script that Tiles asks for. */
    public bool $hasmodalfactory = true;

    /** @var bool Whether this Moodle has the class that Tiles asks for. */
    public bool $hasmustachealias = true;

    /** @var string|null When put_back() fails: "before" or "after" its work. */
    public ?string $failure = null;

    /** @var bool Whether counting pictures and icons fails. */
    public bool $countfails = false;

    /** @var bool[] Course id => whether a transaction was still open when the caches of the course were emptied. */
    public array $emptied = [];

    #[\Override]
    protected function get_directory(): ?string {
        return $this->directory;
    }

    #[\Override]
    public function is_ready_for_return(): ?string {
        return $this->directory === null ? 'sourcefilesmissing' : $this->notready;
    }

    #[\Override]
    protected function has_modal_factory(): bool {
        return $this->hasmodalfactory;
    }

    #[\Override]
    protected function has_mustache_alias(): bool {
        return $this->hasmustachealias;
    }

    #[\Override]
    public function count_items(array $courseids): array {
        if ($this->countfails) {
            throw new \coding_exception('Failed on purpose with a secret in the text');
        }
        return parent::count_items($courseids);
    }

    #[\Override]
    public function clear_caches(int $courseid): void {
        global $DB;

        $this->emptied[$courseid] = $DB->is_transaction_started();
        parent::clear_caches($courseid);
    }

    #[\Override]
    public function put_back(int $courseid, copy $copy): void {
        if ($this->failure === 'before') {
            throw new \coding_exception('Failed on purpose with a secret in the text');
        }
        parent::put_back($courseid, $copy);
        if ($this->failure === 'after') {
            throw new \coding_exception('Failed on purpose with a secret in the text');
        }
    }
}
