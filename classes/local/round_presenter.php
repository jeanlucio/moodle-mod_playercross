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
 * Round presenter service.
 *
 * @package    mod_playercross
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_playercross\local;

use core_text;

/**
 * Builds round-related template context fragments, shared by the full-page render
 * and by the AJAX partial responses.
 *
 * The security invariant every method here must uphold (SCOPE.md §7): the mystery
 * phrase and any unresolved term's word text are never included in the returned
 * context unless the round has actually finished server-side — with one narrow
 * exception: once state['finalguesscorrect'] is true, every mystery-phrase slot is
 * already independently revealed letter-by-letter (submit_final_guess() merges
 * themeslots into revealedslots the moment the guess is confirmed correct, and the
 * only other way to reach finalguesscorrect — every slot already incidentally
 * revealed via terms/hints — means the same is already true), so surfacing that same
 * word as a single string is not a new leak, just a different rendering of
 * information already on screen. build_round_panel_context() relies on this to
 * collapse the phrase's own tile grid into plain text as soon as it is confirmed,
 * mirroring what already happens per-term, without waiting for the whole round to end.
 */
class round_presenter {
    /**
     * Builds the mystery-phrase tile data, grouped by word: one entry per word of the
     * phrase (the theme concept's own clue, see puzzle_builder), each holding that
     * word's own per-position tile row — so the template can render a visual gap
     * between words instead of one continuous, spaceless run of letters. Hidden tiles
     * carry their slot number, so the student can see which term covers which position
     * before it is revealed.
     *
     * @param array $state Session state.
     * @param bool $roundfinished Whether the current round is finished.
     * @return array Array of {tiles: array} word groups.
     */
    public static function build_phrase_tiles(array $state, bool $roundfinished): array {
        $originalwords = word_normalizer::original_phrase_tokens($state['themeclue']);

        $groups = [];
        $position = 0;
        foreach ($state['themewords'] as $index => $word) {
            $wordlength = count(word_normalizer::chars($word));
            $wordslots = array_slice($state['themeslots'], $position, $wordlength);
            $groups[] = ['tiles' => self::build_word_tiles(
                $word,
                $originalwords[$index] ?? $word,
                $wordslots,
                $state['revealedslots'],
                $roundfinished
            )];
            $position += $wordlength;
        }
        return $groups;
    }

    /**
     * Builds one word's per-letter tile row from its own per-position slot array
     * (already computed round-wide by puzzle_builder — see SCOPE.md §20.2 v1.7): every
     * letter always has a slot number, so a solved term can cross-reveal a shared
     * letter directly in another term, not only through the mystery phrase.
     *
     * A revealed tile shows $originalword's own accented/cedilla'd letter rather than
     * $word's normalized one — matching what round_result.mustache's final "the word
     * was X" reveal already shows — as long as the two stay the same length
     * character-for-character; word_normalizer::normalize() only ever strips a
     * diacritic off a letter, never merges or drops one, but this still falls back to
     * the normalized letter rather than risk a misaligned position on the rare word
     * where that assumption does not hold.
     *
     * @param string $word A word, already normalized (the theme word or a term's own word).
     * @param string $originalword The same word in its original spelling (accents kept).
     * @param int[] $slots Per-position slot numbers, parallel to $word's characters.
     * @param array $revealedslots Currently revealed slot numbers.
     * @param bool $reveal Whether the whole word is already known (resolved, or round finished).
     * @return array
     */
    private static function build_word_tiles(
        string $word,
        string $originalword,
        array $slots,
        array $revealedslots,
        bool $reveal
    ): array {
        $chars = word_normalizer::chars($word);
        $originalchars = word_normalizer::chars($originalword);
        $useoriginal = count($originalchars) === count($chars);

        $tiles = [];
        foreach ($chars as $position => $char) {
            $slot = $slots[$position];
            $isrevealed = $reveal || in_array($slot, $revealedslots, true);
            $displaychar = $useoriginal ? $originalchars[$position] : $char;
            $letter = $isrevealed ? core_text::strtoupper($displaychar) : '';

            $tiles[] = [
                'letter'    => s($letter),
                'revealed'  => $isrevealed,
                'slotnum'   => $isrevealed ? '' : (string)$slot,
                'arialabel' => $isrevealed
                    ? get_string('tile_state_revealed', 'mod_playercross', $letter)
                    : get_string('tile_state_hidden_numbered', 'mod_playercross', $slot),
            ];
        }
        return $tiles;
    }

    /**
     * Builds the per-term view rows. The term's own phrase (clue) is always included —
     * it is the question itself, not an optional reveal — while the answer is only
     * shown letter-by-letter through build_word_tiles(), or in full once resolved or
     * the round has finished.
     *
     * @param \stdClass $instance Activity instance.
     * @param array $state Session state.
     * @param bool $roundfinished Whether the current round is finished.
     * @return array
     */
    public static function build_term_rows(\stdClass $instance, array $state, bool $roundfinished): array {
        $maxattempts = (int)($instance->max_attempts_per_term ?? 0);

        $rows = [];
        foreach ($state['terms'] as $term) {
            $reveal = $roundfinished || $term['resolved'];
            $canguess = !$term['resolved'] && !$term['exhausted'] && !$roundfinished;

            // Same "∞ for no limit" convention already used for the hints-remaining
            // badge (build_global_hint_context()).
            $attemptsremainingvalue = $maxattempts > 0
                ? (string)max(0, $maxattempts - (int)$term['attemptsused'])
                : "\u{221E}";

            $rows[] = [
                'termid'       => (int)$term['wordid'],
                'phrase'       => s($term['clue']),
                'resolved'     => $term['resolved'],
                'exhausted'    => $term['exhausted'],
                'attemptsused' => (int)$term['attemptsused'],
                'exhaustedlabel' => $term['exhausted']
                    ? get_string('termexhaustedlabel', 'mod_playercross', (int)$term['attemptsused'])
                    : '',
                'revealword'   => $reveal ? s(core_text::strtoupper($term['originalword'])) : '',
                'tiles'        => self::build_word_tiles(
                    $term['word'],
                    $term['originalword'],
                    $term['slots'],
                    $state['revealedslots'],
                    $reveal
                ),
                'canguess'     => $canguess,
                'showtermattemptsremaining' => $canguess,
                'termattemptsremainingvalue' => $canguess ? $attemptsremainingvalue : '',
                'termattemptsremaininglabel' => $canguess
                    ? get_string('attemptsremaining', 'mod_playercross', $attemptsremainingvalue)
                    : '',
            ];
        }

        return $rows;
    }

    /**
     * Round-wide set of letters whose slot has already been revealed. Every letter here
     * is already visible somewhere on screen — a term's own tile, the phrase's tile, or
     * a fully solved term/phrase's plain text — since puzzle_builder assigns one slot
     * per distinct letter across the whole round (SCOPE.md §20.2 v1.7), not per
     * physical position, so "this letter is known" is a single round-wide fact rather
     * than something that could be true for one target and not another.
     *
     * Computed here, from revealedslots, rather than by rescanning rendered tiles
     * client-side: a fully solved term collapses its own tile grid into plain text
     * (round_play.mustache's resolved branch), leaving no tiles to scan for it, so the
     * authoritative source has to be the state itself.
     *
     * @param array $state Session state.
     * @return string[] Unique uppercase letters, unordered.
     */
    private static function build_revealed_letters(array $state): array {
        $slottoletter = [];

        $themechars = [];
        foreach ($state['themewords'] as $word) {
            $themechars = array_merge($themechars, word_normalizer::chars($word));
        }
        foreach ($themechars as $position => $char) {
            $slottoletter[$state['themeslots'][$position]] = $char;
        }

        foreach ($state['terms'] as $term) {
            foreach (word_normalizer::chars($term['word']) as $position => $char) {
                $slottoletter[$term['slots'][$position]] = $char;
            }
        }

        $letters = [];
        foreach ($state['revealedslots'] as $slot) {
            if (isset($slottoletter[$slot])) {
                $letters[core_text::strtoupper($slottoletter[$slot])] = true;
            }
        }

        return array_keys($letters);
    }

    /**
     * Returns a formatted countdown string, or empty if no cooldown is active.
     *
     * @param int $cooldownuntil Epoch when the cooldown ends, 0 if inactive.
     * @return string
     */
    public static function build_cooldown_text(int $cooldownuntil): string {
        if ($cooldownuntil <= 0) {
            return '';
        }
        $remaining = $cooldownuntil - time();
        return $remaining > 0 ? format_time($remaining) : '';
    }

    /**
     * Returns the end-of-round flavour message.
     *
     * feedback_finalguessed only fires when it actually tells the player something
     * feedback_won would not: winning via BOTH always requires every term resolved
     * too, so once termsresolved reaches termstotal, "you solved every term" is
     * already true regardless of whether the phrase was also guessed directly — showing
     * feedback_finalguessed there would just repeat, in different words, what an
     * earlier in-round toast (finalguesscorrectneedsterms) already told the player the
     * moment they guessed it. Reserving it for termsresolved < termstotal keeps it to
     * the one case where it is genuinely new information: a win under
     * PLAYERCROSS_WINCONDITION_FINALONLY reached without ever resolving every term.
     *
     * @param array $state Session state.
     * @return string
     */
    public static function build_feedback_message(array $state): string {
        if (empty($state['finished'])) {
            return '';
        }
        if (!empty($state['forfeited'])) {
            return get_string('feedback_forfeited', 'mod_playercross');
        }
        if (!empty($state['timedout'])) {
            return get_string('feedback_timeout', 'mod_playercross');
        }
        if (!empty($state['termsexhausted'])) {
            return get_string('feedback_termsexhausted', 'mod_playercross');
        }
        if (!empty($state['finalguessexhausted'])) {
            return get_string('feedback_finalguessexhausted', 'mod_playercross');
        }
        if (!empty($state['finalguessed']) && (int)$state['termsresolved'] < (int)$state['termstotal']) {
            return get_string('feedback_finalguessed', 'mod_playercross');
        }
        if (!empty($state['won'])) {
            return get_string('feedback_won', 'mod_playercross');
        }
        return get_string('feedback_lost', 'mod_playercross');
    }

    /**
     * Whether the grading method is meaningful to surface to the student: grading must
     * be enabled with a numeric point scale, and more than one round must be possible.
     *
     * @param \stdClass $instance Activity instance.
     * @return bool
     */
    private static function grading_info_relevant(\stdClass $instance): bool {
        return (float)$instance->grade > 0 && (int)$instance->max_rounds !== 1;
    }

    /**
     * Resolves the localized name of the instance's configured grading method.
     *
     * @param \stdClass $instance Activity instance.
     * @return string
     */
    public static function grademethod_name(\stdClass $instance): string {
        global $CFG;
        require_once($CFG->dirroot . '/mod/playercross/lib.php');

        $options = playercross_get_grademethod_options();
        return $options[(int)$instance->grademethod] ?? $options[PLAYERCROSS_GRADE_HIGHEST];
    }

    /**
     * Builds the grading-method explanation shown in the lobby before a round starts.
     *
     * @param \stdClass $instance Activity instance.
     * @return array
     */
    public static function build_grading_method_info(\stdClass $instance): array {
        if (!self::grading_info_relevant($instance)) {
            return ['showgradingmethodinfo' => false, 'gradingmethodinfo' => ''];
        }

        return [
            'showgradingmethodinfo' => true,
            'gradingmethodinfo' => get_string(
                'gradingmethodinfo',
                'mod_playercross',
                self::grademethod_name($instance)
            ),
        ];
    }

    /**
     * Resolves the localized name of the instance's configured grade scoring mode.
     *
     * @param \stdClass $instance Activity instance.
     * @return string
     */
    public static function grade_scoring_mode_name(\stdClass $instance): string {
        global $CFG;
        require_once($CFG->dirroot . '/mod/playercross/lib.php');

        $options = playercross_get_scoring_mode_options();
        $mode = (int)($instance->gradescoringmode ?? PLAYERCROSS_SCORING_BINARY);
        return $options[$mode] ?? $options[PLAYERCROSS_SCORING_BINARY];
    }

    /**
     * Resolves the localized name of the instance's configured ranking scoring mode.
     *
     * @param \stdClass $instance Activity instance.
     * @return string
     */
    public static function ranking_scoring_mode_name(\stdClass $instance): string {
        global $CFG;
        require_once($CFG->dirroot . '/mod/playercross/lib.php');

        $options = playercross_get_scoring_mode_options();
        $mode = (int)($instance->rankingscoringmode ?? PLAYERCROSS_SCORING_BINARY);
        return $options[$mode] ?? $options[PLAYERCROSS_SCORING_BINARY];
    }

    /**
     * Builds the "ranking points always use a base of 100, and here is how Binary/
     * Linear affect that" explanation shown on the standalone ranking page — the
     * ranking's own base is fixed and independent of the grade, so this is meaningful
     * regardless of whether the activity is graded at all.
     *
     * @param \stdClass $instance Activity instance.
     * @return string
     */
    public static function ranking_scoring_explanation(\stdClass $instance): string {
        global $CFG;
        require_once($CFG->dirroot . '/mod/playercross/lib.php');

        $mode = (int)($instance->rankingscoringmode ?? PLAYERCROSS_SCORING_BINARY);
        $detailkey = $mode === PLAYERCROSS_SCORING_LINEAR
            ? 'ranking_scoringexplanation_linear'
            : 'ranking_scoringexplanation_binary';

        return get_string('ranking_scoringexplanation', 'mod_playercross', get_string($detailkey, 'mod_playercross'));
    }

    /**
     * Builds the "worth up to N points — scoring mode" summary shown in the lobby
     * before a round starts. Unlike build_grading_method_info(), this is not gated on
     * more than one round being possible: the point value and scoring mode are
     * meaningful even when the activity only ever allows a single round.
     *
     * @param \stdClass $instance Activity instance.
     * @return array
     */
    public static function build_grade_summary_info(\stdClass $instance): array {
        if ((float)$instance->grade <= 0) {
            return ['showgradesummary' => false, 'gradesummary' => ''];
        }

        return [
            'showgradesummary' => true,
            'gradesummary' => get_string('lobby_gradesummary', 'mod_playercross', (object)[
                'points' => format_float((float)$instance->grade, 2),
                'scoringmode' => self::grade_scoring_mode_name($instance),
            ]),
        ];
    }

    /**
     * Builds the inline ranking summary shown after a round finishes — the same
     * top-N-plus-outsider shape ranking.php renders on its own dedicated page, reused
     * here so the round-result screen does not need its own copy of that query or its
     * pagination/anonymisation rules.
     *
     * @param \stdClass $instance Activity instance.
     * @param \stdClass $cm Course module record.
     * @param int $userid Current user id.
     * @return array
     */
    public static function build_ranking_summary_context(\stdClass $instance, \stdClass $cm, int $userid): array {
        $blank = self::blank_ranking_summary();

        if (empty($instance->show_ranking)) {
            return $blank;
        }

        $ranking = ranking_service::get_ranking($instance, $cm, $userid);

        return [
            'showranking'          => true,
            'rankingtitle'         => get_string('ranking_title', 'mod_playercross'),
            'rankingpositionlabel' => get_string('ranking_position', 'mod_playercross'),
            'rankingplayerlabel'   => get_string('ranking_player', 'mod_playercross'),
            'rankingpointslabel'   => get_string('ranking_points', 'mod_playercross'),
            'rankingrows'          => $ranking['rows'],
            'rankinghasoutsider'   => $ranking['hasoutsider'],
            'rankingoutsiderrow'   => $ranking['outsiderrow'] ?? $blank['rankingoutsiderrow'],
            'rankingempty'         => $ranking['isempty'],
            'rankingemptylabel'    => get_string('ranking_empty', 'mod_playercross'),
        ];
    }

    /**
     * Structurally blank inline-ranking shape — matches every key
     * build_ranking_summary_context() ever populates, for callers that need the
     * ranking fields present (the external API schema requires every declared key)
     * without actually having a finished round to rank yet.
     *
     * @return array
     */
    private static function blank_ranking_summary(): array {
        return [
            'showranking'          => false,
            'rankingtitle'         => '',
            'rankingpositionlabel' => '',
            'rankingplayerlabel'   => '',
            'rankingpointslabel'   => '',
            'rankingrows'          => [],
            'rankinghasoutsider'   => false,
            'rankingoutsiderrow'   => ['position' => 0, 'fullname' => '', 'totalscore' => '', 'iscurrentuser' => false],
            'rankingempty'         => true,
            'rankingemptylabel'    => '',
        ];
    }

    /**
     * Builds the "you received X× item" text shown after a won round, when the
     * activity has a win-reward item configured. Blank when there is nothing to
     * announce — and always blank for the guest account, which finish_round() never
     * actually grants anything to.
     *
     * @param \stdClass $instance Activity instance record.
     * @param array $state Session state.
     * @return string
     */
    private static function build_hud_reward_label(\stdClass $instance, array $state): string {
        $rewarditem = (int)($instance->hud_win_reward_item ?? 0);
        if ($rewarditem <= 0 || empty($state['won']) || isguestuser()) {
            return '';
        }

        $itemname = hud_service::get_item_name_plain(hud_service::resolve_block_instance_id($instance), $rewarditem);
        if ($itemname === '') {
            return '';
        }

        return get_string('hud_rewardedlabel', 'mod_playercross', (object)[
            'qty'  => max(1, (int)($instance->hud_win_reward_qty ?? 1)),
            'item' => $itemname,
        ]);
    }

    /**
     * Builds the "X of Y× item" balance/cost text for a PlayerHUD-gated action, and
     * whether the user currently has enough to afford it.
     *
     * @param int $blockinstanceid Block instance ID the item must belong to.
     * @param int $itemid PlayerHUD item id, 0 disables the check.
     * @param int $requiredqty Quantity required by the activity's configuration.
     * @param int $userid Current user id.
     * @return array {applies: bool, label: string, canafford: bool}
     */
    private static function build_hud_cost_info(int $blockinstanceid, int $itemid, int $requiredqty, int $userid): array {
        $blank = ['applies' => false, 'label' => '', 'canafford' => true];

        if ($itemid <= 0) {
            return $blank;
        }

        $itemname = hud_service::get_item_name_plain($blockinstanceid, $itemid);
        if ($itemname === '') {
            return $blank;
        }

        $requiredqty = max(1, $requiredqty);
        $availableqty = hud_service::get_available_quantity($blockinstanceid, $userid, $itemid);

        $label = get_string('hud_balancecost', 'mod_playercross', (object)[
            'available' => $availableqty,
            'required'  => $requiredqty,
            'item'      => $itemname,
        ]);

        return [
            'applies' => true,
            'label' => $label,
            'canafford' => ($availableqty >= $requiredqty),
        ];
    }

    /**
     * Builds the "rounds played" counter text (e.g. "3 / 10" or "3 / ∞").
     *
     * @param \stdClass $instance Activity instance record.
     * @param int $userid Current user id.
     * @return string
     */
    private static function build_rounds_played_label(\stdClass $instance, int $userid): string {
        $maxrounds = (int)$instance->max_rounds;
        $maxlabel = $maxrounds > 0 ? (string)$maxrounds : "\u{221E}";

        return get_string('roundsplayed', 'mod_playercross', (object)[
            'played' => round_service::count_rounds_played($instance, $userid),
            'max'    => $maxlabel,
        ]);
    }

    /**
     * Builds the pre-round lobby context.
     *
     * The guest account never sees a PlayerHUD start cost — round_service::start_round()
     * waives it entirely for guests, so showing one here (and possibly blocking canstart
     * on a balance the guest doesn't have) would misrepresent what actually happens.
     *
     * @param \stdClass $instance Activity instance record.
     * @param array $state Session state.
     * @param int $userid Current user id.
     * @return array
     */
    public static function build_lobby_context(\stdClass $instance, array $state, int $userid): array {
        $hudstartcost = false;
        $hudstartcostlabel = '';
        $canstart = true;
        $roundcostitem = (int)($instance->hud_round_cost_item ?? 0);
        if ($roundcostitem > 0 && !isguestuser()) {
            $info = self::build_hud_cost_info(
                hud_service::resolve_block_instance_id($instance),
                $roundcostitem,
                (int)($instance->hud_round_cost_qty ?? 1),
                $userid
            );
            $hudstartcost = $info['applies'];
            $hudstartcostlabel = $info['label'];
            $canstart = $info['canafford'];
        }

        return [
            'termsthisround' => get_string('termsthisround', 'mod_playercross', (int)$state['termstotal']),
            'timerenabled' => ((int)$instance->timer_seconds > 0),
            'lobbytimerinfo' => (
                (int)$instance->timer_seconds > 0
                    ? get_string('lobby_timerinfo', 'mod_playercross', format_time((int)$instance->timer_seconds))
                    : ''
            ),
            'hudstartcost' => $hudstartcost,
            'hudstartcostlabel' => $hudstartcostlabel,
            'canstart' => $canstart,
            'startlabel' => get_string('startround', 'mod_playercross'),
            'roundsplayedlabel' => self::build_rounds_played_label($instance, $userid),
        ] + self::build_grade_summary_info($instance) + self::build_grading_method_info($instance);
    }

    /**
     * Builds the active-round panel context: theme tiles, term rows, final-guess form
     * data, timer, and whichever result context applies.
     *
     * @param \stdClass $instance Activity instance record.
     * @param \stdClass $cm Course module record.
     * @param array $state Session state.
     * @param int $userid Current user id.
     * @return array
     */
    public static function build_round_panel_context(
        \stdClass $instance,
        \stdClass $cm,
        array $state,
        int $userid
    ): array {
        $roundfinished = !empty($state['finished']);

        $timeleft = 0;
        if (
            !$roundfinished
            && (int)$instance->timer_seconds > 0
            && !empty($state['roundstarted'])
            && !empty($state['starttime'])
        ) {
            $timeleft = max(0, (int)$instance->timer_seconds - (time() - (int)$state['starttime']));
        }

        // The phrase's own tile grid/submit form collapses into plain resolved text the
        // moment it is confirmed correct, exactly like an individual term does once
        // resolved — not only once the whole round finishes, which can happen much
        // later (or not at all) under PLAYERCROSS_WINCONDITION_BOTH with terms still
        // pending. A lost round (forfeit/timeout/termsexhausted) still collapses it too,
        // via the $roundfinished half of the check, even though finalguesscorrect never
        // became true in that case.
        $themesolved = $roundfinished || !empty($state['finalguesscorrect']);
        $canfinalguess = !$themesolved;

        // Same "∞ for no limit" convention already used for the hints-remaining and
        // per-term attempts-remaining badges.
        $maxattemptsfinal = (int)($instance->max_attempts_final_guess ?? 0);
        $finalguessattemptsused = (int)($state['finalguessattemptsused'] ?? 0);
        $finalguessattemptsremainingvalue = $maxattemptsfinal > 0
            ? (string)max(0, $maxattemptsfinal - $finalguessattemptsused)
            : "\u{221E}";
        $finalguessexhausted = !empty($state['finalguessexhausted']);

        return [
            'themetiles' => self::build_phrase_tiles($state, $roundfinished),
            'themelabel' => get_string('themewordlabel', 'mod_playercross'),
            'themeconceptlabel' => get_string('themeconceptlabel', 'mod_playercross'),
            'themeconcept' => s(core_text::strtoupper($state['themeconcept'])),
            'themesolved' => $themesolved,
            'finalguesscorrect' => !empty($state['finalguesscorrect']),
            'themedisplayword' => $themesolved ? s(core_text::strtoupper($state['themeclue'])) : '',
            'terms' => self::build_term_rows($instance, $state, $roundfinished),
            'termsresolved' => (int)$state['termsresolved'],
            'termstotal' => (int)$state['termstotal'],
            'termsprogresslabel' => get_string('termsprogress', 'mod_playercross', (object)[
                'resolved' => (int)$state['termsresolved'],
                'total'    => (int)$state['termstotal'],
            ]),
            'timerenabled' => ((int)$instance->timer_seconds > 0),
            'timerlabel' => get_string('timerlabel', 'mod_playercross'),
            'timeleft' => $timeleft,
            'roundfinished' => $roundfinished,
            'guesslabel' => get_string('guesslabel', 'mod_playercross'),
            'submittermguess' => get_string('submittermguess', 'mod_playercross'),
            'canfinalguess' => $canfinalguess,
            'submitfinalguess' => get_string('submitfinalguess', 'mod_playercross'),
            'showfinalguessattemptsremaining' => $canfinalguess,
            'finalguessattemptsremainingvalue' => $canfinalguess ? $finalguessattemptsremainingvalue : '',
            'finalguessattemptsremaininglabel' => $canfinalguess
                ? get_string('attemptsremaining', 'mod_playercross', $finalguessattemptsremainingvalue)
                : '',
            'finalguessexhausted' => $finalguessexhausted,
            'finalguessexhaustedlabel' => $finalguessexhausted
                ? get_string('termexhaustedlabel', 'mod_playercross', $finalguessattemptsused)
                : '',
            'revealedlettersjson' => json_encode(
                self::build_revealed_letters($state),
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            ),
            'forfeitlabel' => get_string('forfeitbutton', 'mod_playercross'),
            'forfeitconfirm' => get_string('forfeitconfirm', 'mod_playercross'),
            'keyboardlabel' => get_string('keyboard_label', 'mod_playercross'),
            'keyboardbackspacelabel' => get_string('keyboard_backspace', 'mod_playercross'),
        ] + self::build_global_hint_context($instance, $state, $userid, $roundfinished)
          + self::build_round_result_context($instance, $cm, $state, $userid, $roundfinished);
    }

    /**
     * Builds the single, round-wide "reveal a letter" hint action — replaces the old
     * per-term hint reveal (SCOPE.md §20.2 v1.5): since revealing a letter here writes
     * to the same revealedslots set a solved term would, there is nothing left to hint
     * once every slot in the round is already revealed. Not restricted to the mystery
     * phrase's own slots — a letter exclusive to a term is a valid candidate too, so
     * the action stays available even once the whole mystery phrase is revealed, as
     * long as some term still has a hidden letter of its own (SCOPE.md §20.2 v1.8).
     *
     * The guest account never sees a PlayerHUD hint cost, for the same reason
     * build_lobby_context() hides the round-start cost — round_service::reveal_hint()
     * waives it entirely for guests.
     *
     * @param \stdClass $instance Activity instance record.
     * @param array $state Session state.
     * @param int $userid Current user id.
     * @param bool $roundfinished Whether the current round is finished.
     * @return array
     */
    private static function build_global_hint_context(
        \stdClass $instance,
        array $state,
        int $userid,
        bool $roundfinished
    ): array {
        $hiddenslots = array_diff(range(1, (int)$state['slotcount']), $state['revealedslots']);

        $blank = [
            'showglobalhint'      => false,
            'globalhintlabel'     => get_string('hintbuttonlabel', 'mod_playercross'),
            'showhintsremaining'  => false,
            'hintsremainingvalue' => '',
            'hintsremaininglabel' => '',
            'hudhintcost'         => false,
            'hudhintcostlabel'    => '',
            'canaffordhint'       => true,
        ];

        $maxhints = (int)($instance->max_hints_per_round ?? 0);
        $hintsused = (int)($state['hintsused'] ?? 0);
        $hintlimitreached = $maxhints > 0 && $hintsused >= $maxhints;
        $hintsdisabled = empty($instance->hints_enabled);

        if ($roundfinished || empty($hiddenslots) || $hintlimitreached || $hintsdisabled) {
            return $blank;
        }

        $blank['showglobalhint'] = true;

        // Same "∞ for no limit" convention already used for the rounds-played counter
        // (build_rounds_played_label()) — an unlimited round still shows the badge, just
        // with nothing to count down from.
        $hintsremainingvalue = $maxhints > 0 ? (string)($maxhints - $hintsused) : "\u{221E}";
        $blank['showhintsremaining'] = true;
        $blank['hintsremainingvalue'] = $hintsremainingvalue;
        $blank['hintsremaininglabel'] = get_string('hintsremaining', 'mod_playercross', $hintsremainingvalue);

        $hintcostitem = (int)($instance->hud_hint_cost_item ?? 0);
        if ($hintcostitem > 0 && !isguestuser()) {
            $info = self::build_hud_cost_info(
                hud_service::resolve_block_instance_id($instance),
                $hintcostitem,
                (int)($instance->hud_hint_cost_qty ?? 1),
                $userid
            );
            $blank['hudhintcost'] = $info['applies'];
            $blank['hudhintcostlabel'] = $info['label'];
            $blank['canaffordhint'] = $info['canafford'];
        }

        return $blank;
    }

    /**
     * Builds the post-round result context: reveal, cooldown and grade-so-far.
     *
     * When $roundfinished is false, every reveal-related field is structurally blank —
     * this is the security boundary AJAX callers rely on: the mystery phrase is never
     * populated in the returned array until the round has actually finished server-side.
     *
     * The per-term recap shown alongside this (each term's own clue and answer word,
     * templates/round_result.mustache) reuses the 'terms' key build_round_panel_context()
     * already sets from build_term_rows($state, $roundfinished) — with $roundfinished
     * true, every term's revealword is populated there regardless of whether the
     * student actually resolved it, so this method does not need to build its own copy.
     *
     * @param \stdClass $instance Activity instance record.
     * @param \stdClass $cm Course module record.
     * @param array $state Session state.
     * @param int $userid Current user id.
     * @param bool $roundfinished Whether the current round is finished.
     * @return array
     */
    public static function build_round_result_context(
        \stdClass $instance,
        \stdClass $cm,
        array $state,
        int $userid,
        bool $roundfinished
    ): array {
        $blank = [
            'feedbackmessage'     => '',
            'revealthemeword'     => '',
            'revealthemewordlabel' => get_string('revealthemewordlabel', 'mod_playercross'),
            'resulttermslabel'    => get_string('resulttermslabel', 'mod_playercross'),
            'showscoreachieved'   => false,
            'scoreachieved'       => '',
            'scoreachievedlabel'  => get_string('scoreachievedlabel', 'mod_playercross'),
            'cooldownremaining'   => 0,
            'cooldowntext'        => '',
            'cooldowncountdownlabel' => get_string('cooldowncountdownlabel', 'mod_playercross'),
            'cooldownactive'      => false,
            'newroundlabel'       => get_string('newroundlabel', 'mod_playercross'),
            'roundsplayedlabel'   => '',
            'huditemrewardedlabel' => '',
        ] + self::blank_ranking_summary();

        if (!$roundfinished) {
            return $blank;
        }

        $cooldownuntil = round_service::compute_cooldown_until($instance, $userid);
        $restricted = round_service::get_round_restriction_notice($instance, $userid) !== null;

        return [
            'feedbackmessage'      => self::build_feedback_message($state),
            'revealthemeword'      => s(core_text::strtoupper($state['themeclue'])),
            'revealthemewordlabel' => $blank['revealthemewordlabel'],
            'resulttermslabel'     => $blank['resulttermslabel'],
            'showscoreachieved'    => (float)$instance->grade > 0,
            'scoreachieved'        => format_float((float)($state['score'] ?? 0.0), 2),
            'scoreachievedlabel'   => $blank['scoreachievedlabel'],
            'cooldownremaining'    => max(0, $cooldownuntil - time()),
            'cooldowntext'         => self::build_cooldown_text($cooldownuntil),
            'cooldowncountdownlabel' => $blank['cooldowncountdownlabel'],
            'cooldownactive'       => $restricted,
            'newroundlabel'        => $blank['newroundlabel'],
            'roundsplayedlabel'    => self::build_rounds_played_label($instance, $userid),
            'huditemrewardedlabel' => self::build_hud_reward_label($instance, $state),
        ] + self::build_ranking_summary_context($instance, $cm, $userid);
    }
}
