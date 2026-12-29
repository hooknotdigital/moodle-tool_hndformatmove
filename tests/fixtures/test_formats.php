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

use tool_hndformatmove\local\formats;
use tool_hndformatmove\local\source;

/**
 * The list of formats with a source that a test controls.
 *
 * @package    tool_hndformatmove
 * @category   test
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class test_formats extends formats {
    /**
     * Use another source in place of the real one.
     *
     * @param source $source The source.
     */
    public function __construct(source $source) {
        parent::__construct();
        $this->add($source);
    }
}
