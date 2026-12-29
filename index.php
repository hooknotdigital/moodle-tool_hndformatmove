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
 * Lists all courses with what their formats keep for them.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use tool_hndformatmove\local\controller;
use tool_hndformatmove\local\course_report;
use tool_hndformatmove\local\formats;
use tool_hndformatmove\local\run;
use tool_hndformatmove\output\links;
use tool_hndformatmove\output\report_page;

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$format = optional_param('format', '', PARAM_ALPHANUMEXT);
$show = optional_param('show', 'all', PARAM_ALPHA);
$filters = [
    'format' => $format,
    'category' => optional_param('category', 0, PARAM_INT),
    'name' => optional_param('name', '', PARAM_TEXT),
    'show' => in_array($show, course_report::SHOW, true) ? $show : 'all',
];
$page = max(0, optional_param('page', 0, PARAM_INT));
$action = optional_param('action', '', PARAM_ALPHA);
$dataformat = optional_param('dataformat', '', PARAM_ALPHA);

admin_externalpage_setup('toolhndformatmove', '', null, links::to('index'));
if ($format === '') {
    // On the first visit the list starts with a format that courses may have to leave.
    $used = array_intersect(array_keys(course_report::count_formats()), array_keys(formats::instance()->get_sources()));
    $filters['format'] = reset($used) ?: course_report::ALLFORMATS;
}
$PAGE->set_url(links::to('index', $filters));

if ($dataformat !== '') {
    require_sesskey();
    $categories = core_course_category::make_categories_list();
    \core\dataformat::download_data(
        'courses',
        $dataformat,
        report_page::get_download_columns(),
        (new course_report($filters))->get_all_rows(),
        static fn($course) => report_page::get_download_row($course, $categories)
    );
    exit;
}

if ($action !== '' && data_submitted()) {
    require_sesskey();
    $ticked = optional_param_array('courses', [], PARAM_INT);
    try {
        $controller = new controller();
        $run = match ($action) {
            'trymove' => $controller->try_courses(run::MOVE, $ticked),
            'trymoveall' => $controller->try_list(run::MOVE, $filters),
            'trycopy' => $controller->try_courses(run::COPY, $ticked),
            'trycopyall' => $controller->try_list(run::COPY, $filters),
            default => throw new coding_exception('There is no such action.'),
        };
    } catch (moodle_exception $error) {
        if (!in_array($error->errorcode, ['nothingticked', 'toomany'], true)) {
            throw $error;
        }
        redirect($PAGE->url, $error->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
    redirect(links::to('run', ['id' => $run->record->id]));
}

$report = new report_page($filters, $page);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pluginname', 'tool_hndformatmove'));
echo $OUTPUT->render(links::tabs('index'));
echo $OUTPUT->render_from_template('tool_hndformatmove/report', $report->export_for_template($OUTPUT));
echo $OUTPUT->footer();
