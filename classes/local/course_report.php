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
 * Lists courses with what their format keeps for them.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_report {
    /** @var string[] What the list can be cut down to. */
    public const SHOW = ['all', 'items', 'nocopy', 'unnamed', 'moved'];

    /** @var string What the filter for the format says when somebody chose all formats. */
    public const ALLFORMATS = 'all';

    /** @var int A learner is active who opened the course in this time. */
    private const ACTIVE = 90 * DAYSECS;

    /** @var int The most courses that are looked up in one query. */
    private const CHUNK = 200;

    /** @var string The condition for a section that people can name. The first one and those of activities are left out. */
    private const SECTION = "cs.section > 0 AND (cs.component IS NULL OR cs.component = '')";

    /**
     * Set what to list.
     *
     * @param array $filters Any of format, category, name and show.
     */
    public function __construct(
        /** @var array Any of format, category, name and show. */
        private readonly array $filters,
    ) {
    }

    /**
     * Count the courses in each format.
     *
     * @return array Format => number, the most used first.
     */
    public static function count_formats(): array {
        global $DB;

        return array_map('intval', $DB->get_records_sql_menu(
            "SELECT format, COUNT(1) AS courses FROM {course} WHERE id <> :site GROUP BY format ORDER BY courses DESC, format",
            ['site' => SITEID]
        ));
    }

    /**
     * Count the courses in a format that have a complete copy.
     *
     * @param string $format The format.
     * @return int
     */
    public static function count_copied(string $format): int {
        global $DB;

        return $DB->count_records_sql(
            "SELECT COUNT(DISTINCT c.id)
               FROM {course} c
               JOIN {tool_hndformatmove_copy} k ON k.courseid = c.id AND k.sourceformat = c.format AND k.status = :complete
              WHERE c.format = :format AND c.id <> :site",
            ['complete' => copy::COMPLETE, 'format' => $format, 'site' => SITEID]
        );
    }

    /**
     * Turn the filters into a condition.
     *
     * @param bool $ismovable Whether to keep only courses that can be moved or copied.
     * @return array The condition for courses "c" and categories "cc", and its parameters.
     */
    private function get_condition(bool $ismovable = false): array {
        global $DB;

        $where = ['c.id <> :site'];
        $params = ['site' => SITEID];
        if ($ismovable) {
            [$insql, $sourceparams] = $DB->get_in_or_equal(
                array_keys(formats::instance()->get_sources()),
                SQL_PARAMS_NAMED,
                'source'
            );
            $where[] = "c.format $insql";
            $params += $sourceparams;
        }
        if (!in_array($this->filters['format'] ?? '', ['', self::ALLFORMATS], true)) {
            $where[] = 'c.format = :format';
            $params['format'] = $this->filters['format'];
        }
        if (!empty($this->filters['category'])) {
            $where[] = '(cc.id = :category OR ' . $DB->sql_like('cc.path', ':categorypath') . ')';
            $params['category'] = $this->filters['category'];
            $params['categorypath'] = '%/' . (int) $this->filters['category'] . '/%';
        }
        $name = trim($this->filters['name'] ?? '');
        if ($name !== '') {
            $where[] = '(' . $DB->sql_like('c.fullname', ':fullname', false, false)
                . ' OR ' . $DB->sql_like('c.shortname', ':shortname', false, false) . ')';
            $params['fullname'] = $params['shortname'] = '%' . $DB->sql_like_escape($name) . '%';
        }

        switch ($this->filters['show'] ?? 'all') {
            case 'items':
                $conditions = [];
                foreach (formats::instance()->get_sources() as $source) {
                    [$condition, $itemparams] = $source->get_items_condition('c');
                    $conditions[] = "($condition)";
                    $params += $itemparams;
                }
                $where[] = '(' . implode(' OR ', $conditions) . ')';
                break;
            case 'nocopy':
                $where[] = "NOT EXISTS (SELECT 1
                                          FROM {tool_hndformatmove_copy} k
                                         WHERE k.courseid = c.id AND k.sourceformat = c.format AND k.status = :complete)";
                $params['complete'] = copy::COMPLETE;
                break;
            case 'unnamed':
                $where[] = "EXISTS (SELECT 1
                                      FROM {course_sections} cs
                                     WHERE cs.course = c.id AND " . self::SECTION . " AND (cs.name IS NULL OR cs.name = ''))";
                break;
            case 'moved':
                $where[] = "EXISTS (SELECT 1
                                      FROM {tool_hndformatmove_copy} k
                                     WHERE k.courseid = c.id AND k.timemoved > 0 AND k.timeback = 0
                                           AND k.movedto = c.format)";
                break;
        }
        return [implode(' AND ', $where), $params];
    }

    /**
     * Count the courses in the list.
     *
     * @param bool $ismovable Whether to count only courses that can be moved or copied.
     * @return int
     */
    public function count(bool $ismovable = false): int {
        global $DB;

        [$where, $params] = $this->get_condition($ismovable);
        return $DB->count_records_sql(
            "SELECT COUNT(1) FROM {course} c JOIN {course_categories} cc ON cc.id = c.category WHERE $where",
            $params
        );
    }

    /**
     * Whether the filters leave only courses that can be moved or copied, so that they need not be counted again.
     *
     * @return bool
     */
    public function is_all_movable(): bool {
        // Only formats that the tool can read have pictures and icons that it knows of.
        return ($this->filters['show'] ?? 'all') === 'items'
            || isset(formats::instance()->get_sources()[$this->filters['format'] ?? '']);
    }

    /**
     * Get the ids of the courses in the list that can be moved or copied.
     *
     * @param int $limit The most to get.
     * @return array
     */
    public function get_movable_ids(int $limit): array {
        global $DB;

        // The limit must not count courses in other formats, or some of the right ones could be missed.
        [$where, $params] = $this->get_condition(true);
        return array_keys($DB->get_records_sql(
            "SELECT c.id FROM {course} c JOIN {course_categories} cc ON cc.id = c.category WHERE $where ORDER BY c.id",
            $params,
            0,
            $limit
        ));
    }

    /**
     * Get a part of the list with all its numbers.
     *
     * @param int $from How many courses to pass over.
     * @param int $limit How many to get.
     * @return array Course id => record of the course, with counts, copy and isinrun added.
     */
    public function get_rows(int $from, int $limit): array {
        global $DB;

        [$where, $params] = $this->get_condition();
        $context = \context_helper::get_preload_record_columns_sql('ctx');
        $courses = $DB->get_records_sql(
            "SELECT c.id, c.fullname, c.shortname, c.idnumber, c.format, c.visible, c.category, $context
               FROM {course} c
               JOIN {course_categories} cc ON cc.id = c.category
               JOIN {context} ctx ON ctx.instanceid = c.id AND ctx.contextlevel = :level
              WHERE $where
           ORDER BY c.fullname, c.id",
            $params + ['level' => CONTEXT_COURSE],
            $from,
            $limit
        );
        if (!$courses) {
            return [];
        }
        $counts = $this->get_counts(array_map(static fn($course) => $course->format, $courses));
        [$insql, $params] = $DB->get_in_or_equal(array_keys($courses), SQL_PARAMS_NAMED);
        $copies = $DB->get_records_select(
            copy::TABLE,
            "courseid $insql AND status = :complete",
            $params + ['complete' => copy::COMPLETE],
            'id',
            'id, courseid, sourceformat, movedto, timecreated, timemoved, timeback'
        );
        $newest = [];
        foreach ($copies as $copy) {
            // A copy counts for a course that is still in its format, or that left it with this tool.
            $course = $courses[$copy->courseid];
            $ismoved = $copy->timemoved && !$copy->timeback && $copy->movedto === $course->format;
            if ($ismoved || $copy->sourceformat === $course->format) {
                $copy->ismoved = $ismoved;
                $newest[$copy->courseid] = $copy;
            }
        }
        $busy = $DB->get_records_sql_menu(
            "SELECT DISTINCT rc.courseid, 1 AS isbusy
               FROM {tool_hndformatmove_course} rc
               JOIN {tool_hndformatmove_run} r ON r.id = rc.runid
              WHERE rc.courseid $insql AND rc.status IN ('waiting', 'running') AND r.status IN (:running, :stopped)",
            $params + ['running' => run::RUNNING, 'stopped' => run::STOPPED]
        );
        foreach ($courses as $courseid => $course) {
            \context_helper::preload_from_record($course);
            $course->counts = $counts[$courseid];
            $course->copy = $newest[$courseid] ?? null;
            $course->isinrun = isset($busy[$courseid]);
        }
        return $courses;
    }

    /**
     * Get the whole list, a group of courses at a time.
     *
     * @param int $size How many courses are read at once.
     * @return \Generator
     */
    public function get_all_rows(int $size = self::CHUNK): \Generator {
        for ($from = 0; $rows = $this->get_rows($from, $size); $from += $size) {
            yield from $rows;
        }
    }

    /**
     * Count what is in some courses.
     *
     * @param array $formats Course id => the format whose pictures and icons count.
     * @return array Course id => object with sections, unnamed, active, pictures, icons, missing and oldstore. Pictures and
     *               icons are null for a format that the tool cannot read. Active is null when no role is graded.
     */
    public function get_counts(array $formats): array {
        global $CFG, $DB;

        if (!$formats) {
            return [];
        }
        $roles = array_filter(array_map('intval', explode(',', (string) $CFG->gradebookroles)));
        $counts = [];
        foreach ($formats as $courseid => $format) {
            $isread = formats::instance()->get_source($format) !== null;
            $counts[$courseid] = (object) [
                'sections' => 0,
                'unnamed' => 0,
                'active' => $roles ? 0 : null,
                'pictures' => $isread ? 0 : null,
                'icons' => $isread ? 0 : null,
                'missing' => 0,
                'oldstore' => false,
            ];
        }

        [$insql, $params] = $DB->get_in_or_equal(array_keys($formats), SQL_PARAMS_NAMED);
        $rows = $DB->get_records_sql(
            "SELECT cs.course, COUNT(1) AS sections, SUM(CASE WHEN cs.name IS NULL OR cs.name = '' THEN 1 ELSE 0 END) AS unnamed
               FROM {course_sections} cs
              WHERE cs.course $insql AND " . self::SECTION . "
           GROUP BY cs.course",
            $params
        );
        foreach ($rows as $courseid => $row) {
            $counts[$courseid]->sections = (int) $row->sections;
            $counts[$courseid]->unnamed = (int) $row->unnamed;
        }

        foreach (array_intersect_key(formats::instance()->get_sources(), array_flip($formats)) as $format => $source) {
            foreach ($source->count_items(array_keys($formats, $format, true)) as $courseid => $items) {
                foreach ($items as $name => $value) {
                    $counts[$courseid]->$name = $value;
                }
            }
        }

        if ($roles) {
            [$rolesql, $roleparams] = $DB->get_in_or_equal($roles, SQL_PARAMS_NAMED, 'role');
            // There is one row for each person and course, so nobody counts twice. The role is only looked for: as a join it
            // made PostgreSQL compare all learners of a course with each other.
            $active = $DB->get_records_sql_menu(
                "SELECT la.courseid, COUNT(1) AS learners
                   FROM {user_lastaccess} la
                   JOIN {user} u ON u.id = la.userid AND u.deleted = 0
                  WHERE la.courseid $insql AND la.timeaccess >= :since
                        AND EXISTS (SELECT 1
                                      FROM {role_assignments} ra
                                      JOIN {context} ctx ON ctx.id = ra.contextid
                                     WHERE ctx.contextlevel = :level AND ctx.instanceid = la.courseid
                                           AND ra.userid = la.userid AND ra.roleid $rolesql)
               GROUP BY la.courseid",
                $params + $roleparams + ['level' => CONTEXT_COURSE, 'since' => time() - self::ACTIVE]
            );
            foreach ($active as $courseid => $number) {
                $counts[$courseid]->active = (int) $number;
            }
        }
        return $counts;
    }
}
