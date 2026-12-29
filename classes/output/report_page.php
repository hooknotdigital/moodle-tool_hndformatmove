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

namespace tool_hndformatmove\output;

use core\output\checkbox_toggleall;
use core\output\renderable;
use core\output\renderer_base;
use core\output\templatable;
use core\url;
use tool_hndformatmove\local\controller;
use tool_hndformatmove\local\course_report;
use tool_hndformatmove\local\fault;
use tool_hndformatmove\local\formats;
use tool_hndformatmove\local\words;

/**
 * The page with all courses and what their formats keep for them.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_page implements renderable, templatable {
    /** @var string The name that joins the tick box for all courses to the others. */
    private const TOGGLE = 'tool_hndformatmove';

    /** @var array Format => number of courses. */
    private array $formats;

    /**
     * Set what the page shows.
     *
     * @param array $filters The filters: format, category, name and show.
     * @param int $page Which page of the list, from 0.
     */
    public function __construct(
        /** @var array The filters: format, category, name and show. */
        private readonly array $filters,
        /** @var int Which page of the list, from 0. */
        private readonly int $page,
    ) {
        $this->formats = course_report::count_formats();
    }

    #[\Override]
    public function export_for_template(renderer_base $output) {
        global $CFG;

        $report = new course_report($this->filters);
        $count = $report->count();
        $rows = array_values($report->get_rows($this->page * links::PERPAGE, links::PERPAGE));
        $faults = array_map(static fn($source) => $source->get_faults(), formats::instance()->get_sources());
        $canmove = has_capability(controller::CAPABILITY, \context_system::instance());
        $movable = match (true) {
            !$canmove => 0,
            $report->is_all_movable() => $count,
            default => $report->count(true),
        };
        $hasticks = $canmove && array_filter($rows, fn($row) => $this->is_source($row->format));
        $categories = \core_course_category::make_categories_list();
        $toggle = new checkbox_toggleall(self::TOGGLE, true, [
            'id' => 'tool_hndformatmove-all',
            'name' => 'all',
            'value' => 1,
            'label' => get_string('selectall'),
            'classes' => 'm-1',
        ]);
        return [
            'boxes' => array_slice($this->get_boxes($faults), 0, 2),
            'formats' => $this->get_formats($faults),
            'faults' => $this->get_faults($faults),
            'filter' => $this->get_filter_form($categories),
            'count' => words::counted('coursecount', $count),
            'hascourses' => $count > 0,
            'hasactive' => (bool) $CFG->gradebookroles,
            'activehelp' => $output->help_icon('colactive', 'tool_hndformatmove'),
            'rows' => array_map(fn($row) => $this->get_row($row, $categories, $canmove ? $output : null), $rows),
            'canmove' => $hasticks,
            'toggle' => $hasticks ? $output->render($toggle) : '',
            'action' => links::to('index')->out(false),
            'sesskey' => sesskey(),
            'hidden' => $this->get_hidden_fields(),
            'canmoveall' => $movable > 0,
            'trymoveall' => words::counted('trymoveall', $movable),
            'trycopyall' => words::counted('trycopyall', $movable),
            'paging' => $output->paging_bar($count, $this->page, links::PERPAGE, links::to('index', $this->filters)),
            'download' => $count ? $output->download_dataformat_selector(
                get_string('downloadlist', 'tool_hndformatmove'),
                links::to('index')->out(false),
                'dataformat',
                $this->filters
            ) : '',
        ];
    }

    /**
     * Whether courses in a format can be moved or copied.
     *
     * @param string $format The format.
     * @return bool
     */
    private function is_source(string $format): bool {
        return formats::instance()->get_source($format) !== null;
    }

    /**
     * The messages above the list, the worst first.
     *
     * @param array $faults Format => its faults.
     * @return array
     */
    private function get_boxes(array $faults): array {
        $boxes = [];
        $default = get_config('moodlecourse', 'format');
        foreach (formats::instance()->get_sources() as $format => $source) {
            $a = ['from' => $source->get_name(), 'default' => formats::instance()->get_name((string) $default)];
            $count = $this->formats[$format] ?? 0;
            if (!$count) {
                if (get_config('format_' . $format, 'version')) {
                    $boxes[] = $this->make_box('nolongerused', $a, [], $this->make_link('manageformats', 'manageformats'));
                }
                continue;
            }
            if (!$source->are_files_present()) {
                $boxes[] = $this->make_box('warnfilesmissing', $a, [words::counted('warnfilesmissing_desc', $count, $a)]);
            }
            $copied = course_report::count_copied($format);
            $lines = [words::counted('warnuninstall_desc', $count, $a)];
            if ($default === $format) {
                $lines = [get_string('warnuninstall_refused', 'tool_hndformatmove', $a)];
            }
            $lines[] = get_string('warnuninstall_copies', 'tool_hndformatmove', [
                'with' => words::number($copied),
                'without' => words::number($count - $copied),
            ]);
            if ($copied) {
                $lines[] = get_string('warnuninstall_copydate', 'tool_hndformatmove');
            }
            $lines[] = get_string('warnuninstall_keeplist', 'tool_hndformatmove');
            $show = ['format' => $format, 'show' => 'nocopy'];
            $boxes[] = $this->make_box('warnuninstall', $a, $lines, $copied < $count ? [
                'url' => links::to('index', $show)->out(false),
                'text' => get_string('showwithoutcopy', 'tool_hndformatmove'),
            ] : null);

            foreach ([fault::NOW => 'faultsnow', fault::AHEAD => 'faultsahead'] as $when => $string) {
                $found = count(array_filter($faults[$format], static fn($fault) => $fault->when === $when));
                if ($found) {
                    $boxes[] = [
                        'title' => words::counted($string, $found, $a),
                        'lines' => [],
                        'link' => [
                            'url' => '#tool_hndformatmove-faults',
                            'text' => get_string('whatiswrong', 'tool_hndformatmove'),
                        ],
                    ];
                }
            }
            if ($default === $format) {
                $boxes[] = $this->make_box('warndefault', $a, [], $this->make_link('coursesettings', 'coursesettings'));
            }
        }
        return $boxes;
    }

    /**
     * Make one message.
     *
     * @param string $title The name of the string.
     * @param array $a Values in the string.
     * @param array $lines More sentences.
     * @param array|null $link Object with url and text.
     * @return array
     */
    private function make_box(string $title, array $a, array $lines, ?array $link = null): array {
        return ['title' => get_string($title, 'tool_hndformatmove', $a), 'lines' => $lines, 'link' => $link];
    }

    /**
     * Make a link to a page of settings.
     *
     * @param string $section The page.
     * @param string $string The name of the string.
     * @return array
     */
    private function make_link(string $section, string $string): array {
        return [
            'url' => (new url('/admin/settings.php', ['section' => $section]))->out(false),
            'text' => get_string($string, 'tool_hndformatmove'),
        ];
    }

    /**
     * The table of formats.
     *
     * @param array $faults Format => its faults.
     * @return array
     */
    private function get_formats(array $faults): array {
        $rows = [];
        foreach ($this->formats as $format => $count) {
            $known = formats::instance();
            if ($known->is_from_moodle($format)) {
                $state = get_string('partofmoodle', 'tool_hndformatmove');
            } else if (\core_component::get_plugin_directory('format', $format) === null) {
                $state = get_string('filesmissing', 'tool_hndformatmove');
            } else if (!empty($faults[$format])) {
                $state = words::counted('faultsfound', count($faults[$format]));
            } else if ($known->is_not_declared($format)) {
                $state = get_string('notdeclared', 'tool_hndformatmove');
            } else {
                $state = get_string('nofaultsfound', 'tool_hndformatmove');
            }
            $rows[] = [
                'name' => $known->get_name($format),
                'version' => $known->is_from_moodle($format) ? '' : (string) get_config('format_' . $format, 'version'),
                'count' => words::number($count),
                'state' => $state,
                'url' => links::to('index', ['format' => $format])->out(false),
            ];
        }
        return $rows;
    }

    /**
     * The part that explains faults.
     *
     * @param array $faults Format => its faults.
     * @return array
     */
    private function get_faults(array $faults): array {
        $parts = [];
        foreach (array_filter($faults) as $format => $found) {
            $a = ['from' => formats::instance()->get_name($format), 'to' => formats::instance()->get_default_target()->get_name()];
            $isahead = !array_filter($found, static fn($fault) => $fault->when === fault::NOW);
            $parts[] = [
                'title' => words::counted('faultsof', count($found), $a),
                'faults' => array_map(static fn($fault) => [
                    'text' => get_string('fault_' . $fault->key, 'tool_hndformatmove'),
                    'when' => get_string('faultwhen_' . $fault->when, 'tool_hndformatmove'),
                    'cause' => get_string('fault_' . $fault->key . '_cause', 'tool_hndformatmove'),
                    'where' => get_string('faultwhere', 'tool_hndformatmove', $fault->where),
                ], $found),
                'choices' => array_map(
                    static fn($choice) => get_string($choice, 'tool_hndformatmove', $a),
                    [...($isahead ? ['choice_stay'] : []), 'choice_mended', 'choice_move']
                ),
            ];
        }
        return $parts;
    }

    /**
     * The form with the filters.
     *
     * @param array $categories Category id => path as HTML.
     * @return array
     */
    private function get_filter_form(array $categories): array {
        global $CFG;

        $known = formats::instance();
        $formats = array_keys($this->formats);
        $names = array_combine($formats, array_map(static fn($format) => $known->get_name($format), $formats));
        $show = array_map(static fn($value) => get_string('show_' . $value, 'tool_hndformatmove'), course_report::SHOW);
        $all = get_string('all', 'tool_hndformatmove');
        return [
            'url' => links::to('index')->out(false),
            'clearurl' => links::to('index', ['format' => course_report::ALLFORMATS])->out(false),
            'name' => $this->filters['name'],
            // Moodle 5.0 gave lists another class and reports the old one as outdated.
            'selectclass' => $CFG->branch >= 500 ? 'form-select' : 'custom-select',
            'formats' => $this->get_options([course_report::ALLFORMATS => $all] + $names, 'format'),
            'categories' => $this->get_options([0 => $all] + $categories, 'category'),
            'shows' => $this->get_options(array_combine(course_report::SHOW, $show), 'show'),
        ];
    }

    /**
     * The options of a list.
     *
     * @param array $options Value => HTML of the text.
     * @param string $filter Which filter it is.
     * @return array
     */
    private function get_options(array $options, string $filter): array {
        $selected = (string) ($this->filters[$filter] ?: array_key_first($options));
        return array_map(static fn($value, $text) => [
            'value' => $value,
            'text' => $text,
            'selected' => (string) $value === $selected,
        ], array_keys($options), $options);
    }

    /**
     * The filters as hidden fields, for buttons that act on the whole list.
     *
     * @return array
     */
    private function get_hidden_fields(): array {
        return array_map(
            static fn($name, $value) => ['name' => $name, 'value' => $value],
            array_keys($this->filters),
            $this->filters
        );
    }

    /**
     * One course in the list.
     *
     * @param \stdClass $course What the report gave.
     * @param array $categories Category id => path as HTML.
     * @param renderer_base|null $output What draws the tick box. Null for people who may not change courses.
     * @return array
     */
    private function get_row(\stdClass $course, array $categories, ?renderer_base $output): array {
        $counts = $course->counts;
        $notes = [];
        if ($course->isinrun) {
            $notes[] = get_string('note_inrun', 'tool_hndformatmove');
        }
        if ($course->copy) {
            $notes[] = $course->copy->ismoved
                ? get_string('note_moved', 'tool_hndformatmove', words::day($course->copy->timemoved))
                : get_string('note_copy', 'tool_hndformatmove', words::day($course->copy->timecreated));
        }
        if ($counts->unnamed) {
            $notes[] = words::counted('note_unnamed', $counts->unnamed);
        }
        if ($counts->missing) {
            $notes[] = words::counted('note_missing', $counts->missing);
        }
        if ($counts->oldstore) {
            $notes[] = get_string('note_oldstore', 'tool_hndformatmove');
        }
        $name = links::course_name($course);
        $tick = new checkbox_toggleall(self::TOGGLE, false, [
            'id' => "tool_hndformatmove-course-$course->id",
            'name' => 'courses[]',
            'value' => $course->id,
            'label' => get_string('selectcourse', 'tool_hndformatmove', $name),
            'classes' => 'm-1',
            'labelclasses' => 'accesshide',
        ]);
        return [
            'tick' => $output && $this->is_source($course->format) ? $output->render($tick) : '',
            'name' => $name,
            'url' => (new url('/course/view.php', ['id' => $course->id]))->out(false),
            'hidden' => !$course->visible,
            'category' => $categories[$course->category] ?? '',
            'format' => formats::instance()->get_name($course->format),
            'sections' => words::number($counts->sections),
            'isknown' => $counts->pictures !== null,
            'pictures' => words::number((int) $counts->pictures),
            'icons' => words::number((int) $counts->icons),
            'hasactive' => $counts->active !== null,
            'active' => words::number((int) $counts->active),
            'notes' => implode(', ', array_slice($notes, 0, 2)),
        ];
    }

    /**
     * The columns of the downloaded list.
     *
     * @return array Key => heading.
     */
    public static function get_download_columns(): array {
        $columns = ['courseid', 'fullname', 'shortname', 'idnumber', 'category', 'format', 'visible', 'sections', 'unnamed',
            'pictures', 'icons', 'active', 'copied', 'moved'];
        $headings = array_map(static fn($column) => get_string('download_' . $column, 'tool_hndformatmove'), $columns);
        return array_combine($columns, $headings);
    }

    /**
     * Turn a course into a row of the downloaded list.
     *
     * @param \stdClass $course What the report gave.
     * @param array $categories Category id => path as HTML.
     * @return array
     */
    public static function get_download_row(\stdClass $course, array $categories): array {
        $options = ['context' => \context_course::instance($course->id), 'escape' => false];
        $day = static fn($time) => $time ? words::day($time) : '';
        return [
            'courseid' => $course->id,
            'fullname' => format_string($course->fullname, true, $options),
            'shortname' => format_string($course->shortname, true, $options),
            'idnumber' => $course->idnumber,
            'category' => html_entity_decode($categories[$course->category] ?? '', ENT_QUOTES),
            'format' => formats::instance()->get_name($course->format),
            'visible' => get_string($course->visible ? 'yes' : 'no'),
            'sections' => $course->counts->sections,
            'unnamed' => $course->counts->unnamed,
            // An empty cell says that the number is not known.
            'pictures' => $course->counts->pictures ?? '',
            'icons' => $course->counts->icons ?? '',
            'active' => $course->counts->active ?? '',
            'copied' => $day($course->copy->timecreated ?? 0),
            'moved' => $day($course->copy?->ismoved ? $course->copy->timemoved : 0),
        ];
    }
}
