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
 * Ranking query service for mod_playercross.
 *
 * @package    mod_playercross
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_playercross\local;

use context_course;

/**
 * Builds the accumulated ranking for a PlayerCross activity.
 */
class ranking_service {
    /** @var int Maximum rows returned in the top list. */
    const TOP_N = 5;

    /**
     * Returns the accumulated ranking for an activity.
     *
     * One row per student: SUM(rankingpoints) DESC, AVG(attempts_used) ASC, AVG(time_used) ASC.
     * rankingpoints is independent from score — its own scoring mode (rankingscoringmode)
     * and an uncapped early-guess bonus (see gameplay_service) can make it diverge from
     * the grade. Respects SEPARATEGROUPS: filters to members of the current user's group. Excludes anyone
     * who can manage the activity (editingteacher, manager) even if they have attempts of their
     * own — a teacher previewing the activity should not pollute the student-facing ranking.
     * Returns up to TOP_N rows plus the current user's row when outside the top. A student is named to the others
     * only once they were told about the ranking and kept their name (see ranking_preferences).
     *
     * Filters out any still-open reservation (timefinished = 0): a round in progress or
     * abandoned without finishing has no real outcome yet and must not drag the average
     * or total towards a rankingpoints of 0 the student never actually earned.
     *
     * @param \stdClass $instance Activity instance record.
     * @param \stdClass $cm Course module record.
     * @param int $userid Current user id.
     * @return array {rows, outsiderrow, hasoutsider, isempty}
     */
    public static function get_ranking(\stdClass $instance, \stdClass $cm, int $userid): array {
        global $DB;

        $useridfilter = self::resolve_user_filter($cm, $userid);

        $params = ['instanceid' => (int)$instance->id];
        $userwhere = '';
        if ($useridfilter !== null) {
            [$insql, $inparams] = $DB->get_in_or_equal($useridfilter, SQL_PARAMS_NAMED, 'uid');
            $userwhere = "AND pa.userid $insql";
            $params = array_merge($params, $inparams);
        }

        $context = \context_module::instance($cm->id);
        $managers = get_users_by_capability($context, 'mod/playercross:addinstance', 'u.id');
        if (!empty($managers)) {
            [$notinsql, $notinparams] = $DB->get_in_or_equal(array_keys($managers), SQL_PARAMS_NAMED, 'mgr', false);
            $userwhere .= " AND pa.userid $notinsql";
            $params = array_merge($params, $notinparams);
        }

        // Confine sql_fullname() to ORDER BY (a tiebreak-free secondary sort has no
        // visible effect either way here) — the displayed value is built afterwards
        // with fullname(), which is the only API that honours fullnamedisplay/
        // alternativefullnameformat and the moodle/site:viewfullnames capability.
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false);
        $sortfullname = $DB->sql_fullname('u.firstname', 'u.lastname');
        $sql = "SELECT u.id,
                       {$namefields->selects},
                       SUM(pa.rankingpoints) AS totalscore,
                       AVG(pa.attempts_used) AS avgattempts,
                       AVG(pa.time_used) AS avgtime
                  FROM {playercross_attempts} pa
                  JOIN {user} u ON u.id = pa.userid
                 WHERE pa.playercrossid = :instanceid
                       AND pa.timefinished > 0
                       $userwhere
              GROUP BY u.id, {$namefields->selects}
              ORDER BY SUM(pa.rankingpoints) DESC, AVG(pa.attempts_used) ASC, AVG(pa.time_used) ASC,
                       $sortfullname ASC";

        $records = $DB->get_records_sql($sql, $params);

        // Only the top rows and the viewer's own are shown, so only their students' choice about the name is read.
        $shown = [];
        $position = 1;
        foreach ($records as $record) {
            if ($position <= self::TOP_N || (int)$record->id === $userid) {
                $shown[$position] = $record;
            }
            $position++;
        }
        $named = ranking_preferences::named_among(
            array_map(static fn(\stdClass $record): int => (int)$record->id, array_values($shown))
        );

        $canviewfullnames = has_capability('moodle/site:viewfullnames', $context);
        $rows = [];
        $outsiderrow = null;

        foreach ($shown as $position => $record) {
            $iscurrent = ((int)$record->id === $userid);
            // A student who has not chosen to show their name is anonymous to the others, and still reads their own.
            $hidden = !$iscurrent && !isset($named[(int)$record->id]);
            $row = [
                'position'      => $position,
                'fullname'      => $hidden
                    ? get_string('ranking_anonymous', 'mod_playercross')
                    : fullname($record, $canviewfullnames),
                'totalscore'    => format_float((float)$record->totalscore, 2),
                'iscurrentuser' => $iscurrent,
            ];

            if ($position <= self::TOP_N) {
                $rows[] = $row;
            } else {
                $outsiderrow = $row;
            }
        }

        return [
            'rows'        => $rows,
            'outsiderrow' => $outsiderrow,
            'hasoutsider' => ($outsiderrow !== null),
            'isempty'     => empty($records),
        ];
    }

    /**
     * Whether a user is in the activity's ranking: they finished at least one round and are not one of the staff the
     * ranking leaves out (see get_ranking()).
     *
     * @param \stdClass $instance Activity instance record.
     * @param \context_module $context Module context.
     * @param int $userid User id.
     * @return bool
     */
    public static function is_ranked(\stdClass $instance, \context_module $context, int $userid): bool {
        global $DB;

        if (has_capability('mod/playercross:addinstance', $context, $userid)) {
            return false;
        }

        return $DB->record_exists_select(
            'playercross_attempts',
            'playercrossid = :instanceid AND userid = :userid AND timefinished > 0',
            ['instanceid' => (int)$instance->id, 'userid' => $userid]
        );
    }

    /**
     * Resolves the user id filter based on groupmode.
     *
     * Returns null when no filter is needed (all course users visible).
     * Returns an array of user ids when SEPARATEGROUPS is active and the viewer lacks
     * moodle/site:accessallgroups — a teacher or manager in no group reads the whole ranking.
     *
     * Bulk-loads every group's membership in a single query via
     * groups_get_members_ids_sql() instead of calling groups_get_members() once per
     * group — that helper applies the exact same per-group visibility rule
     * (\core_group\visibility::can_view_all_groups()) that groups_get_members() does,
     * just combined into one query instead of N.
     *
     * @param \stdClass $cm Course module record.
     * @param int $userid Current user id.
     * @return int[]|null
     */
    private static function resolve_user_filter(\stdClass $cm, int $userid): ?array {
        global $DB;

        $groupmode = groups_get_activity_groupmode($cm);
        $context = \context_module::instance($cm->id);
        if ($groupmode != SEPARATEGROUPS || has_capability('moodle/site:accessallgroups', $context, $userid)) {
            return null;
        }

        $groups = groups_get_all_groups($cm->course, $userid, $cm->groupingid);
        if (empty($groups)) {
            return [$userid];
        }

        [$sql, $params] = groups_get_members_ids_sql(
            array_keys($groups),
            context_course::instance($cm->course)
        );
        return array_map('intval', $DB->get_fieldset_sql($sql, $params));
    }
}
