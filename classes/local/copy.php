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
 * A safe copy of everything that one format keeps about one course.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class copy {
    /** @var string The table of copies. */
    public const TABLE = 'tool_hndformatmove_copy';

    /** @var string The table of saved values. */
    public const VALUES = 'tool_hndformatmove_value';

    /** @var string Values that were ordinary course format options. */
    public const STORE_CORE = 'core';

    /** @var string Values from a table that belongs to the format. */
    public const STORE_OWN = 'own';

    /** @var string Block positions that a move added or changed. */
    public const STORE_BLOCKS = 'blockpos';

    /** @var string The copy is still being made. */
    public const WRITING = 'writing';

    /** @var string The copy was made and checked. */
    public const COMPLETE = 'complete';

    /**
     * Wrap a record.
     *
     * @param \stdClass $record The whole record.
     */
    public function __construct(
        /** @var \stdClass The whole record. */
        public \stdClass $record,
    ) {
    }

    /**
     * Get some copies.
     *
     * @param array $ids Which copies.
     * @return copy[] By id. Copies that do not exist are left out.
     */
    public static function get_many(array $ids): array {
        global $DB;

        return array_map(static fn($record) => new self($record), $DB->get_records_list(self::TABLE, 'id', $ids));
    }

    /**
     * Get one copy.
     *
     * @param int $id Which copy.
     * @return self|null
     */
    public static function get(int $id): ?self {
        return self::get_many([$id])[$id] ?? null;
    }

    /**
     * Get the newest complete copy of a course.
     *
     * @param int $courseid Which course.
     * @param string $format Of which format.
     * @return self|null
     */
    public static function get_newest(int $courseid, string $format): ?self {
        global $DB;

        $records = $DB->get_records(
            self::TABLE,
            ['courseid' => $courseid, 'sourceformat' => $format, 'status' => self::COMPLETE],
            'id DESC',
            '*',
            0,
            1
        );
        return $records ? new self(reset($records)) : null;
    }

    /**
     * Delete the copies of a course.
     *
     * @param int $courseid Which course.
     * @param string|null $status Only copies in this state.
     */
    public static function delete_for_course(int $courseid, ?string $status = null): void {
        global $DB;

        $conditions = ['courseid' => $courseid] + ($status === null ? [] : ['status' => $status]);
        foreach ($DB->get_records(self::TABLE, $conditions) as $record) {
            (new self($record))->delete();
        }
    }

    /**
     * The format that the copy came from.
     *
     * @return source|null Null when the tool no longer knows it.
     */
    public function get_source(): ?source {
        return formats::instance()->get_readable($this->record->sourceformat);
    }

    /**
     * Change fields of the copy.
     *
     * @param array $fields Name => value.
     */
    public function save(array $fields): void {
        global $DB;

        $DB->update_record(self::TABLE, (object) (['id' => $this->record->id] + $fields));
        foreach ($fields as $name => $value) {
            $this->record->$name = $value;
        }
    }

    /**
     * The saved values, without the block positions.
     *
     * @return \stdClass[] Records in the order they were saved.
     */
    public function get_values(): array {
        global $DB;

        return $DB->get_records_select(
            self::VALUES,
            'copyid = :copyid AND store <> :blocks',
            ['copyid' => $this->record->id, 'blocks' => self::STORE_BLOCKS],
            'id'
        );
    }

    /**
     * The saved files. The folder of each one is the id of its section.
     *
     * @return \stored_file[]
     */
    public function get_files(): array {
        $context = \context_course::instance($this->record->courseid, IGNORE_MISSING);
        $files = [];
        foreach (array_keys($this->get_source()?->get_file_areas() ?? []) as $area) {
            if ($context) {
                $found = get_file_storage()->get_area_files(
                    $context->id,
                    'tool_hndformatmove',
                    $area,
                    $this->record->id,
                    'filepath, filename',
                    false
                );
                array_push($files, ...array_values($found));
            }
        }
        return $files;
    }

    /**
     * What the course looked like just before it was moved with this copy.
     *
     * @return \stdClass|null
     */
    public function get_shape(): ?\stdClass {
        return $this->record->shape ? json_decode($this->record->shape) : null;
    }

    /**
     * Whether the course left its format with this copy and has not come back.
     *
     * @return bool
     */
    public function is_moved(): bool {
        return $this->record->timemoved > 0 && !$this->record->timeback;
    }

    /**
     * Count the pictures and icons again.
     */
    public function recount(): void {
        $types = array_column($this->get_source()?->describe($this) ?? [], 'type');
        $counts = array_count_values($types);
        $this->save(['pictures' => $counts['picture'] ?? 0, 'icons' => $counts['icon'] ?? 0]);
    }

    /**
     * Delete what was saved for one section.
     *
     * @param int $sectionid Which section.
     */
    public function delete_section(int $sectionid): void {
        global $DB;

        $DB->delete_records(
            self::VALUES,
            ['copyid' => $this->record->id, 'store' => self::STORE_CORE, 'sectionid' => $sectionid]
        );
        // A format's own table can also hold rows for activities, and an activity can have the same number as a section.
        foreach ($this->get_source()?->get_section_names() ?? [] as $name) {
            $DB->delete_records(self::VALUES, [
                'copyid' => $this->record->id,
                'store' => self::STORE_OWN,
                'sectionid' => $sectionid,
                'name' => $name,
            ]);
        }
        foreach ($this->get_files() as $file) {
            if ($file->get_filepath() === "/$sectionid/") {
                $file->delete();
            }
        }
        $this->recount();
    }

    /**
     * Delete the copy with its values and files.
     */
    public function delete(): void {
        global $DB;

        $context = \context_course::instance($this->record->courseid, IGNORE_MISSING);
        if ($context) {
            get_file_storage()->delete_area_files($context->id, 'tool_hndformatmove', false, $this->record->id);
        }
        $DB->delete_records(self::VALUES, ['copyid' => $this->record->id]);
        $DB->delete_records(self::TABLE, ['id' => $this->record->id]);
    }
}
