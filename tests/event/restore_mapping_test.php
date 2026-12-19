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
 * Tests that the events of the activity map their ids when course logs are restored.
 *
 * @package    mod_playercross
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_playercross\event;

use advanced_testcase;

/**
 * Restoring course logs keeps the objectid and the ids in 'other' as they were unless the event
 * declares how to map them, and warns once per log record when an event leaves 'other' undeclared.
 * The check is end to end: real events, a real backup with logs and a real restore into a second
 * course.
 *
 * @package    mod_playercross
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_playercross\event\round_started
 * @covers     \mod_playercross\event\round_completed
 * @covers     \mod_playercross\event\attempt_deleted
 * @covers     \restore_playercross_activity_structure_step
 */
final class restore_mapping_test extends advanced_testcase {
    /**
     * The restored logs point at the restored activity, word and attempt, and the restore warns
     * about none of them.
     */
    public function test_restored_logs_point_at_the_restored_activity(): void {
        global $DB;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        set_config('buffersize', 0, 'logstore_standard');
        get_log_manager(true);
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_playercross');

        // An activity in another course first, so that no restored id can equal the original one.
        $other = $this->getDataGenerator()->create_course();
        $otherinstance = $this->getDataGenerator()->create_module('playercross', ['course' => $other->id]);
        $generator->create_word((int) $otherinstance->id, 'CASTLE');

        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('playercross', ['course' => $course->id]);
        $context = \context_module::instance($instance->cmid);
        // Log records whose user is not in the backup are skipped on restore.
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $word = $generator->create_word((int) $instance->id, 'GARDEN');
        $attempt = $generator->create_attempt((int) $instance->id, (int) $student->id, (int) $word->id);

        $this->setUser($student);
        round_started::create([
            'objectid' => $word->id, 'context' => $context, 'other' => ['termstotal' => 5],
        ])->trigger();
        round_completed::create([
            'objectid' => $attempt->id, 'context' => $context,
            'other' => ['completed' => 1, 'finalguessed' => 0, 'score' => 80, 'termsresolved' => 5, 'termstotal' => 5,
                'attemptsused' => 2, 'timeused' => 30, 'themewordid' => (int) $word->id],
        ])->trigger();
        $this->setUser($teacher);
        attempt_deleted::create([
            'objectid' => $attempt->id, 'context' => $context, 'relateduserid' => $student->id,
            'other' => ['playercrossid' => (int) $instance->id],
        ])->trigger();
        $this->setAdminUser();

        $newcourse = $this->backup_with_logs_and_restore($course);

        $newinstance = $DB->get_record('playercross', ['course' => $newcourse->id], '*', MUST_EXIST);
        $newword = $DB->get_record('playercross_words', ['playercrossid' => $newinstance->id], '*', MUST_EXIST);
        $newattempt = $DB->get_record('playercross_attempts', ['playercrossid' => $newinstance->id], '*', MUST_EXIST);
        $this->assertNotEquals($word->id, $newword->id);
        $this->assertNotEquals($attempt->id, $newattempt->id);

        $started = $this->restored_log('round_started', (int) $newcourse->id);
        $this->assertEquals($newword->id, $started['objectid']);

        $completed = $this->restored_log('round_completed', (int) $newcourse->id);
        $this->assertEquals($newattempt->id, $completed['objectid']);
        $this->assertEquals($newword->id, $completed['other']['themewordid']);
        $this->assertEquals(80, $completed['other']['score']);

        $deleted = $this->restored_log('attempt_deleted', (int) $newcourse->id);
        $this->assertEquals($newinstance->id, $deleted['other']['playercrossid']);
    }

    /**
     * Loads the restored log of an event of the activity in a course.
     *
     * @param string $event Short name of the event class.
     * @param int $courseid Course the log was restored into.
     * @return array The objectid and the decoded 'other' of the restored log.
     */
    private function restored_log(string $event, int $courseid): array {
        global $DB;

        $record = $DB->get_record('logstore_standard_log', [
            'eventname' => "\\mod_playercross\\event\\$event",
            'courseid' => $courseid,
        ], '*', MUST_EXIST);
        return ['objectid' => $record->objectid, 'other' => \logstore_standard\log\store::decode_other($record->other)];
    }

    /**
     * Backs the course up with its users and logs and restores it into a new course.
     *
     * @param \stdClass $course Source course.
     * @return \stdClass The course the backup was restored into.
     */
    private function backup_with_logs_and_restore(\stdClass $course): \stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $admin = get_admin();
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $admin->id
        );
        $bc->get_plan()->get_setting('logs')->set_value(true);
        $bc->execute_plan();
        $backupfile = $bc->get_results()['backup_destination'];
        $bc->destroy();

        $newcourse = $this->getDataGenerator()->create_course();
        $tempdir = \restore_controller::get_tempdir_name($newcourse->id, $admin->id);
        $backupfile->extract_to_pathname(
            get_file_packer('application/vnd.moodle.backup'),
            make_backup_temp_directory($tempdir)
        );
        $rc = new \restore_controller(
            $tempdir,
            $newcourse->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $admin->id,
            \backup::TARGET_EXISTING_ADDING
        );
        $rc->execute_precheck();
        $rc->execute_plan();
        $rc->destroy();

        return $newcourse;
    }
}
