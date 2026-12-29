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
 * Makes safe copies.
 *
 * @package    tool_hndformatmove
 * @copyright  2026 Rohin Grover, Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class copier {
    /** @var string The error when a copy does not match what was read. It is also the key of a reason. */
    public const ERROR = 'copyfailed';

    /**
     * Copy everything that a format keeps about a course. Nothing changes in the course.
     *
     * When nothing differs from the newest copy, that one is given back and no new one is kept.
     *
     * @param int $courseid Which course.
     * @param source $source The format to read.
     * @return copy A complete copy.
     */
    public function take(int $courseid, source $source): copy {
        global $DB;

        copy::delete_for_course($courseid, copy::WRITING);
        $newest = copy::get_newest($courseid, $source->get_format());

        $transaction = $DB->start_delegated_transaction();
        $copy = new copy($this->insert_copy($courseid, $source));
        $values = $source->read_values($courseid);
        $DB->insert_records(copy::VALUES, array_map(
            static fn($value) => ['copyid' => $copy->record->id] + (array) $value,
            $values
        ));
        $files = $this->copy_files($copy, $source);
        $this->check($copy, $values, $files);

        $hash = $this->get_hash($copy);
        if ($newest && $newest->record->contenthash === $hash) {
            $copy->delete();
            $copy = $newest;
        } else {
            $copy->recount();
            $copy->save(['status' => copy::COMPLETE, 'contenthash' => $hash]);
        }
        $transaction->allow_commit();
        return $copy;
    }

    /**
     * Start a copy.
     *
     * @param int $courseid Which course.
     * @param source $source The format to read.
     * @return \stdClass The whole record.
     */
    private function insert_copy(int $courseid, source $source): \stdClass {
        global $DB;

        $version = get_config('format_' . $source->get_format(), 'version');
        $record = (object) [
            'courseid' => $courseid,
            'sourceformat' => $source->get_format(),
            'sourceversion' => $version === false ? null : (string) $version,
            'status' => copy::WRITING,
            'timecreated' => time(),
        ];
        $id = $DB->insert_record(copy::TABLE, $record);
        return $DB->get_record(copy::TABLE, ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Copy the files, also those that no value names.
     *
     * @param copy $copy The copy to add them to.
     * @param source $source The format that owns them.
     * @return array Path and name of each file => hash of its content.
     */
    protected function copy_files(copy $copy, source $source): array {
        $storage = get_file_storage();
        $contextid = \context_course::instance($copy->record->courseid)->id;
        $hashes = [];
        foreach ($source->get_file_areas() as $area => $path) {
            $files = $storage->get_area_files($contextid, 'format_' . $source->get_format(), $area, false, 'id', false);
            foreach ($files as $file) {
                if ($file->get_filepath() !== $path || !$file->get_filesize()) {
                    continue;
                }
                $place = [
                    'contextid' => $contextid,
                    'component' => 'tool_hndformatmove',
                    'filearea' => $area,
                    'itemid' => $copy->record->id,
                    'filepath' => '/' . $file->get_itemid() . '/',
                    'filename' => $file->get_filename(),
                    // Who uploaded it is not needed to put it back.
                    'userid' => null,
                ];
                if ($file->is_external_file()) {
                    // A link to a file elsewhere stops working when that file goes, so the content itself is kept.
                    $storage->create_file_from_string($place + [
                        'author' => $file->get_author(),
                        'license' => $file->get_license(),
                    ], $file->get_content());
                } else {
                    $storage->create_file_from_storedfile($place, $file);
                }
                $hashes[$place['filepath'] . $place['filename']] = $file->get_contenthash();
            }
        }
        return $hashes;
    }

    /**
     * Read the copy back and compare it with what was read from the course.
     *
     * @param copy $copy The copy.
     * @param array $values The values that were read.
     * @param array $files Path and name => hash of the content.
     */
    private function check(copy $copy, array $values, array $files): void {
        $saved = [];
        foreach ($copy->get_files() as $file) {
            $saved[$file->get_filepath() . $file->get_filename()] = $file->get_contenthash();
        }
        ksort($saved);
        ksort($files);
        $key = static fn($value) => [$value->store, (int) $value->sectionid, (string) $value->name, (string) $value->value];
        $kept = array_map($key, array_values($copy->get_values()));
        $read = array_map($key, array_values($values));
        sort($kept);
        sort($read);
        if ($saved !== $files || $kept !== $read) {
            throw new \moodle_exception('reason_' . self::ERROR, 'tool_hndformatmove');
        }
    }

    /**
     * Sum up everything in a copy, to notice when nothing has changed since the last one.
     *
     * @param copy $copy The copy.
     * @return string
     */
    private function get_hash(copy $copy): string {
        $lines = [];
        foreach ($copy->get_values() as $value) {
            $lines[] = json_encode([$value->store, (int) $value->sectionid, $value->name, $value->value]);
        }
        foreach ($copy->get_files() as $file) {
            $lines[] = json_encode(
                ['file', $file->get_filearea(), $file->get_filepath(), $file->get_filename(), $file->get_contenthash()]
            );
        }
        sort($lines, SORT_STRING);
        return sha1(implode("\n", $lines));
    }
}
