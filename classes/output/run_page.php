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

use core\output\renderable;
use core\output\renderer_base;
use core\output\templatable;
use core\url;
use tool_hndformatmove\local\controller;
use tool_hndformatmove\local\course_report;
use tool_hndformatmove\local\fault;
use tool_hndformatmove\local\formats;
use tool_hndformatmove\local\run;
use tool_hndformatmove\local\words;

/**
 * The page about one run: its trial, its progress and its results.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class run_page implements renderable, templatable {
    /** @var string[] The states of a course, in the order in which they are listed. */
    private const STATES = ['failed', 'held', 'ask', 'skipped', 'running', 'waiting', 'ready', 'done', 'left', 'new'];

    /** @var array State => number of courses. */
    private array $states;

    /** @var array Names of the formats, for sentences. */
    private array $names;

    /** @var array Course id => id of the copy, for all courses that can go back from here. */
    private array $moved = [];

    /**
     * Set what the page shows.
     *
     * @param run $run The run.
     * @param int $page Which page of its courses, from 0.
     */
    public function __construct(
        /** @var run The run. */
        private readonly run $run,
        /** @var int Which page of its courses, from 0. */
        private readonly int $page,
    ) {
        $this->states = $run->count_states();
        $this->names = [
            'from' => formats::instance()->get_name($run->record->sourceformat),
            'to' => $run->record->targetformat ? formats::instance()->get_name($run->record->targetformat) : '',
        ];
        if ($run->record->action === run::MOVE && $run->record->status === run::FINISHED) {
            $this->moved = $run->find_moved();
        }
    }

    /**
     * What the run does, in a few words.
     *
     * @return string
     */
    public function get_title(): string {
        $kind = in_array($this->run->record->status, [run::PREPARING, run::READY]) ? 'trial_' : 'run_';
        return words::counted($kind . $this->run->record->action, array_sum($this->states), $this->names);
    }

    #[\Override]
    public function export_for_template(renderer_base $output) {
        $record = $this->run->record;
        $canmove = has_capability(controller::CAPABILITY, \context_system::instance());
        $istrial = $record->status === run::READY;
        $total = array_sum($this->states);
        $rows = $this->read_rows();
        $context = [
            'title' => $this->get_title(),
            'action' => links::to('run', ['id' => $record->id])->out(false),
            'sesskey' => sesskey(),
            'page' => $this->page,
            'canmove' => $canmove,
            'states' => $this->get_states(),
            'reason' => $record->reason ? $this->get_reason($record->reason, []) : '',
            'istrial' => $istrial,
            'rows' => array_map(fn($row) => $this->get_row($row, $canmove, $istrial), $rows),
            'hasrows' => (bool) $rows,
            'paging' => $output->paging_bar($total, $this->page, links::PERPAGE, links::to('run', ['id' => $record->id])),
            'refreshurl' => links::to('run', ['id' => $record->id, 'page' => $this->page])->out(false),
        ];
        return $context + match ($record->status) {
            run::PREPARING => ['preparing' => $this->get_preparing($total), 'buttons' => [$this->make_button('discard')]],
            run::READY => $this->get_trial(),
            run::RUNNING => ['progress' => $this->get_progress($total), 'buttons' => [$this->make_button('stop', 'btn-primary')]],
            run::STOPPED => [
                'progress' => ['text' => get_string('runstate_stopped', 'tool_hndformatmove') . '.', 'now' => '', 'quiet' => ''],
                'buttons' => [$this->make_button('carryon', 'btn-primary'), $this->make_button('end')],
            ],
            default => $this->get_result(),
        };
    }

    /**
     * Read the courses on this page of the list.
     *
     * @return array
     */
    private function read_rows(): array {
        global $DB;

        $order = '';
        foreach (self::STATES as $place => $state) {
            $order .= " WHEN '$state' THEN $place";
        }
        $context = \context_helper::get_preload_record_columns_sql('ctx');
        $rows = $DB->get_records_sql(
            "SELECT rc.id AS rowid, rc.courseid AS id, rc.status, rc.reason, rc.details, c.fullname, $context
               FROM {tool_hndformatmove_course} rc
          LEFT JOIN {course} c ON c.id = rc.courseid
          LEFT JOIN {context} ctx ON ctx.instanceid = c.id AND ctx.contextlevel = :level
              WHERE rc.runid = :runid
           ORDER BY CASE rc.status $order END, rc.id",
            ['level' => CONTEXT_COURSE, 'runid' => $this->run->record->id],
            $this->page * links::PERPAGE,
            links::PERPAGE
        );
        foreach ($rows as $row) {
            if ($row->fullname !== null) {
                \context_helper::preload_from_record($row);
            }
            $row->details = (array) json_decode((string) $row->details, true);
        }
        return array_values($rows);
    }

    /**
     * How many courses are in each state, in words.
     *
     * @return string[]
     */
    private function get_states(): array {
        $lines = [];
        foreach (array_intersect(self::STATES, array_keys($this->states)) as $state) {
            $lines[] = get_string('statecount', 'tool_hndformatmove', [
                'state' => get_string('state_' . $state, 'tool_hndformatmove'),
                'count' => words::number($this->states[$state]),
            ]);
        }
        return $lines;
    }

    /**
     * A reason in words.
     *
     * @param string $reason The key of the reason.
     * @param array $details What the trial noted about the course.
     * @return string
     */
    private function get_reason(string $reason, array $details): string {
        $changes = $details['changes'] ?? [];
        $a = $this->names;
        $a['format'] = isset($changes['format']) ? formats::instance()->get_name($changes['format']) : '';
        $a['settings'] = words::number($changes['settings'] ?? 0);
        return get_string('reason_' . $reason, 'tool_hndformatmove', $a);
    }

    /**
     * What changed in a course since it was moved, in words.
     *
     * @param array $changes What shape::get_changes() gave.
     * @return string[]
     */
    private function get_changes(array $changes): array {
        $lines = [];
        $target = formats::instance()->get_default_target()->get_name();
        foreach ($changes as $kind => $value) {
            if ($kind === 'format') {
                $lines[] = get_string('change_format', 'tool_hndformatmove', [
                    'format' => formats::instance()->get_name($value),
                    'settings' => words::number($changes['settings'] ?? 0),
                ] + $this->names);
            } else if ($kind === 'already' || $kind === 'notours') {
                $lines[] = get_string('change_' . $kind, 'tool_hndformatmove', $this->names);
            } else if ($kind === 'newer') {
                $lines[] = get_string('change_newer', 'tool_hndformatmove', words::day($value));
            } else if ($kind !== 'settings' || !isset($changes['format'])) {
                $lines[] = words::counted('change_' . $kind, $value, ['to' => $target]);
            }
        }
        return $lines;
    }

    /**
     * One course in the list.
     *
     * @param \stdClass $row What read_rows() gave.
     * @param bool $canmove Whether the person may change courses.
     * @param bool $istrial Whether the run is a trial.
     * @return array
     */
    private function get_row(\stdClass $row, bool $canmove, bool $istrial): array {
        $details = $row->details;
        $facts = [];
        foreach (['sections', 'pictures', 'icons', 'unnamed', 'active'] as $fact) {
            if ($istrial && isset($details[$fact])) {
                $facts[] = get_string('fact_' . $fact, 'tool_hndformatmove', words::number($details[$fact]));
            }
        }
        return [
            'id' => $row->id,
            'name' => links::course_name($row),
            'url' => $row->fullname === null ? null : (new url('/course/view.php', ['id' => $row->id]))->out(false),
            'state' => get_string('state_' . $row->status, 'tool_hndformatmove'),
            'reason' => $row->reason ? $this->get_reason($row->reason, $details) : '',
            'cantick' => $canmove && $row->fullname !== null
                && (isset($this->moved[$row->id]) || ($istrial && $row->status === 'ask')),
            'facts' => $facts,
            'changes' => $istrial && $row->status !== 'held' ? $this->get_changes($details['changes'] ?? []) : [],
        ];
    }

    /**
     * Make a button.
     *
     * @param string $action What it does. The string has the same name with "button_" before it.
     * @param string $class How it looks.
     * @param string|null $text The text, when it has a number in it.
     * @return array
     */
    private function make_button(string $action, string $class = 'btn-secondary', ?string $text = null): array {
        return [
            'action' => $action,
            'class' => $class,
            'text' => $text ?? get_string('button_' . $action, 'tool_hndformatmove', $this->names),
        ];
    }

    /**
     * How far a long trial has got.
     *
     * @param int $total How many courses there are.
     * @return string
     */
    private function get_preparing(int $total): string {
        return get_string('preparing', 'tool_hndformatmove', [
            'done' => words::number($total - ($this->states['new'] ?? 0)),
            'all' => words::number($total),
        ]);
    }

    /**
     * How far the work has got.
     *
     * @param int $total How many courses there are.
     * @return array
     */
    private function get_progress(int $total): array {
        global $DB;

        $open = ($this->states['waiting'] ?? 0) + ($this->states['running'] ?? 0);
        $aside = ($this->states['held'] ?? 0) + ($this->states['left'] ?? 0);
        $quiet = intdiv(time() - $this->run->record->timeactive, MINSECS);
        $now = $DB->get_record_sql(
            "SELECT c.id, c.fullname
               FROM {tool_hndformatmove_course} rc
               JOIN {course} c ON c.id = rc.courseid
              WHERE rc.runid = :runid AND rc.status = 'running'",
            ['runid' => $this->run->record->id],
            IGNORE_MULTIPLE
        );
        return [
            'text' => get_string('progress', 'tool_hndformatmove', [
                'done' => words::number($total - $open - $aside),
                'all' => words::number($total - $aside),
            ]),
            'now' => $now ? get_string('progressnow', 'tool_hndformatmove', links::course_name($now)) : '',
            'quiet' => $quiet >= 10 ? words::counted('cronquiet', $quiet) : '',
        ];
    }

    /**
     * Add up what the trial found in the courses that can go on.
     *
     * @return \stdClass
     */
    private function get_totals(): \stdClass {
        global $DB;

        $totals = (object) array_fill_keys(['pictures', 'icons', 'unnamed', 'missing', 'hiddenlisted', 'stuck', 'used'], 0);
        $rows = $DB->get_recordset_select(
            run::COURSES,
            "runid = :runid AND status IN ('ready', 'ask')",
            ['runid' => $this->run->record->id],
            '',
            'id, details'
        );
        foreach ($rows as $row) {
            $details = (array) json_decode((string) $row->details, true);
            foreach (['pictures', 'icons', 'unnamed', 'missing', 'hiddenlisted', 'stuck'] as $name) {
                $totals->$name += (int) ($details[$name] ?? 0);
            }
            $totals->used += empty($details['active']) ? 0 : 1;
        }
        $rows->close();
        return $totals;
    }

    /**
     * What a trial says.
     *
     * @return array
     */
    private function get_trial(): array {
        $action = $this->run->record->action;
        $totals = $this->get_totals();
        $kept = $this->names + ['pictures' => words::number($totals->pictures), 'icons' => words::number($totals->icons)];
        $parts = [];
        if ($action === run::MOVE) {
            $target = $this->run->get_target();
            $parts[] = $this->make_part('staysame', [get_string('staysame_desc', 'tool_hndformatmove')]);
            if ($totals->pictures + $totals->icons && !$target->shows_pictures()) {
                $parts[] = $this->make_part('keptnotshown', [get_string('keptnotshown_desc', 'tool_hndformatmove', $kept)]);
            }
            $parts[] = $this->make_part('lookdifferent', $target->get_changes($totals));
        } else if ($action === run::COPY) {
            $parts[] = $this->make_part('whatiscopied', [get_string('whatiscopied_desc', 'tool_hndformatmove', $kept)]);
        } else {
            $parts[] = $this->make_part('whatcomesback', [get_string('whatcomesback_desc', 'tool_hndformatmove', $kept)]);
            $parts[] = $this->make_part('whatstays', [get_string('whatstays_desc', 'tool_hndformatmove')]);
        }

        $notes = [];
        if ($action === run::BACK) {
            $faults = array_filter($this->run->get_source()->get_faults(), static fn($fault) => $fault->when === fault::NOW);
            if ($faults) {
                $notes[] = words::counted('backfaults', count($faults), $this->names);
            }
        } else {
            if ($totals->missing) {
                $notes[] = words::counted('missingpictures', $totals->missing);
            }
            if ($totals->stuck) {
                $notes[] = words::counted('stuckpictures', $totals->stuck, $this->names);
            }
        }
        if ($action !== run::COPY) {
            if ($totals->used) {
                $notes[] = words::counted('tellpeople', $totals->used);
            }
            if (enrol_is_enabled('category')) {
                $notes[] = get_string('categoryenrolments', 'tool_hndformatmove');
            }
        }

        $buttons = [];
        if (!empty($this->states['ready']) || !empty($this->states['ask'])) {
            $buttons[] = $this->make_button('start' . $action, 'btn-primary');
        }
        if (!empty($this->states['ask'])) {
            $buttons[] = $this->make_button('include');
            $buttons[] = $this->make_button(
                'includeall',
                'btn-secondary',
                words::counted('button_includeall', $this->states['ask'])
            );
        }
        $buttons[] = $this->make_button('discard');
        return [
            'made' => get_string('trialmade', 'tool_hndformatmove', words::moment($this->run->record->timecreated)),
            'parts' => $parts,
            'notes' => $notes,
            'haslayout' => $action === run::MOVE,
            'buttons' => $buttons,
        ];
    }

    /**
     * Make a part with a heading.
     *
     * @param string $title The name of the string.
     * @param array $lines The sentences.
     * @return array
     */
    private function make_part(string $title, array $lines): array {
        return ['title' => get_string($title, 'tool_hndformatmove'), 'lines' => $lines];
    }

    /**
     * What a finished run says.
     *
     * @return array
     */
    private function get_result(): array {
        $record = $this->run->record;
        $notes = [];
        $buttons = [];
        if ($record->action === run::MOVE) {
            if (!empty($this->states['done'])) {
                $notes[] = get_string('checkcourses', 'tool_hndformatmove');
            }
            if (empty(course_report::count_formats()[$record->sourceformat])) {
                $notes[] = get_string('nolongerused', 'tool_hndformatmove', $this->names);
            }
            if ($this->moved) {
                $buttons[] = $this->make_button('back');
                $buttons[] = $this->make_button(
                    'backall',
                    'btn-secondary',
                    words::counted('button_backall', count($this->moved), $this->names)
                );
            }
        }
        if (!empty($this->states['failed']) && $this->run->find_failed()) {
            $buttons[] = $this->make_button('tryagain');
        }
        return ['notes' => $notes, 'buttons' => $buttons];
    }
}
