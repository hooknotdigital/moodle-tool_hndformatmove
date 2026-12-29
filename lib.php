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

/**
 * Functions that Moodle calls.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use tool_hndformatmove\local\copy;

/**
 * Send a picture from a safe copy.
 *
 * @param stdClass $course The course.
 * @param stdClass|null $cm Not used.
 * @param context $context The context of the file.
 * @param string $filearea The file area.
 * @param array $args The id of the copy, the id of the section and the name of the file.
 * @param bool $forcedownload Whether the file must be saved and not shown.
 * @param array $options Options for sending the file.
 * @return bool False when there is no such file.
 */
function tool_hndformatmove_pluginfile(
    $course,
    $cm,
    $context,
    string $filearea,
    array $args,
    bool $forcedownload,
    array $options = []
): bool {
    if ($context->contextlevel != CONTEXT_COURSE || count($args) !== 3) {
        return false;
    }
    require_login();
    if (!has_capability('tool/hndformatmove:view', context_system::instance())) {
        return false;
    }
    [$copyid, $sectionid, $filename] = $args;
    $copy = copy::get((int) $copyid);
    $areas = $copy?->get_source()?->get_file_areas() ?? [];
    if (!isset($areas[$filearea]) || $copy->record->courseid != $context->instanceid) {
        return false;
    }
    $file = get_file_storage()->get_file(
        $context->id,
        'tool_hndformatmove',
        $filearea,
        $copy->record->id,
        '/' . (int) $sectionid . '/',
        $filename
    );
    if (!$file || $file->is_directory()) {
        return false;
    }
    // Other types, such as SVG, can hold scripts.
    $isplain = in_array($file->get_mimetype(), ['image/gif', 'image/jpeg', 'image/png', 'image/webp'], true);
    send_stored_file($file, DAYSECS, 0, $forcedownload || !$isplain, ['cacheability' => 'private'] + $options);
    return true;
}
