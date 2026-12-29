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

/**
 * Keeps blocks as they are when a course changes format.
 *
 * Moodle remembers for each type of page whether a block is hidden and where it sits. The type of a course page has the
 * name of the format in it. Without this class, a block that was hidden could show after a move.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class block_positions {
    /** @var string The type of the main page of a course, without the name of the format. */
    private const MAINPAGE = 'course-view-';

    /** @var string The type of the page of one section, without the name of the format. */
    private const SECTIONPAGE = 'course-view-section-';

    /**
     * Make the pages of the new format show every block as the pages of the old one do. Call it before the course moves.
     *
     * The new format can send people to the pages of single sections where the old one kept them on the main page. So a block
     * that is hidden on the main page gets hidden on those pages too, unless it has a position of its own there.
     *
     * What was there before is saved with the copy, so that tidy() can put it back.
     *
     * @param int $courseid Which course.
     * @param string $from The format that the course has now.
     * @param string $to The format that it will get.
     * @param copy $copy Where to save what was there.
     */
    public function carry_over(int $courseid, string $from, string $to, copy $copy): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        // Something may be left of a move that was never undone. What it found first is what has to come back.
        $before = [];
        foreach ($this->get_saved($courseid) as $saved) {
            $before[$saved->name] = $saved->value;
        }
        $this->forget($courseid);

        $follow = $this->hide_on_section_pages($this->get_positions([$courseid], $from)[$courseid] ?? []);
        $change = $this->get_positions([$courseid], $to)[$courseid] ?? [];
        foreach ($this->compare($follow, $change) as $step) {
            $old = $step->there ? json_encode($this->get_fields($step->there)) : null;
            $id = $this->apply($step, $to);
            if (!array_key_exists($id, $before)) {
                $before[$id] = $old;
            }
        }
        $DB->insert_records(copy::VALUES, array_map(static fn($id, $old) => [
            'copyid' => $copy->record->id,
            'store' => copy::STORE_BLOCKS,
            'sectionid' => 0,
            'name' => (string) $id,
            'value' => $old,
        ], array_keys($before), $before));
        $transaction->allow_commit();
    }

    /**
     * Make the pages of the old format show every block as it is now. Call it before the course goes back.
     *
     * Only what people changed is carried. What carry_over() hid by itself is not.
     *
     * @param int $courseid Which course.
     * @param string $from The format that the course has now.
     * @param string $to The format that it will get.
     */
    public function carry_back(int $courseid, string $from, string $to): void {
        $now = $this->get_positions([$courseid], $from)[$courseid] ?? [];
        $then = $this->get_positions([$courseid], $to)[$courseid] ?? [];
        foreach ($this->compare($now, $this->hide_on_section_pages($then)) as $step) {
            $this->apply($step, $to);
        }
    }

    /**
     * Take away the positions that a move added, and put back the ones it changed.
     *
     * @param int $courseid Which course.
     */
    public function tidy(int $courseid): void {
        global $DB;

        $contextid = \context_course::instance($courseid)->id;
        foreach ($this->get_saved($courseid) as $saved) {
            $position = ['id' => (int) $saved->name, 'contextid' => $contextid];
            if ($saved->value === null) {
                $DB->delete_records('block_positions', $position);
            } else if ($DB->record_exists('block_positions', $position)) {
                $DB->update_record('block_positions', (object) (json_decode($saved->value, true) + $position));
            }
        }
        $this->forget($courseid);
    }

    /**
     * Count the blocks that people hid, showed or moved since courses left a format.
     *
     * @param array $formats Course id => the format that the course has now.
     * @param string $to The format that the courses would go back to.
     * @return array Course id => number of positions that differ. Courses with none are left out.
     */
    public function count_changes(array $formats, string $to): array {
        $counts = [];
        foreach (array_unique($formats) as $from) {
            $courseids = array_keys($formats, $from, true);
            $now = $this->get_positions($courseids, $from);
            $then = $this->get_positions($courseids, $to);
            foreach ($courseids as $courseid) {
                $hidden = $this->hide_on_section_pages($then[$courseid] ?? []);
                $count = count($this->compare($now[$courseid] ?? [], $hidden));
                if ($count) {
                    $counts[$courseid] = $count;
                }
            }
        }
        return $counts;
    }

    /**
     * Add what the old format's positions mean for the pages of single sections in the new format.
     *
     * @param array $positions The positions in the old format, by key.
     * @return array The same, and a hidden position without an id for each block that is hidden on the main page only.
     */
    private function hide_on_section_pages(array $positions): array {
        foreach ($positions as $position) {
            if ($position->page !== self::MAINPAGE || $position->visible) {
                continue;
            }
            $hidden = clone($position);
            $hidden->id = null;
            $hidden->page = self::SECTIONPAGE;
            // The block sits on those pages where its own settings say.
            $hidden->region = $position->defaultregion;
            $hidden->weight = $position->defaultweight;
            $positions += [$this->get_key($hidden) => $hidden];
        }
        return $positions;
    }

    /**
     * Compare the positions of two formats.
     *
     * @param array $follow The positions to follow, by key.
     * @param array $change The positions to change, by key.
     * @return array Objects with there (the position to change, or null for a new one) and wanted (what it must become).
     *               A position that is only meant, and not in the database, has no id.
     */
    private function compare(array $follow, array $change): array {
        $steps = [];
        foreach ($follow + $change as $key => $position) {
            // No position means that the block sits where its own settings say, and shows.
            $wanted = clone($position);
            $default = ['visible' => 1, 'region' => $position->defaultregion, 'weight' => $position->defaultweight];
            foreach (isset($follow[$key]) ? $this->get_fields($position) : $default as $name => $value) {
                $wanted->$name = $value;
            }
            $there = $change[$key] ?? null;
            if ($this->get_fields($wanted) !== ($there ? $this->get_fields($there) : $this->get_fields((object) $default))) {
                $steps[] = (object) ['there' => $there, 'wanted' => $wanted];
            }
        }
        return $steps;
    }

    /**
     * Do one step.
     *
     * @param \stdClass $step A step from compare().
     * @param string $format The format whose pages change.
     * @return int The id of the position that was changed or added.
     */
    private function apply(\stdClass $step, string $format): int {
        global $DB;

        $fields = $this->get_fields($step->wanted);
        if ($step->there?->id) {
            $DB->update_record('block_positions', (object) (['id' => $step->there->id] + $fields));
            return (int) $step->there->id;
        }
        return (int) $DB->insert_record('block_positions', (object) ($fields + [
            'blockinstanceid' => $step->wanted->blockinstanceid,
            'contextid' => $step->wanted->contextid,
            'pagetype' => $step->wanted->page . $format,
            'subpage' => $step->wanted->subpage,
        ]));
    }

    /**
     * What a position says, in a form that can be compared.
     *
     * @param \stdClass $position The position.
     * @return array
     */
    private function get_fields(\stdClass $position): array {
        return [
            'visible' => (int) $position->visible,
            'region' => (string) $position->region,
            'weight' => (int) $position->weight,
        ];
    }

    /**
     * What tells a position from the others in its course. It is the same for every format.
     *
     * @param \stdClass $position The position.
     * @return string
     */
    private function get_key(\stdClass $position): string {
        return "$position->blockinstanceid $position->page $position->subpage";
    }

    /**
     * Read the positions of blocks on the pages of one format.
     *
     * @param array $courseids Which courses.
     * @param string $format Which format.
     * @return array Course id => key as get_key() gives it => record.
     */
    private function get_positions(array $courseids, string $format): array {
        global $DB;

        if (!$courseids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $pages = [];
        foreach ([self::MAINPAGE, self::SECTIONPAGE] as $page) {
            $pages[$page . $format] = $page;
        }
        [$pagesql, $pageparams] = $DB->get_in_or_equal(array_keys($pages), SQL_PARAMS_NAMED, 'page');
        $rows = $DB->get_recordset_sql(
            "SELECT bp.id, bp.blockinstanceid, bp.contextid, bp.pagetype, bp.subpage, bp.visible, bp.region, bp.weight,
                    bi.defaultregion, bi.defaultweight, ctx.instanceid AS courseid
               FROM {block_positions} bp
               JOIN {context} ctx ON ctx.id = bp.contextid AND ctx.contextlevel = :level
               JOIN {block_instances} bi ON bi.id = bp.blockinstanceid
              WHERE ctx.instanceid $insql AND bp.pagetype $pagesql
           ORDER BY bp.id",
            $params + $pageparams + ['level' => CONTEXT_COURSE]
        );
        $positions = [];
        foreach ($rows as $row) {
            $row->page = $pages[$row->pagetype];
            $positions[$row->courseid][$this->get_key($row)] = $row;
        }
        $rows->close();
        return $positions;
    }

    /**
     * What earlier moves saved for a course, in any of its copies.
     *
     * @param int $courseid Which course.
     * @return array Records of saved values.
     */
    private function get_saved(int $courseid): array {
        global $DB;

        return $DB->get_records_sql(
            "SELECT v.id, v.name, v.value
               FROM {tool_hndformatmove_value} v
               JOIN {tool_hndformatmove_copy} c ON c.id = v.copyid
              WHERE c.courseid = :courseid AND v.store = :store
           ORDER BY v.id",
            ['courseid' => $courseid, 'store' => copy::STORE_BLOCKS]
        );
    }

    /**
     * Delete what was saved for a course.
     *
     * @param int $courseid Which course.
     */
    private function forget(int $courseid): void {
        global $DB;

        $DB->delete_records_list(copy::VALUES, 'id', array_keys($this->get_saved($courseid)));
    }
}
