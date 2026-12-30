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
 * Unit tests for view_page_service.
 *
 * @package    mod_playercross
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_playercross\local;

use context_module;

/**
 * Tests for view_page_service::build_page_data() — requires database and session.
 *
 * This is the orchestration entry point used by view.php on every GET: it decides
 * between showing the lobby, a round in progress, a finished round, or a
 * restriction notice (cooldown/round limit).
 *
 * @covers \mod_playercross\local\view_page_service
 * @covers \mod_playercross\local\round_presenter
 */
final class view_page_service_test extends \advanced_testcase {
    /** @var \stdClass Course used by the tests. */
    private \stdClass $course;

    /** @var \stdClass Student used by the tests. */
    private \stdClass $user;

    #[\Override]
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/playercross/lib.php');
        $this->course = $this->getDataGenerator()->create_course();
        $this->user   = $this->getDataGenerator()->create_user();
    }

    /**
     * Creates a playercross instance with a deterministic two-word pool: a theme
     * candidate ("escola") and the sole term ("livro").
     *
     * @param array $overrides Instance field overrides.
     * @return array{0: \stdClass, 1: \stdClass, 2: context_module} [instance, cm, context]
     */
    private function make_instance(array $overrides = []): array {
        $modgenerator = $this->getDataGenerator()->get_plugin_generator('mod_playercross');
        $record = array_merge([
            'course'           => $this->course->id,
            'num_terms'        => 1,
            'theme_min_length' => 6,
            'min_length'       => 3,
            'max_length'       => 15,
            'max_rounds'       => 0,
            'cooldown_amount'  => 0,
        ], $overrides);

        $instance = $modgenerator->create_instance($record);
        $modgenerator->create_word($instance->id, 'escola');
        $modgenerator->create_word($instance->id, 'livro');

        $cm = get_coursemodule_from_instance('playercross', $instance->id, $this->course->id, false, MUST_EXIST);
        $context = context_module::instance($cm->id);

        return [$instance, $cm, $context];
    }

    /**
     * A fresh visit builds a puzzle and shows the lobby, without starting the timer.
     *
     * @return void
     */
    public function test_build_page_data_shows_lobby_for_fresh_round(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['hastheme']);
        $this->assertTrue($ctx['showlobby']);
        $this->assertFalse($ctx['roundstarted']);
        $this->assertSame(0, $pagedata['cooldownremaining']);
        $this->assertSame(0, $pagedata['timeleft']);
    }

    /**
     * The puzzle built on a fresh visit is persisted to session, so a second call
     * sees the same round instead of building another puzzle.
     *
     * @return void
     */
    public function test_build_page_data_persists_picked_puzzle_across_calls(): void {
        [$instance, $cm, $context] = $this->make_instance();

        view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $state = round_service::load_state((int)$cm->id, $this->user->id);

        $this->assertGreaterThan(0, $state['themewordid']);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $statesecond = round_service::load_state((int)$cm->id, $this->user->id);

        $this->assertSame($state['themewordid'], $statesecond['themewordid']);
        $this->assertTrue($pagedata['templatecontext']['hastheme']);
    }

    /**
     * Once the round is finished, build_page_data reports it as such and computes
     * a real cooldown from the attempt that was just recorded, instead of building
     * a fresh puzzle.
     *
     * @return void
     */
    public function test_build_page_data_reflects_finished_round_and_computes_cooldown(): void {
        [$instance, $cm, $context] = $this->make_instance(['cooldown_amount' => 2, 'cooldown_unit' => 'minutes']);

        $state = round_service::load_state((int)$cm->id, $this->user->id);
        $state = round_service::ensure_round_state($state, $instance, (int)$cm->id, $this->user->id);
        [$state] = round_service::start_round($state, $instance, $this->user->id);
        $term = $state['terms'][0];
        [$state] = round_service::submit_term_guess(
            $state,
            $instance,
            (int)$cm->id,
            $this->user->id,
            (int)$term['wordid'],
            $term['word']
        );
        [$state] = round_service::submit_final_guess($state, $instance, (int)$cm->id, $this->user->id, 'escola');
        round_service::save_state((int)$cm->id, $this->user->id, $state);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);

        $this->assertGreaterThan(0, $pagedata['cooldownremaining']);
        $this->assertLessThan(DAYSECS, $pagedata['cooldownremaining']);
        $this->assertSame(0, $pagedata['timeleft']);
        $this->assertSame(0, $pagedata['timertotal']);
    }

    /**
     * The forfeit button is only meaningful while a round is actively being played:
     * hidden in the lobby (nothing to forfeit yet), shown once the round starts, and
     * hidden again once it finishes.
     *
     * @return void
     */
    public function test_build_page_data_shows_forfeit_only_during_active_round(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $lobbypagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $this->assertFalse($lobbypagedata['templatecontext']['showforfeit']);

        $state = round_service::load_state((int)$cm->id, $this->user->id);
        $state = round_service::ensure_round_state($state, $instance, (int)$cm->id, $this->user->id);
        [$state] = round_service::start_round($state, $instance, $this->user->id);
        round_service::save_state((int)$cm->id, $this->user->id, $state);

        $activepagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $this->assertTrue($activepagedata['templatecontext']['showforfeit']);

        [$state] = round_service::forfeit($state, $instance, (int)$cm->id, $this->user->id);
        round_service::save_state((int)$cm->id, $this->user->id, $state);

        $finishedpagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $this->assertFalse($finishedpagedata['templatecontext']['showforfeit']);
    }

    /**
     * The template context always carries the attempt-history toolbar URL and the
     * how-to-play help content shown in the in-game modal, regardless of round state.
     *
     * @return void
     */
    public function test_build_page_data_includes_toolbar_urls(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertStringContainsString('myattempts.php', $ctx['myattemptsurl']);
        $this->assertNotEmpty($ctx['helptitle']);
        $this->assertNotEmpty($ctx['introtext']);
        $this->assertFalse($ctx['showhud']);
        $this->assertSame('', $ctx['hudtext']);
    }

    /**
     * A student — who cannot manage the activity — never sees the manage-words or
     * report toolbar links.
     *
     * @return void
     */
    public function test_build_page_data_hides_manager_toolbar_for_student(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertFalse($ctx['canmanage']);
    }

    /**
     * Whoever can manage the activity sees the manage-words and report toolbar links.
     *
     * @return void
     */
    public function test_build_page_data_shows_manager_toolbar_for_teacher(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $this->setUser($teacher);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $teacher->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['canmanage']);
        $this->assertTrue($ctx['canviewreports']);
        $this->assertStringContainsString('managewords.php', $ctx['managewordsurl']);
        $this->assertStringContainsString('attemptsreport.php', $ctx['attemptsreporturl']);
    }

    /**
     * Regression test for the addinstance/managewords/viewreports capability split: a
     * non-editing teacher (mod/playercross:viewreports, but not mod/playercross:
     * managewords in the default archetype set) sees the report toolbar link but not
     * the manage-words one — the two are independently grantable per-activity
     * capabilities now, not a single course-wide "can add this activity" right.
     *
     * @return void
     */
    public function test_build_page_data_shows_report_but_not_managewords_for_noneditingteacher(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $this->course->id, 'teacher');
        $this->setUser($teacher);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $teacher->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertFalse($ctx['canmanage']);
        $this->assertTrue($ctx['canviewreports']);
    }

    /**
     * A student — who cannot manage the activity — never sees the inactive-words
     * warning, even when the pool genuinely has an inactive word.
     *
     * @return void
     */
    public function test_build_page_data_hides_inactive_words_for_non_manager(): void {
        [$instance, $cm, $context] = $this->make_instance();
        $modgenerator = $this->getDataGenerator()->get_plugin_generator('mod_playercross');
        // Two letters: below both the term range (min_length 3) and theme_min_length (6).
        $modgenerator->create_word($instance->id, 'oi');

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);

        $this->assertFalse($pagedata['templatecontext']['showwordsstatus']);
        $this->assertFalse($pagedata['templatecontext']['hasinactivewords']);
    }

    /**
     * Whoever can manage the activity sees the inactive-words warning, naming the
     * word and which role(s) it is missing from, alongside the per-role active-word
     * counts. theme_min_length is lowered from make_instance()'s default (6) to 5 so
     * the default pool ("escola", "livro") is fully active in both roles and only
     * the added word "oi" (2 letters, both as its own text and as its default clue)
     * shows up as missing — from both roles, since it is too short for either.
     *
     * @return void
     */
    public function test_build_page_data_shows_inactive_words_for_manager(): void {
        [$instance, $cm, $context] = $this->make_instance(['theme_min_length' => 5]);
        $modgenerator = $this->getDataGenerator()->get_plugin_generator('mod_playercross');
        $modgenerator->create_word($instance->id, 'oi');

        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $this->setUser($teacher);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $teacher->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showwordsstatus']);
        // Only "escola" and "livro" (make_instance()'s own default pool) count as active.
        $this->assertStringContainsString('2', $ctx['activewordscountterm']);
        $this->assertStringContainsString('2', $ctx['activewordscounttheme']);
        $this->assertTrue($ctx['hasinactivewords']);
        $this->assertTrue($ctx['hasnotterm']);
        $this->assertStringContainsString('oi', $ctx['nottermtext']);
        $this->assertTrue($ctx['hasnottheme']);
        $this->assertStringContainsString('oi', $ctx['notthemetext']);
    }

    /**
     * The per-role active-word counts are shown to a manager even when the pool has
     * no inactive words at all — it is a standing reassurance, not tied to a
     * warning. theme_min_length is lowered to 5 so "livro" (5 letters), whose clue
     * defaults to its own text, is eligible for the theme role too — at
     * make_instance()'s default of 6 it would not be, since its own clue is only 5
     * letters long.
     *
     * @return void
     */
    public function test_build_page_data_shows_active_count_without_any_inactive_words(): void {
        [$instance, $cm, $context] = $this->make_instance(['theme_min_length' => 5]);

        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $this->setUser($teacher);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $teacher->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showwordsstatus']);
        $this->assertStringContainsString('2', $ctx['activewordscountterm']);
        $this->assertStringContainsString('2', $ctx['activewordscounttheme']);
        $this->assertFalse($ctx['hasinactivewords']);
    }

    /**
     * The ranking toolbar link reflects the activity's show_ranking setting.
     *
     * @return void
     */
    public function test_build_page_data_hides_ranking_link_when_disabled(): void {
        [$instance, $cm, $context] = $this->make_instance(['show_ranking' => 0]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);

        $this->assertFalse($pagedata['templatecontext']['showranking']);
    }

    /**
     * The help modal shows the PlayerHUD explanation as soon as any of the round cost,
     * hint cost, or win-reward settings is configured.
     *
     * @return void
     */
    public function test_build_page_data_shows_hud_help_when_win_reward_configured(): void {
        [$instance, $cm, $context] = $this->make_instance(['hud_win_reward_item' => 999999]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showhud']);
        $this->assertNotEmpty($ctx['hudtext']);
    }

    /**
     * The help modal explains the hint button whenever hints are enabled — the
     * generator's own default.
     *
     * @return void
     */
    public function test_build_page_data_shows_hint_help_when_hints_enabled(): void {
        [$instance, $cm, $context] = $this->make_instance(['hints_enabled' => 1]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showhint']);
        $this->assertNotEmpty($ctx['hinttext']);
    }

    /**
     * The help modal drops the hint explanation entirely once the teacher disables
     * hints for the activity — there is nothing to explain.
     *
     * @return void
     */
    public function test_build_page_data_hides_hint_help_when_hints_disabled(): void {
        [$instance, $cm, $context] = $this->make_instance(['hints_enabled' => 0]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertFalse($ctx['showhint']);
        $this->assertSame('', $ctx['hinttext']);
    }

    /**
     * The help modal mentions the early-guess grade bonus only when grading is
     * actually active — the bonus is a percentage of the configured grade, so it is
     * meaningless (always zero) otherwise.
     *
     * @return void
     */
    public function test_build_page_data_shows_finalguess_bonus_when_grading_active(): void {
        [$instance, $cm, $context] = $this->make_instance(['grade' => 100]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showfinalguessbonus']);
        $this->assertStringContainsString('10', $ctx['finalguessbonustext']);
    }

    /**
     * The help modal drops the early-guess bonus mention when the activity has no
     * grade configured.
     *
     * @return void
     */
    public function test_build_page_data_hides_finalguess_bonus_when_no_grade(): void {
        [$instance, $cm, $context] = $this->make_instance(['grade' => 0]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertFalse($ctx['showfinalguessbonus']);
        $this->assertSame('', $ctx['finalguessbonustext']);
    }

    /**
     * The help modal mentions the ranking's own early-guess bonus whenever ranking is
     * enabled — independent of whether the activity also uses grading, since the
     * ranking bonus is scored against PLAYERCROSS_RANKING_BASE_POINTS, not the grade.
     *
     * @return void
     */
    public function test_build_page_data_shows_ranking_bonus_when_ranking_enabled(): void {
        [$instance, $cm, $context] = $this->make_instance(['grade' => 0, 'show_ranking' => 1]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showrankingbonus']);
        $this->assertStringContainsString('10', $ctx['rankingbonustext']);
    }

    /**
     * The help modal drops the ranking bonus mention when ranking is disabled,
     * regardless of the grade.
     *
     * @return void
     */
    public function test_build_page_data_hides_ranking_bonus_when_ranking_disabled(): void {
        [$instance, $cm, $context] = $this->make_instance(['grade' => 100, 'show_ranking' => 0]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertFalse($ctx['showrankingbonus']);
        $this->assertSame('', $ctx['rankingbonustext']);
    }

    /**
     * The help modal states the actual configured time limit, in minutes, whenever
     * the activity has a timer.
     *
     * @return void
     */
    public function test_build_page_data_shows_timer_help_with_actual_minutes(): void {
        [$instance, $cm, $context] = $this->make_instance(['timer_minutes' => 2]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showtimer']);
        $this->assertStringContainsString('2', $ctx['timertext']);
    }

    /**
     * The help modal drops the timer mention entirely for an activity with no time
     * limit — the generator's own default.
     *
     * @return void
     */
    public function test_build_page_data_hides_timer_help_when_no_timer_configured(): void {
        [$instance, $cm, $context] = $this->make_instance(['timer_minutes' => 0]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertFalse($ctx['showtimer']);
        $this->assertSame('', $ctx['timertext']);
    }

    /**
     * The help modal explains the "both required" win condition by default, matching
     * the activity's own default setting.
     *
     * @return void
     */
    public function test_build_page_data_wincondition_help_defaults_to_both(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertSame(get_string('help_wincondition_both', 'mod_playercross'), $ctx['winconditiontext']);
    }

    /**
     * The help modal switches to the "mystery-phrase only" explanation when the
     * activity is configured with that win condition.
     *
     * @return void
     */
    public function test_build_page_data_wincondition_help_reflects_finalonly_setting(): void {
        [$instance, $cm, $context] = $this->make_instance(['win_condition' => PLAYERCROSS_WINCONDITION_FINALONLY]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertSame(get_string('help_wincondition_finalonly', 'mod_playercross'), $ctx['winconditiontext']);
        $this->assertFalse($ctx['showtermloss']);
    }

    /**
     * The help modal warns about the automatic-loss risk only when it can actually
     * happen: "both required" win condition combined with a limited number of
     * attempts per term.
     *
     * @return void
     */
    public function test_build_page_data_shows_term_loss_warning_when_relevant(): void {
        [$instance, $cm, $context] = $this->make_instance([
            'win_condition' => PLAYERCROSS_WINCONDITION_BOTH,
            'max_attempts_per_term' => 3,
        ]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showtermloss']);
        $this->assertNotEmpty($ctx['termlosstext']);
    }

    /**
     * The help modal hides the automatic-loss warning when term attempts are
     * unlimited, since a term can then never run out of attempts.
     *
     * @return void
     */
    public function test_build_page_data_hides_term_loss_warning_when_attempts_unlimited(): void {
        [$instance, $cm, $context] = $this->make_instance([
            'win_condition' => PLAYERCROSS_WINCONDITION_BOTH,
            'max_attempts_per_term' => 0,
        ]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertFalse($ctx['showtermloss']);
        $this->assertSame('', $ctx['termlosstext']);
    }

    /**
     * The help modal warns about the mystery-phrase automatic-loss risk whenever
     * max_attempts_final_guess is a real number, regardless of win_condition — unlike
     * showtermloss, this is unconditional on the win condition since the phrase is
     * required to win under both modes.
     *
     * @return void
     */
    public function test_build_page_data_shows_final_guess_loss_warning_when_configured(): void {
        [$instance, $cm, $context] = $this->make_instance([
            'win_condition' => PLAYERCROSS_WINCONDITION_FINALONLY,
            'max_attempts_final_guess' => 3,
        ]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showfinalguessloss']);
        $this->assertNotEmpty($ctx['finalguesslosstext']);
    }

    /**
     * The help modal hides the mystery-phrase loss warning when final-guess attempts
     * are unlimited.
     *
     * @return void
     */
    public function test_build_page_data_hides_final_guess_loss_warning_when_unlimited(): void {
        [$instance, $cm, $context] = $this->make_instance(['max_attempts_final_guess' => 0]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertFalse($ctx['showfinalguessloss']);
        $this->assertSame('', $ctx['finalguesslosstext']);
    }

    /**
     * The help modal always explains the grade's own scoring mode when grading is
     * enabled, regardless of whether it is Binary or Linear — the student needs the
     * comparison to understand what the mode they were not given would have meant.
     *
     * @return void
     */
    public function test_build_page_data_explains_grade_scoring_mode_when_linear(): void {
        [$instance, $cm, $context] = $this->make_instance([
            'grade' => 100,
            'gradescoringmode' => PLAYERCROSS_SCORING_LINEAR,
        ]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showgradescoringmode']);
        $this->assertSame(
            get_string(
                'help_gradescoringmode',
                'mod_playercross',
                get_string('scoringmode_linear', 'mod_playercross')
            ),
            $ctx['gradescoringmodetext']
        );
    }

    /**
     * The same explanation must appear for Binary scoring too — the whole point is
     * that the student sees the comparison no matter which mode is actually active.
     *
     * @return void
     */
    public function test_build_page_data_explains_grade_scoring_mode_when_binary(): void {
        [$instance, $cm, $context] = $this->make_instance([
            'grade' => 100,
            'gradescoringmode' => PLAYERCROSS_SCORING_BINARY,
        ]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showgradescoringmode']);
        $this->assertSame(
            get_string(
                'help_gradescoringmode',
                'mod_playercross',
                get_string('scoringmode_binary', 'mod_playercross')
            ),
            $ctx['gradescoringmodetext']
        );
    }

    /**
     * An ungraded activity has no scoring mode worth explaining.
     *
     * @return void
     */
    public function test_build_page_data_hides_grade_scoring_mode_when_ungraded(): void {
        [$instance, $cm, $context] = $this->make_instance(['grade' => 0]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertFalse($ctx['showgradescoringmode']);
        $this->assertSame('', $ctx['gradescoringmodetext']);
    }

    /**
     * The help modal always explains the ranking's own scoring mode when ranking is
     * shown — independent of grading being enabled at all, since ranking uses its own
     * fixed-base formula (see gameplay_service::calculate_ranking_points()).
     *
     * grade=0 (ungraded) here deliberately: the ranking explanation must not depend on
     * grading being on.
     *
     * @return void
     */
    public function test_build_page_data_explains_ranking_scoring_mode_when_shown(): void {
        [$instance, $cm, $context] = $this->make_instance([
            'grade' => 0,
            'rankingscoringmode' => PLAYERCROSS_SCORING_LINEAR,
            'show_ranking' => 1,
        ]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showrankingscoringmode']);
        $this->assertSame(
            get_string(
                'help_rankingscoringmode',
                'mod_playercross',
                get_string('scoringmode_linear', 'mod_playercross')
            ),
            $ctx['rankingscoringmodetext']
        );
    }

    /**
     * The help modal hides the ranking scoring-mode explanation when ranking itself
     * is turned off.
     *
     * @return void
     */
    public function test_build_page_data_hides_ranking_scoring_mode_when_ranking_off(): void {
        [$instance, $cm, $context] = $this->make_instance(['show_ranking' => 0]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertFalse($ctx['showrankingscoringmode']);
        $this->assertSame('', $ctx['rankingscoringmodetext']);
    }

    /**
     * The grade and ranking scoring-mode explanations are independent settings, each
     * with its own wording ("nota" vs "ranking") — both must show at once when both
     * are enabled, even with the same underlying mode, since neither text restates
     * the other's subject.
     *
     * @return void
     */
    public function test_build_page_data_shows_both_scoring_mode_explanations_together(): void {
        [$instance, $cm, $context] = $this->make_instance([
            'grade' => 100,
            'gradescoringmode' => PLAYERCROSS_SCORING_LINEAR,
            'rankingscoringmode' => PLAYERCROSS_SCORING_LINEAR,
            'show_ranking' => 1,
        ]);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['showgradescoringmode']);
        $this->assertTrue($ctx['showrankingscoringmode']);
        $this->assertNotSame($ctx['gradescoringmodetext'], $ctx['rankingscoringmodetext']);
    }

    /**
     * When the round limit is reached before a puzzle is even built, the
     * restriction notice is surfaced instead of a fresh theme.
     *
     * @return void
     */
    public function test_build_page_data_shows_restriction_notice_when_round_limit_reached(): void {
        [$instance, $cm, $context] = $this->make_instance(['max_rounds' => 1]);
        $modgenerator = $this->getDataGenerator()->get_plugin_generator('mod_playercross');
        $theme = $modgenerator->create_word($instance->id, 'caderno');
        $modgenerator->create_attempt($instance->id, $this->user->id, $theme->id);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertFalse($ctx['hastheme']);
        $this->assertStringContainsString('1', $ctx['nogamewords']);
        $this->assertSame(0, $pagedata['cooldownremaining']);
    }

    /**
     * The restriction branch (round limit/cooldown reached before a puzzle is even
     * built) must report the round as finished so the header timer badge stays
     * hidden, even though no round was actually finished in this session — a
     * regression guard for the badge showing a stray "0" whenever a timer is
     * configured and the player is blocked from starting a new round.
     *
     * @return void
     */
    public function test_build_page_data_restriction_notice_hides_timer_badge(): void {
        [$instance, $cm, $context] = $this->make_instance(['max_rounds' => 1, 'timer_seconds' => 60]);
        $modgenerator = $this->getDataGenerator()->get_plugin_generator('mod_playercross');
        $theme = $modgenerator->create_word($instance->id, 'caderno');
        $modgenerator->create_attempt($instance->id, $this->user->id, $theme->id);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $ctx = $pagedata['templatecontext'];

        $this->assertTrue($ctx['roundfinished']);
        $this->assertFalse($ctx['hastheme']);
    }

    /**
     * A user's very first page load of any PlayerCross activity is flagged to
     * auto-show the how-to-play intro, and that first load immediately marks the
     * site-wide preference so it is never repeated — including on the very same
     * lobby, matching intro_service's own contract.
     *
     * @return void
     */
    public function test_build_page_data_flags_autoshow_intro_once_on_lobby(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $this->assertFalse(intro_service::has_seen_intro($this->user->id));

        $first = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $this->assertTrue($first['shouldautoshowintro']);
        $this->assertTrue(intro_service::has_seen_intro($this->user->id));

        $second = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);
        $this->assertFalse($second['shouldautoshowintro']);
    }

    /**
     * The auto-show flag is site-wide, not per-activity: a user who already saw
     * the intro on one activity must not see it again on a second, different one.
     *
     * @return void
     */
    public function test_build_page_data_autoshow_intro_does_not_repeat_across_activities(): void {
        [$instancea, $cma, $contexta] = $this->make_instance();
        [$instanceb, $cmb, $contextb] = $this->make_instance();

        $firstactivity = view_page_service::build_page_data($cma, $instancea, $contexta, $this->user->id);
        $this->assertTrue($firstactivity['shouldautoshowintro']);

        $secondactivity = view_page_service::build_page_data($cmb, $instanceb, $contextb, $this->user->id);
        $this->assertFalse($secondactivity['shouldautoshowintro']);
    }

    /**
     * The auto-show flag is still surfaced on the finished-round branch of
     * build_page_data, not only on the fresh-lobby branch.
     *
     * @return void
     */
    public function test_build_page_data_flags_autoshow_intro_on_finished_round_branch(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $state = round_service::load_state((int)$cm->id, $this->user->id);
        $state = round_service::ensure_round_state($state, $instance, (int)$cm->id, $this->user->id);
        [$state] = round_service::start_round($state, $instance, $this->user->id);
        $term = $state['terms'][0];
        [$state] = round_service::submit_term_guess(
            $state,
            $instance,
            (int)$cm->id,
            $this->user->id,
            (int)$term['wordid'],
            $term['word']
        );
        [$state] = round_service::submit_final_guess($state, $instance, (int)$cm->id, $this->user->id, 'escola');
        round_service::save_state((int)$cm->id, $this->user->id, $state);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);

        $this->assertTrue($pagedata['shouldautoshowintro']);
        $this->assertTrue(intro_service::has_seen_intro($this->user->id));
    }

    /**
     * The auto-show flag is still surfaced on the round-restriction branch of
     * build_page_data (round limit already reached before a puzzle is even built).
     *
     * @return void
     */
    public function test_build_page_data_flags_autoshow_intro_on_restriction_branch(): void {
        [$instance, $cm, $context] = $this->make_instance(['max_rounds' => 1]);
        $modgenerator = $this->getDataGenerator()->get_plugin_generator('mod_playercross');
        $theme = $modgenerator->create_word($instance->id, 'caderno');
        $modgenerator->create_attempt($instance->id, $this->user->id, $theme->id);

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);

        $this->assertTrue($pagedata['shouldautoshowintro']);
        $this->assertTrue(intro_service::has_seen_intro($this->user->id));
    }

    /**
     * The help modal content always carries the review hint pointing back to the
     * toolbar help icon, regardless of round state.
     *
     * @return void
     */
    public function test_build_page_data_includes_review_hint_in_help_context(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $pagedata = view_page_service::build_page_data($cm, $instance, $context, $this->user->id);

        $this->assertNotEmpty($pagedata['templatecontext']['reviewhint']);
    }

    /**
     * Records a finished round for the test student, the moment they enter the ranking.
     *
     * @param \stdClass $instance Activity instance.
     * @param int $userid User id.
     * @return void
     */
    private function finish_round(\stdClass $instance, int $userid): void {
        $modgenerator = $this->getDataGenerator()->get_plugin_generator('mod_playercross');
        $modgenerator->create_attempt($instance->id, $userid, 1);
    }

    /**
     * A student who has not finished a round is not in the ranking yet, so nothing is said and nothing is recorded.
     *
     * @return void
     */
    public function test_build_page_data_no_ranking_notice_before_first_round(): void {
        [$instance, $cm, $context] = $this->make_instance();

        $ctx = view_page_service::build_page_data($cm, $instance, $context, (int)$this->user->id)['templatecontext'];

        $this->assertFalse($ctx['showrankingnotice']);
        $this->assertFalse(ranking_preferences::has_choice((int)$this->user->id));
    }

    /**
     * The first visit after entering the ranking tells the student once and records that the name is shown; the
     * next visit says nothing.
     *
     * @return void
     */
    public function test_build_page_data_tells_student_about_ranking_once(): void {
        [$instance, $cm, $context] = $this->make_instance();
        $this->finish_round($instance, (int)$this->user->id);

        $ctx = view_page_service::build_page_data($cm, $instance, $context, (int)$this->user->id)['templatecontext'];

        $this->assertTrue($ctx['showrankingnotice']);
        $this->assertSame(get_string('rankingnotice', 'mod_playercross'), $ctx['rankingnoticetext']);
        $this->assertSame((int)$cm->id, $ctx['rankingnoticecmid']);
        $this->assertFalse(ranking_preferences::is_anonymous((int)$this->user->id));

        $again = view_page_service::build_page_data($cm, $instance, $context, (int)$this->user->id)['templatecontext'];
        $this->assertFalse($again['showrankingnotice']);
    }

    /**
     * A student who already chose to stay anonymous in another activity is not told again, and stays anonymous.
     *
     * @return void
     */
    public function test_build_page_data_keeps_an_earlier_choice(): void {
        [$instance, $cm, $context] = $this->make_instance();
        $this->finish_round($instance, (int)$this->user->id);
        ranking_preferences::set_anonymous((int)$this->user->id, true);

        $ctx = view_page_service::build_page_data($cm, $instance, $context, (int)$this->user->id)['templatecontext'];

        $this->assertFalse($ctx['showrankingnotice']);
        $this->assertTrue(ranking_preferences::is_anonymous((int)$this->user->id));
    }

    /**
     * With the ranking off nobody sees the student, so the notice is not shown and no choice is recorded.
     *
     * @return void
     */
    public function test_build_page_data_no_ranking_notice_when_ranking_off(): void {
        [$instance, $cm, $context] = $this->make_instance(['show_ranking' => 0]);
        $this->finish_round($instance, (int)$this->user->id);

        $ctx = view_page_service::build_page_data($cm, $instance, $context, (int)$this->user->id)['templatecontext'];

        $this->assertFalse($ctx['showrankingnotice']);
        $this->assertFalse(ranking_preferences::has_choice((int)$this->user->id));
    }

    /**
     * Staff never appear in the ranking, so a teacher who played a round is not told about it.
     *
     * @return void
     */
    public function test_build_page_data_no_ranking_notice_for_staff(): void {
        [$instance, $cm, $context] = $this->make_instance();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $this->finish_round($instance, (int)$teacher->id);

        $ctx = view_page_service::build_page_data($cm, $instance, $context, (int)$teacher->id)['templatecontext'];

        $this->assertFalse($ctx['showrankingnotice']);
    }
}
