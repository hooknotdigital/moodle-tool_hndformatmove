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
 * Lists all runs.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use tool_hndformatmove\output\links;
use tool_hndformatmove\output\runs_page;

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$page = max(0, optional_param('page', 0, PARAM_INT));

navigation_node::override_active_url(links::to('index'));
admin_externalpage_setup('toolhndformatmove', '', null, links::to('runs'));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pluginname', 'tool_hndformatmove'));
echo $OUTPUT->render(links::tabs('runs'));
echo $OUTPUT->render_from_template('tool_hndformatmove/runs', (new runs_page($page))->export_for_template($OUTPUT));
echo $OUTPUT->footer();
