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
 * Unit tests for ranking_service.
 *
 * @package    mod_playercross
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_playercross\local;

/**
 * Tests for ranking_service — requires database.
 *
 * @covers \mod_playercross\local\ranking_service
 */
final class ranking_service_test extends \advanced_testcase {
    /** @var \stdClass Course used by the tests. */
    private \stdClass $course;

    /** @var \stdClass Activity instance used by the tests, with ->cmid and ->id. */
    private \stdClass $instance;

    /** @var \stdClass Real course_modules record for the instance. */
    private \stdClass $cm;

    /** @var \stdClass Theme word used to seed attempts. */
    private \stdClass $theme;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $this->course = $this->getDataGenerator()->create_course();
        $modgenerator = $this->getDataGenerator()->get_plugin_generator('mod_playercross');
        $this->instance = $modgenerator->create_instance(['course' => $this->course->id]);
        $this->cm = get_coursemodule_from_instance(
            'playercross',
            $this->instance->id,
            $this->course->id,
            false,
            MUST_EXIST
        );
        $this->theme = $modgenerator->create_word($this->instance->id, 'escola');
    }

    /**
     * Inserts one finished attempt record for a user.
     *
     * @param \stdClass $user User.
     * @param float $score Score for the attempt.
     * @param int $attemptsused Attempts used.
     * @param int $timeused Time used, in seconds.
     * @return void
     */
    private function add_attempt(\stdClass $user, float $score, int $attemptsused = 1, int $timeused = 10): void {
        $modgenerator = $this->getDataGenerator()->get_plugin_generator('mod_playercross');
        $modgenerator->create_attempt($this->instance->id, $user->id, $this->theme->id, [
            'attempts_used' => $attemptsused,
            'time_used'     => $timeused,
            'score'         => $score,
        ]);
    }

    /**
     * An activity with no attempts yields an empty ranking.
     *
     * @return void
     */
    public function test_get_ranking_is_empty_without_attempts(): void {
        $user = $this->getDataGenerator()->create_user();

        $ranking = ranking_service::get_ranking($this->instance, $this->cm, $user->id);

        $this->assertTrue($ranking['isempty']);
        $this->assertSame([], $ranking['rows']);
        $this->assertFalse($ranking['hasoutsider']);
    }

    /**
     * Rows are ordered by total score descending.
     *
     * @return void
     */
    public function test_get_ranking_orders_by_score_desc(): void {
        $lowuser = $this->getDataGenerator()->create_user();
        $highuser = $this->getDataGenerator()->create_user();

        $this->add_attempt($lowuser, 20);
        $this->add_attempt($highuser, 80);

        $ranking = ranking_service::get_ranking($this->instance, $this->cm, $highuser->id);

        $this->assertFalse($ranking['isempty']);
        $this->assertCount(2, $ranking['rows']);
        $this->assertSame('80.00', $ranking['rows'][0]['totalscore']);
        $this->assertSame(1, $ranking['rows'][0]['position']);
        $this->assertTrue($ranking['rows'][0]['iscurrentuser']);
        $this->assertSame('20.00', $ranking['rows'][1]['totalscore']);
    }

    /**
     * Ranking is driven by rankingpoints, not score — they can genuinely diverge
     * (independent scoring modes, uncapped early-guess bonus), and the ranking must
     * follow rankingpoints even when it disagrees with the grade score.
     *
     * @return void
     */
    public function test_get_ranking_orders_by_rankingpoints_not_score(): void {
        $modgenerator = $this->getDataGenerator()->get_plugin_generator('mod_playercross');
        $lowranking = $this->getDataGenerator()->create_user();
        $highranking = $this->getDataGenerator()->create_user();

        // Higher score but lower rankingpoints — must rank second.
        $modgenerator->create_attempt($this->instance->id, $lowranking->id, $this->theme->id, [
            'score'         => 90.0,
            'rankingpoints' => 30.0,
        ]);
        // Lower score but higher rankingpoints — must rank first.
        $modgenerator->create_attempt($this->instance->id, $highranking->id, $this->theme->id, [
            'score'         => 10.0,
            'rankingpoints' => 70.0,
        ]);

        $ranking = ranking_service::get_ranking($this->instance, $this->cm, $highranking->id);

        $this->assertSame('70.00', $ranking['rows'][0]['totalscore']);
        $this->assertTrue($ranking['rows'][0]['iscurrentuser']);
        $this->assertSame('30.00', $ranking['rows'][1]['totalscore']);
    }

    /**
     * Only the top 5 users appear in rows; a lower-ranked current user gets an
     * outsider row instead of being silently dropped.
     *
     * @return void
     */
    public function test_get_ranking_top5_and_outsider_row(): void {
        $scores = [60, 50, 40, 30, 20, 10];
        $users = [];
        foreach ($scores as $score) {
            $user = $this->getDataGenerator()->create_user();
            $this->add_attempt($user, $score);
            $users[] = $user;
        }
        $lastuser = end($users);

        $ranking = ranking_service::get_ranking($this->instance, $this->cm, $lastuser->id);

        $this->assertCount(5, $ranking['rows']);
        $this->assertTrue($ranking['hasoutsider']);
        $this->assertNotNull($ranking['outsiderrow']);
        $this->assertSame(6, $ranking['outsiderrow']['position']);
        $this->assertSame('10.00', $ranking['outsiderrow']['totalscore']);
        $this->assertTrue($ranking['outsiderrow']['iscurrentuser']);

        foreach ($ranking['rows'] as $row) {
            $this->assertFalse($row['iscurrentuser']);
        }
    }

    /**
     * A user who can manage the activity (editingteacher) never appears in the ranking,
     * even with attempts of their own — the ranking is student-facing, not a raw attempts
     * dump, so a teacher previewing the activity must not pollute it.
     *
     * @return void
     */
    public function test_get_ranking_excludes_users_who_can_manage_the_activity(): void {
        $student = $this->getDataGenerator()->create_user();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $this->getDataGenerator()->enrol_user($teacher->id, $this->course->id, 'editingteacher');

        $this->add_attempt($student, 50);
        $this->add_attempt($teacher, 999);

        $ranking = ranking_service::get_ranking($this->instance, $this->cm, $student->id);

        $this->assertCount(1, $ranking['rows']);
        $this->assertSame(fullname($student), $ranking['rows'][0]['fullname']);
        $this->assertFalse($ranking['hasoutsider']);
    }

    /**
     * With SEPARATEGROUPS, the ranking only includes members of the current
     * user's own group, never students from a different group.
     *
     * @return void
     */
    public function test_get_ranking_separategroups_filters_by_group_membership(): void {
        global $DB;

        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->cm->id]);
        $this->cm = get_coursemodule_from_instance(
            'playercross',
            $this->instance->id,
            $this->course->id,
            false,
            MUST_EXIST
        );

        $groupa = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $groupb = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);

        // Explicit, guaranteed-distinct names — the generator's default random pool can
        // otherwise draw the same fullname for two of these three users, making the
        // fullname-based assertions below flaky (MDL random name generator collision).
        $usera = $this->getDataGenerator()->create_user(['firstname' => 'Alpha', 'lastname' => 'Groupmembera']);
        $userb = $this->getDataGenerator()->create_user(['firstname' => 'Beta', 'lastname' => 'Groupmemberb']);
        $userc = $this->getDataGenerator()->create_user(['firstname' => 'Gamma', 'lastname' => 'Outsider']);

        // Adding a group member silently no-ops for a user who isn't enrolled in the
        // group's course (is_enrolled() guard inside groups_add_member()) — enrol first
        // or the membership never lands.
        $this->getDataGenerator()->enrol_user($usera->id, $this->course->id);
        $this->getDataGenerator()->enrol_user($userb->id, $this->course->id);
        $this->getDataGenerator()->enrol_user($userc->id, $this->course->id);

        $this->getDataGenerator()->create_group_member(['groupid' => $groupa->id, 'userid' => $usera->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupa->id, 'userid' => $userb->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupb->id, 'userid' => $userc->id]);

        $this->add_attempt($usera, 50);
        $this->add_attempt($userb, 40);
        $this->add_attempt($userc, 90);
        // Every student kept their name, so the names prove which rows the group filter let through.
        foreach ([$usera, $userb, $userc] as $user) {
            ranking_preferences::set_anonymous((int)$user->id, false);
        }

        $ranking = ranking_service::get_ranking($this->instance, $this->cm, $usera->id);

        $seenuserids = array_map(
            fn(array $row): string => $row['fullname'],
            $ranking['rows']
        );
        $this->assertCount(2, $ranking['rows']);
        $this->assertContains(fullname($usera), $seenuserids);
        $this->assertContains(fullname($userb), $seenuserids);
        $this->assertNotContains(fullname($userc), $seenuserids);
    }

    /**
     * With SEPARATEGROUPS, staff in no group read the whole ranking when their role has
     * moodle/site:accessallgroups (editing teacher and manager by default), and an empty one without it.
     *
     * @return void
     */
    public function test_get_ranking_separategroups_staff_with_accessallgroups_see_everyone(): void {
        global $DB;

        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->cm->id]);
        $this->cm = get_coursemodule_from_instance(
            'playercross',
            $this->instance->id,
            $this->course->id,
            false,
            MUST_EXIST
        );

        $generator = $this->getDataGenerator();
        foreach ([50, 40] as $points) {
            $group = $generator->create_group(['courseid' => $this->course->id]);
            $student = $generator->create_and_enrol($this->course, 'student');
            $generator->create_group_member(['groupid' => $group->id, 'userid' => $student->id]);
            $this->add_attempt($student, $points);
        }

        foreach (['editingteacher' => 2, 'manager' => 2, 'teacher' => 0] as $role => $expected) {
            $viewer = $generator->create_and_enrol($this->course, $role);
            $ranking = ranking_service::get_ranking($this->instance, $this->cm, (int)$viewer->id);
            $this->assertCount($expected, $ranking['rows'], $role);
            $this->assertSame($expected === 0, $ranking['isempty'], $role);
        }
    }

    /**
     * With SEPARATEGROUPS, a user who belongs to more than one group sees the union
     * of every one of those groups' members — a teammate shared between two of the
     * user's own groups must appear only once, not be dropped or duplicated. This is
     * the scenario resolve_user_filter()'s bulk group-membership query needs to
     * aggregate correctly across groups, unlike the single-group case above where a
     * bulk query and a one-group loop are indistinguishable.
     *
     * @return void
     */
    public function test_get_ranking_separategroups_unions_members_across_users_own_groups(): void {
        global $DB;

        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->cm->id]);
        $this->cm = get_coursemodule_from_instance(
            'playercross',
            $this->instance->id,
            $this->course->id,
            false,
            MUST_EXIST
        );

        $groupa = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $groupb = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $groupc = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);

        $usera = $this->getDataGenerator()->create_user(['firstname' => 'Alpha', 'lastname' => 'Multigroup']);
        $userb = $this->getDataGenerator()->create_user(['firstname' => 'Beta', 'lastname' => 'Shared']);
        $userc = $this->getDataGenerator()->create_user(['firstname' => 'Gamma', 'lastname' => 'SecondGroupOnly']);
        $userd = $this->getDataGenerator()->create_user(['firstname' => 'Delta', 'lastname' => 'Outsider']);

        foreach ([$usera, $userb, $userc, $userd] as $user) {
            $this->getDataGenerator()->enrol_user($user->id, $this->course->id);
        }

        // Usera belongs to both groupa and groupb; userb is shared between the same
        // two groups (must be deduplicated, not counted/returned twice); userc is
        // reachable only via groupb; userd is in groupc, which usera never joins.
        $this->getDataGenerator()->create_group_member(['groupid' => $groupa->id, 'userid' => $usera->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupa->id, 'userid' => $userb->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupb->id, 'userid' => $usera->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupb->id, 'userid' => $userb->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupb->id, 'userid' => $userc->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupc->id, 'userid' => $userd->id]);

        $this->add_attempt($usera, 50);
        $this->add_attempt($userb, 40);
        $this->add_attempt($userc, 90);
        $this->add_attempt($userd, 10);
        // Every student kept their name, so the names prove which rows the group filter let through.
        foreach ([$usera, $userb, $userc, $userd] as $user) {
            ranking_preferences::set_anonymous((int)$user->id, false);
        }

        $ranking = ranking_service::get_ranking($this->instance, $this->cm, $usera->id);

        $seennames = array_map(fn(array $row): string => $row['fullname'], $ranking['rows']);
        $this->assertCount(3, $ranking['rows']);
        $this->assertContains(fullname($usera), $seennames);
        $this->assertContains(fullname($userb), $seennames);
        $this->assertContains(fullname($userc), $seennames);
        $this->assertNotContains(fullname($userd), $seennames);
        // Userb's single row (not two) is the direct proof of deduplication across groups.
        $this->assertCount(1, array_filter($seennames, fn(string $name): bool => $name === fullname($userb)));
    }

    /**
     * Regression test for the security audit finding (ported from mod_playerwords,
     * which the same bug was found and fixed in first): the ranking used to build the
     * displayed name with $DB->sql_fullname() directly, ignoring both
     * $CFG->fullnamedisplay and the moodle/site:viewfullnames capability. A student
     * viewer (who holds neither capability nor an override by default) must see the
     * surname hidden exactly like every other page on a site configured this way.
     *
     * @return void
     */
    public function test_get_ranking_hides_surname_without_viewfullnames_capability(): void {
        global $CFG;

        $CFG->fullnamedisplay = 'firstname';

        $viewer = $this->getDataGenerator()->create_user(['firstname' => 'Ana', 'lastname' => 'Secret']);
        $this->getDataGenerator()->enrol_user($viewer->id, $this->course->id, 'student');
        $this->add_attempt($viewer, 50);

        $this->setUser($viewer);

        $ranking = ranking_service::get_ranking($this->instance, $this->cm, $viewer->id);

        $this->assertCount(1, $ranking['rows']);
        $this->assertSame('Ana', $ranking['rows'][0]['fullname']);
    }

    /**
     * Companion to the test above: a viewer who does hold moodle/site:viewfullnames
     * (the default teacher archetype, which is not excluded from the ranking itself
     * since it lacks mod/playercross:addinstance) must still see the full name, proving
     * the fix does not over-restrict visibility for roles the site trusts with it.
     *
     * @return void
     */
    public function test_get_ranking_shows_full_name_with_viewfullnames_capability(): void {
        global $CFG;

        $CFG->fullnamedisplay = 'firstname';

        $viewer = $this->getDataGenerator()->create_user(['firstname' => 'Ana', 'lastname' => 'Secret']);
        $this->getDataGenerator()->enrol_user($viewer->id, $this->course->id, 'teacher');
        $this->add_attempt($viewer, 50);

        $this->setUser($viewer);

        $ranking = ranking_service::get_ranking($this->instance, $this->cm, $viewer->id);

        $this->assertCount(1, $ranking['rows']);
        $this->assertSame('Ana Secret', $ranking['rows'][0]['fullname']);
    }

    /**
     * Until a classmate is told about the ranking, the viewer sees them as an anonymous student, in the same place
     * and with the same points; the viewer still reads their own name.
     *
     * @return void
     */
    public function test_get_ranking_shows_classmate_not_told_yet_as_anonymous(): void {
        $viewer = $this->getDataGenerator()->create_user(['firstname' => 'Ana', 'lastname' => 'Viewer']);
        $other = $this->getDataGenerator()->create_user(['firstname' => 'Bia', 'lastname' => 'Other']);
        $this->add_attempt($other, 90);
        $this->add_attempt($viewer, 40);

        $ranking = ranking_service::get_ranking($this->instance, $this->cm, (int)$viewer->id);

        $this->assertSame(get_string('ranking_anonymous', 'mod_playercross'), $ranking['rows'][0]['fullname']);
        $this->assertSame(1, $ranking['rows'][0]['position']);
        $this->assertSame(format_float(90, 2), $ranking['rows'][0]['totalscore']);
        $this->assertSame(fullname($viewer), $ranking['rows'][1]['fullname']);
    }

    /**
     * A classmate who was told and kept their name is named; one who chose to hide it stays anonymous.
     *
     * @return void
     */
    public function test_get_ranking_follows_each_classmate_choice(): void {
        $viewer = $this->getDataGenerator()->create_user();
        $kept = $this->getDataGenerator()->create_user();
        $hidden = $this->getDataGenerator()->create_user();
        $this->add_attempt($kept, 90);
        $this->add_attempt($hidden, 80);
        $this->add_attempt($viewer, 10);
        ranking_preferences::set_anonymous((int)$kept->id, false);
        ranking_preferences::set_anonymous((int)$hidden->id, true);

        $ranking = ranking_service::get_ranking($this->instance, $this->cm, (int)$viewer->id);

        $this->assertSame(fullname($kept), $ranking['rows'][0]['fullname']);
        $this->assertSame(get_string('ranking_anonymous', 'mod_playercross'), $ranking['rows'][1]['fullname']);
    }

    /**
     * A student outside the top who chose to hide their name still reads it on their own outsider row.
     *
     * @return void
     */
    public function test_get_ranking_outsider_row_names_the_viewer(): void {
        for ($i = 0; $i < ranking_service::TOP_N; $i++) {
            $this->add_attempt($this->getDataGenerator()->create_user(), 100);
        }
        $viewer = $this->getDataGenerator()->create_user();
        $this->add_attempt($viewer, 1);
        ranking_preferences::set_anonymous((int)$viewer->id, true);

        $ranking = ranking_service::get_ranking($this->instance, $this->cm, (int)$viewer->id);

        $this->assertTrue($ranking['hasoutsider']);
        $this->assertSame(fullname($viewer), $ranking['outsiderrow']['fullname']);
    }

    /**
     * A student is in the ranking once they finished a round, not before; staff never are.
     *
     * @return void
     */
    public function test_is_ranked(): void {
        $context = \context_module::instance($this->cm->id);
        $student = $this->getDataGenerator()->create_user();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $this->getDataGenerator()->enrol_user($teacher->id, $this->course->id, 'editingteacher');

        $this->assertFalse(ranking_service::is_ranked($this->instance, $context, (int)$student->id));

        $modgenerator = $this->getDataGenerator()->get_plugin_generator('mod_playercross');
        $modgenerator->create_attempt($this->instance->id, $student->id, $this->theme->id, [
            'completed' => 0,
            'score' => 0,
            'timefinished' => 0,
        ]);
        $this->assertFalse(ranking_service::is_ranked($this->instance, $context, (int)$student->id));

        $this->add_attempt($student, 0);
        $this->add_attempt($teacher, 100);
        $this->assertTrue(ranking_service::is_ranked($this->instance, $context, (int)$student->id));
        $this->assertFalse(ranking_service::is_ranked($this->instance, $context, (int)$teacher->id));
    }
}
