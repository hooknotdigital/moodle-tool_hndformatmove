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
 * Lists the safe copies, and shows one of them.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use tool_hndformatmove\local\controller;
use tool_hndformatmove\local\copy;
use tool_hndformatmove\local\formats;
use tool_hndformatmove\local\words;
use tool_hndformatmove\output\copy_page;
use tool_hndformatmove\output\kept_page;
use tool_hndformatmove\output\links;

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$id = optional_param('id', 0, PARAM_INT);
$name = optional_param('name', '', PARAM_TEXT);
$page = max(0, optional_param('page', 0, PARAM_INT));
$action = optional_param('action', '', PARAM_ALPHA);

navigation_node::override_active_url(links::to('index'));
admin_externalpage_setup('toolhndformatmove', '', null, links::to('kept', $id ? ['id' => $id] : []));

$copy = $id ? copy::get($id) : null;
if ($id && (!$copy || !$DB->record_exists('course', ['id' => $copy->record->courseid]))) {
    redirect(links::to('kept'), get_string('reason_nocopy', 'tool_hndformatmove'), null, \core\output\notification::NOTIFY_WARNING);
}

$question = '';
if ($copy && $action !== '' && data_submitted()) {
    require_sesskey();
    $controller = new controller();
    if ($action === 'back') {
        redirect(links::to('run', ['id' => $controller->try_copy_back($id)->record->id]));
    } else if ($action === 'deletenow') {
        $controller->delete_copy($id);
        redirect(links::to('kept'), get_string('copydeleted', 'tool_hndformatmove'));
    } else if ($action === 'delete') {
        require_capability(controller::CAPABILITY, context_system::instance());
        if (controller::is_copy_in_use($copy)) {
            redirect($PAGE->url, get_string('copyinuse', 'tool_hndformatmove'), null, \core\output\notification::NOTIFY_ERROR);
        }
        $question = $OUTPUT->confirm(
            get_string('deletecopy_confirm', 'tool_hndformatmove', [
                'course' => links::course_name(get_course($copy->record->courseid)),
                'pictures' => words::number($copy->record->pictures),
                'icons' => words::number($copy->record->icons),
                'from' => formats::instance()->get_name($copy->record->sourceformat),
            ]),
            links::to('kept', ['id' => $id, 'action' => 'deletenow']),
            links::to('kept', ['id' => $id])
        );
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pluginname', 'tool_hndformatmove'));
echo $OUTPUT->render(links::tabs('kept'));
if ($question !== '') {
    echo $question;
} else if ($copy) {
    echo $OUTPUT->render_from_template('tool_hndformatmove/keptcopy', (new copy_page($copy))->export_for_template($OUTPUT));
} else {
    echo $OUTPUT->render_from_template('tool_hndformatmove/kept', (new kept_page($name, $page))->export_for_template($OUTPUT));
}
echo $OUTPUT->footer();
