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
 * Notices what changed in a course.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class shape {
    /** @var string[] The kinds of change, in the order in which they are shown. */
    public const CHANGES = ['format', 'already', 'newer', 'added', 'deleted', 'edited', 'activitiesadded', 'activitiesremoved',
        'settings', 'blocks', 'notours'];

    /** @var string[] The fields of a section that a change of format must leave alone. */
    private const SECTION = ['id', 'section', 'name', 'summary', 'summaryformat', 'sequence', 'visible', 'availability',
        'component', 'itemid'];

    /** @var string[] The fields of an activity that a change of format must leave alone. */
    private const MODULE = ['id', 'module', 'instance', 'section', 'visible', 'visibleoncoursepage', 'visibleold', 'indent',
        'groupmode', 'groupingid', 'completion', 'completiongradeitemnumber', 'completionview', 'completionexpected',
        'completionpassgrade', 'showdescription', 'availability'];

    /**
     * Sum up the sections and activities of a course, to see whether anything happened to them.
     *
     * @param int $courseid Which course.
     * @return string
     */
    public function get_fingerprint(int $courseid): string {
        global $DB;

        $hash = hash_init('sha1');
        foreach (['course_sections' => self::SECTION, 'course_modules' => self::MODULE] as $table => $fields) {
            $rows = $DB->get_recordset($table, ['course' => $courseid], 'id', implode(', ', $fields));
            foreach ($rows as $row) {
                hash_update($hash, json_encode([$table, ...array_values((array) $row)]) . "\n");
            }
            $rows->close();
        }
        return hash_final($hash);
    }

    /**
     * Describe courses closely enough to say later what changed.
     *
     * @param array $formats Course id => the format whose options count.
     * @return array Course id => object with sections, modules and options.
     */
    public function read(array $formats): array {
        global $DB;

        $shapes = [];
        foreach (array_keys($formats) as $courseid) {
            $shapes[$courseid] = (object) ['sections' => [], 'modules' => [], 'options' => []];
        }
        if (!$formats) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($formats), SQL_PARAMS_NAMED);

        // A section that belongs to an activity is counted with the activities.
        $rows = $DB->get_recordset_select(
            'course_sections',
            "course $insql AND (component IS NULL OR component = '')",
            $params,
            'course, section, id',
            'id, course, name, summary, summaryformat, visible, availability'
        );
        foreach ($rows as $row) {
            $shapes[$row->course]->sections[$row->id] = [
                $this->shorten([(string) $row->name]),
                $this->shorten([
                    (string) $row->summary,
                    (int) $row->summaryformat,
                    (int) $row->visible,
                    (string) $row->availability,
                ]),
            ];
        }
        $rows->close();

        $rows = $DB->get_recordset_select(
            'course_modules',
            "course $insql AND deletioninprogress = 0",
            $params,
            'id',
            'id, course'
        );
        foreach ($rows as $row) {
            $shapes[$row->course]->modules[] = (int) $row->id;
        }
        $rows->close();

        $rows = $DB->get_recordset_select(
            'course_format_options',
            "courseid $insql AND sectionid = 0",
            $params,
            'id',
            'id, courseid, format, name, value'
        );
        foreach ($rows as $row) {
            if ($row->format === $formats[$row->courseid]) {
                $shapes[$row->courseid]->options[$row->name] = (string) $row->value;
            }
        }
        $rows->close();
        return $shapes;
    }

    /**
     * Turn a description into text for the database.
     *
     * @param \stdClass $shape What read() gave.
     * @param array $options The options that the new format will have.
     * @param string $fingerprint What get_fingerprint() gave.
     * @return string
     */
    public function encode(\stdClass $shape, array $options, string $fingerprint): string {
        return json_encode([
            'fingerprint' => $fingerprint,
            'sections' => (object) $shape->sections,
            'modules' => $shape->modules,
            'options' => (object) array_map('strval', $options),
        ]);
    }

    /**
     * Say what changed in a course since it was moved with a copy.
     *
     * @param \stdClass $course Object with id and format.
     * @param copy $copy The copy that the course would go back with.
     * @param \stdClass $now What read() gives for the course.
     * @param int $blocks How many blocks were hidden, shown or moved.
     * @param int $newer When the newer copy was made that the course was last moved with, or 0 when this one is the last.
     * @return array Kind of change => number, or the name of the format for "format", or a time for "newer". Nothing
     *               changed: an empty array.
     */
    public function get_changes(\stdClass $course, copy $copy, \stdClass $now, int $blocks, int $newer = 0): array {
        $changes = ['newer' => $newer];
        $isback = $course->format === $copy->record->sourceformat;
        $ismoved = !$isback && $course->format === $copy->record->movedto;
        if ($isback) {
            $changes['already'] = 1;
        } else if (!$ismoved) {
            $changes['format'] = $course->format;
            $changes['settings'] = count($now->options);
        }

        $then = $copy->get_shape();
        if ($then) {
            $changes += $this->compare_content((array) $then->sections, $now->sections, $then->modules, $now->modules);
        } else if (!$isback) {
            $changes['notours'] = 1;
        }
        if ($then && $ismoved) {
            $options = array_intersect_key($now->options, (array) $then->options);
            $changes['settings'] = count(array_diff_assoc($options, (array) $then->options));
            $changes['blocks'] = $blocks;
        }

        $changes = array_filter($changes);
        return array_replace(array_intersect_key(array_flip(self::CHANGES), $changes), $changes);
    }

    /**
     * Compare the sections and activities of a course at two times.
     *
     * @param array $oldsections Section id => two hashes, in the order of the course.
     * @param array $newsections The same, later.
     * @param array $oldmodules Ids of activities.
     * @param array $newmodules The same, later.
     * @return array Kind of change => number.
     */
    private function compare_content(array $oldsections, array $newsections, array $oldmodules, array $newmodules): array {
        $stayed = array_intersect_key($oldsections, $newsections);
        $edited = array_filter(
            $stayed,
            static fn($hashes, $id) => $hashes !== $newsections[$id],
            ARRAY_FILTER_USE_BOTH
        );
        // Adding or deleting one section gives all later ones another number, so only their order is compared.
        $oldplaces = array_flip(array_keys($stayed));
        $neworder = array_keys(array_intersect_key($newsections, $stayed));
        $moved = $this->get_moved(array_combine($neworder, array_map(static fn($id) => $oldplaces[$id], $neworder)));
        return [
            'added' => count(array_diff_key($newsections, $oldsections)),
            'deleted' => count(array_diff_key($oldsections, $newsections)),
            'edited' => count($edited + $moved),
            'activitiesadded' => count(array_diff($newmodules, $oldmodules)),
            'activitiesremoved' => count(array_diff($oldmodules, $newmodules)),
        ];
    }

    /**
     * Find the fewest sections that someone must have moved to get from one order to another.
     *
     * @param array $places Section id => its place in the old order, listed in the new order.
     * @return array The moved ones, by section id.
     */
    private function get_moved(array $places): array {
        // The longest run of sections that are still in their old order did not move. For each length, "ends" has the
        // section that ends the best run found so far, and "before" the section that comes before one in its run.
        $ends = [];
        $before = [];
        foreach ($places as $id => $place) {
            $length = 0;
            while (isset($ends[$length]) && $places[$ends[$length]] < $place) {
                $length++;
            }
            $before[$id] = $length ? $ends[$length - 1] : null;
            $ends[$length] = $id;
        }
        $stayed = [];
        for ($id = end($ends); $id; $id = $before[$id]) {
            $stayed[$id] = true;
        }
        return array_diff_key($places, $stayed);
    }

    /**
     * Shorten values to a few characters that change when a value does.
     *
     * @param array $values The values.
     * @return string
     */
    private function shorten(array $values): string {
        return substr(sha1(json_encode($values)), 0, 12);
    }
}
