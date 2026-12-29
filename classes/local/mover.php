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

namespace tool_hndformatmove\local;

use core_courseformat\base as course_format;

/**
 * Changes one course: moves it, copies it or takes it back.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mover {
    /**
     * Load the functions of core that are needed.
     */
    public function __construct() {
        global $CFG;

        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/format/lib.php');
    }

    /**
     * Do what a run asks for one course.
     *
     * @param \stdClass $row The record of the course in the run. More than one attempt means that the last was cut off.
     * @param run $run The run.
     * @return array The new state of the row, and the key of a reason or null.
     */
    public function process(\stdClass $row, run $run): array {
        $course = (new planner())->get_courses([$row->courseid])[$row->courseid];
        return match ($run->record->action) {
            run::MOVE => $this->move($row, $run, $course),
            run::COPY => $this->copy($row, $run, $course),
            run::BACK => $this->go_back($row, $run, $course),
        };
    }

    /**
     * Take a safe copy and change nothing.
     *
     * @param \stdClass $row The record of the course in the run.
     * @param run $run The run.
     * @param \stdClass|null $course The course.
     * @return array State and reason.
     */
    private function copy(\stdClass $row, run $run, ?\stdClass $course): array {
        if ($held = $this->get_hold($row, $run, $course)) {
            return ['skipped', $held];
        }
        $copy = (new copier())->take($row->courseid, $run->get_source());
        $this->save_copy_id($row, $copy);
        return ['done', null];
    }

    /**
     * Move a course to another format.
     *
     * @param \stdClass $row The record of the course in the run.
     * @param run $run The run.
     * @param \stdClass|null $course The course.
     * @return array State and reason.
     */
    private function move(\stdClass $row, run $run, ?\stdClass $course): array {
        $target = $run->get_target();
        $options = $target->get_course_data($run->get_settings());
        $shape = new shape();

        $copy = $row->copyid ? copy::get($row->copyid) : null;
        $iscutoff = $row->attempts > 1 && $copy && $course && $course->format === $target->get_format();
        if ($iscutoff) {
            // Things can have changed since the first try. This course is not as it was, so it is not called skipped.
            if ((new holds())->check([$course->id => $course], $run, [], true)) {
                $this->has_changed($row, $run);
                return ['failed', 'cutoff'];
            }
        } else {
            if ($held = $this->get_hold($row, $run, $course)) {
                return ['skipped', $held];
            }
            $copy = (new copier())->take($row->courseid, $run->get_source());
            $this->save_copy_id($row, $copy);
            // This is saved before anything changes, so that a move that is cut off can still be compared and undone.
            $before = $shape->read([$course->id => $course->format])[$course->id];
            $copy->save([
                'movedto' => $target->get_format(),
                'shape' => $shape->encode($before, $options, $shape->get_fingerprint($course->id)),
            ]);
            (new block_positions())->carry_over($course->id, $course->format, $target->get_format(), $copy);
        }

        // Only these fields are given. Everything else about the course stays as it is.
        course_format::reset_course_cache($course->id);
        update_course((object) (['id' => $course->id, 'format' => $target->get_format()] + $options));
        $target->after_move($course->id, $copy);
        $copy->save(['timemoved' => time(), 'timeback' => 0]);

        \tool_hndformatmove\event\course_moved::create_from_copy($copy, [
            'runid' => (int) $run->record->id,
            'from' => $run->record->sourceformat,
            'to' => $target->get_format(),
        ])->trigger();
        $issame = $copy->get_shape()->fingerprint === $shape->get_fingerprint($course->id);
        return ['done', $issame ? null : 'changedwhilemoving'];
    }

    /**
     * Take a course back to its old format, or put the saved settings back when it is there already.
     *
     * @param \stdClass $row The record of the course in the run.
     * @param run $run The run.
     * @param \stdClass|null $course The course.
     * @return array State and reason.
     */
    private function go_back(\stdClass $row, run $run, ?\stdClass $course): array {
        global $DB;

        $source = $run->get_source();
        $copy = $row->copyid ? copy::get($row->copyid) : null;
        if ($held = $this->get_hold($row, $run, $course, $copy)) {
            return ['skipped', $held];
        }
        // When a first try was cut off, what is in the format now came from that try. Not so when the course was there before.
        $isown = $row->attempts <= 1 || !empty($this->get_trial_changes($row)['already']);
        if ($isown && !$this->is_as_in_trial($row, $course, $copy, $source)) {
            return ['skipped', 'changedaftertrial'];
        }

        $from = $course->format;
        $blocks = new block_positions();
        if ($from !== $source->get_format()) {
            $this->leave($course, $copy);
            course_format::reset_course_cache($course->id);
            update_course((object) ['id' => $course->id, 'format' => $source->get_format()]);
        } else if ($isown) {
            // Its present settings are about to be replaced.
            (new copier())->take($course->id, $source);
        }

        $transaction = $DB->start_delegated_transaction();
        $this->put_options_back($course->id, $copy, $source);
        $source->put_back($course->id, $copy);
        $blocks->tidy($course->id);
        $this->note_return($copy);
        $transaction->allow_commit();

        // Not earlier, because somebody who opens the course would fill them again with what was there before.
        $source->clear_caches($course->id);
        rebuild_course_cache($course->id, true);
        course_format::reset_course_cache($course->id);
        \tool_hndformatmove\event\course_put_back::create_from_copy($copy, [
            'runid' => (int) $run->record->id,
            'from' => $from,
            'to' => $source->get_format(),
        ])->trigger();
        return ['done', null];
    }

    /**
     * Note that a course is back. That goes for every copy it was ever moved with, and not only for the one that was used.
     *
     * @param copy $copy The copy that was used.
     */
    private function note_return(copy $copy): void {
        global $DB;

        $DB->set_field_select(
            copy::TABLE,
            'timeback',
            time(),
            'courseid = :courseid AND sourceformat = :format AND timemoved > 0 AND timeback = 0',
            ['courseid' => $copy->record->courseid, 'format' => $copy->record->sourceformat]
        );
        $copy->save(['timeback' => time()]);
    }

    /**
     * Prepare a course to leave the format that it has now, on its way back.
     *
     * @param \stdClass $course The course.
     * @param copy $copy The copy it goes back with.
     */
    private function leave(\stdClass $course, copy $copy): void {
        $formats = formats::instance();
        $ismoved = $course->format === $copy->record->movedto;
        $now = (new shape())->read([$course->id => $course->format])[$course->id];
        $given = (array) ($copy->get_shape()?->options ?? []);
        if ((!$ismoved || $now->options != $given) && $readable = $formats->get_readable($course->format)) {
            // Core deletes the settings of the format that a course leaves. Somebody made these, so they are kept.
            (new copier())->take($course->id, $readable);
        }
        if ($ismoved) {
            $formats->get_target($course->format)?->before_return($course->id, $copy);
            (new block_positions())->carry_back($course->id, $course->format, $copy->record->sourceformat);
        }
    }

    /**
     * Write the ordinary options of a format as they were.
     *
     * Core would accept only the options that the format offers at this moment, so they are written directly.
     *
     * @param int $courseid Which course.
     * @param copy $copy What was saved.
     * @param source $source The format.
     */
    private function put_options_back(int $courseid, copy $copy, source $source): void {
        global $DB;

        $format = $source->get_format();
        $sections = $DB->get_records_menu('course_sections', ['course' => $courseid], '', 'id, section');
        $present = [];
        foreach ($DB->get_records('course_format_options', ['courseid' => $courseid, 'format' => $format]) as $option) {
            $present[$option->sectionid][$option->name] = $option;
        }
        foreach ($copy->get_values() as $value) {
            $isgone = $value->sectionid && !isset($sections[$value->sectionid]);
            if ($value->store !== copy::STORE_CORE || $isgone || $source->handles_option($value->name)) {
                continue;
            }
            $option = $present[$value->sectionid][$value->name] ?? null;
            if (!$option) {
                $DB->insert_record('course_format_options', (object) [
                    'courseid' => $courseid,
                    'format' => $format,
                    'sectionid' => $value->sectionid,
                    'name' => $value->name,
                    'value' => $value->value,
                ]);
            } else if ($option->value !== $value->value) {
                $DB->set_field('course_format_options', 'value', $value->value, ['id' => $option->id]);
            }
        }
    }

    /**
     * Whether the course differs from its copy exactly as the trial said.
     *
     * @param \stdClass $row The record of the course in the run.
     * @param \stdClass $course The course.
     * @param copy $copy The copy it goes back with.
     * @param source $source The format to go back to.
     * @return bool
     */
    private function is_as_in_trial(\stdClass $row, \stdClass $course, copy $copy, source $source): bool {
        $changes = (new planner())->get_changes([$course->id => $course], [$course->id => $copy], $source)[$course->id];
        return $changes == $this->get_trial_changes($row);
    }

    /**
     * What the trial said about changes in a course.
     *
     * @param \stdClass $row The record of the course in the run.
     * @return array Kind of change => number.
     */
    private function get_trial_changes(\stdClass $row): array {
        return (array) (json_decode((string) $row->details, true)['changes'] ?? []);
    }

    /**
     * Check a course again just before it changes.
     *
     * @param \stdClass $row The record of the course in the run.
     * @param run $run The run.
     * @param \stdClass|null $course The course.
     * @param copy|null $copy The copy it goes back with.
     * @return string|null Key of a reason to leave it alone.
     */
    private function get_hold(\stdClass $row, run $run, ?\stdClass $course, ?copy $copy = null): ?string {
        $copies = $copy ? [$row->courseid => $copy] : [];
        return (new holds())->check([$row->courseid => $course], $run, $copies)[$row->courseid] ?? null;
    }

    /**
     * Note at once which copy belongs to a course, in case the work is cut off.
     *
     * @param \stdClass $row The record of the course in the run.
     * @param copy $copy The copy.
     */
    private function save_copy_id(\stdClass $row, copy $copy): void {
        global $DB;

        $row->copyid = $copy->record->id;
        $DB->set_field(run::COURSES, 'copyid', $row->copyid, ['id' => $row->id]);
    }

    /**
     * Find out how far the work on a course got before it failed or was given up.
     *
     * @param \stdClass $row The record of the course in the run.
     * @param run $run The run.
     * @return bool Whether the course is in the format that the run was to give it.
     */
    public function has_changed(\stdClass $row, run $run): bool {
        global $DB;

        $format = $DB->get_field('course', 'format', ['id' => $row->courseid]);
        if ($run->record->action === run::BACK) {
            return $format === $run->record->sourceformat;
        }
        if ($run->record->action !== run::MOVE || $format !== $run->record->targetformat) {
            return false;
        }
        // Without this the course could not go back in the ordinary way.
        $copy = $row->copyid ? copy::get($row->copyid) : null;
        if ($copy && $copy->record->movedto === $format) {
            $copy->save(['timemoved' => time(), 'timeback' => 0]);
        }
        return true;
    }
}
