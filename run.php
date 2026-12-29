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
 * Shows one run: its trial, its progress and its results.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use tool_hndformatmove\local\controller;
use tool_hndformatmove\local\run;
use tool_hndformatmove\output\links;
use tool_hndformatmove\output\run_page;

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$id = required_param('id', PARAM_INT);
$page = max(0, optional_param('page', 0, PARAM_INT));
$action = optional_param('action', '', PARAM_ALPHA);

$url = links::to('run', ['id' => $id] + ($page ? ['page' => $page] : []));
navigation_node::override_active_url(links::to('index'));
admin_externalpage_setup('toolhndformatmove', '', ['id' => $id], $url);

$run = run::get($id);
if (!$run) {
    redirect(links::to('runs'), get_string('norun', 'tool_hndformatmove'), null, \core\output\notification::NOTIFY_WARNING);
}

if ($action !== '' && data_submitted()) {
    require_sesskey();
    $ticked = optional_param_array('courses', [], PARAM_INT);
    $controller = new controller();
    $next = null;
    try {
        switch ($action) {
            case 'startmove':
            case 'startcopy':
            case 'startback':
                $controller->start($id, $ticked, optional_param('onepage', 0, PARAM_BOOL));
                break;
            case 'include':
                $controller->include_courses($id, $ticked);
                break;
            case 'includeall':
                $controller->include_courses($id, null);
                break;
            case 'discard':
                $controller->discard($id);
                redirect(links::to('index'), get_string('discarded', 'tool_hndformatmove'));
                break;
            case 'stop':
                $controller->stop($id);
                break;
            case 'carryon':
                $controller->carry_on($id);
                break;
            case 'end':
                $controller->end($id);
                break;
            case 'back':
                $next = $controller->try_back($id, $ticked);
                break;
            case 'backall':
                $next = $controller->try_back($id);
                break;
            case 'tryagain':
                $next = $controller->try_again($id);
                break;
        }
    } catch (moodle_exception $error) {
        if ($error->errorcode !== 'nothingticked') {
            throw $error;
        }
        redirect($url, $error->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
    redirect($next ? links::to('run', ['id' => $next->record->id]) : $url);
}

$runpage = new run_page($run, $page);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pluginname', 'tool_hndformatmove'));
echo $OUTPUT->render(links::tabs('runs'));
echo $OUTPUT->render_from_template('tool_hndformatmove/run', $runpage->export_for_template($OUTPUT));
echo $OUTPUT->footer();
