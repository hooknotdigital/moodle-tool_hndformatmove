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

use tool_hndformatmove\local\copier;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/move_testcase.php');

#[\PHPUnit\Framework\Attributes\CoversFunction('tool_hndformatmove_pluginfile')]
/**
 * Tests of who gets pictures from copies.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::tool_hndformatmove_pluginfile
 */
final class lib_test extends move_testcase {
    /**
     * Ask for a picture.
     *
     * @param \stdClass $course The course whose context is used.
     * @param string $area The file area.
     * @param array $args The rest of the address.
     * @return bool
     */
    private function ask(\stdClass $course, string $area, array $args): bool {
        global $CFG;

        require_once($CFG->dirroot . "/$CFG->admin/tool/hndformatmove/lib.php");
        return tool_hndformatmove_pluginfile($course, null, \context_course::instance($course->id), $area, $args, false);
    }

    /**
     * People without the permission, and addresses that were put together by hand, get nothing.
     */
    public function test_refuses_everybody_else(): void {
        $course = $this->generator->create_tiles_course();
        $other = $this->generator->create_tiles_course();
        $this->generator->create_picture(['courseid' => $course->id, 'section' => 1]);
        $sectionid = $this->generator->get_section_id($course->id, 1);
        $copyid = (new copier())->take($course->id, $this->tiles)->record->id;
        $good = [(string) $copyid, (string) $sectionid, 'photo.png'];

        $this->assertFalse($this->ask($other, 'tilephoto', $good));
        $this->assertFalse($this->ask($course, 'anotherarea', $good));
        $this->assertFalse($this->ask($course, 'tilephoto', [$copyid + 1, $sectionid, 'photo.png']));
        $this->assertFalse($this->ask($course, 'tilephoto', [$copyid, $sectionid, 'another.png']));
        $this->assertFalse($this->ask($course, 'tilephoto', [$copyid, 'photo.png']));

        // A teacher of the course sees the tiles there, but the copies are for people who look after the site.
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
        $this->assertFalse($this->ask($course, 'tilephoto', $good));
    }
}
