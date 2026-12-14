# Changelog — mod_playercross

All notable changes to this plugin are documented here.
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

---

## [v1.2.0] — 2026-12-14

### Added
- The AI word generator tells teachers that what they type is sent to an AI provider, and asks them
  not to include personal data of students. The field points to the notice, so screen readers read
  it with it.

## [v1.1.0] — 2026-12-09

### Changed
- A student's name and points no longer reach classmates in the ranking before the student knows.
  Until they are told, classmates see them as "Anonymous student", in the same place and with the
  same points. The first time the student opens the game after entering the ranking, a notice says
  what classmates see and offers to stay anonymous; the ranking page lets them change it later. The
  choice is shared by every PlayerCross activity of the site. Students already in the ranking are
  told on their next visit. The help of "Show ranking" explains this to the teacher.
- Generating words with AI now shows the site's AI usage policy before the first request, as
  Moodle's own AI features do, and the server refuses a request from a user who has not accepted it.

### Fixed
- Where a course or activity turns off "Allow AI tools for this course" (Moodle 5.1 and later), the
  AI tools are no longer offered and the server refuses AI requests, whatever AI source the site
  uses, the AI Hub included. Before, only Moodle's AI providers followed the setting.
- A delete confirmation that cannot open now shows the error instead of doing nothing.

## [v1.0.9] — 2026-11-12

### Fixed
- The course page and the activity page no longer fail with a "missing completion conditions"
  error when "Receive a passing grade" is ticked together with the activity's own completion
  rule (rounds).
- Saving Moodle's "Default activity completion" page no longer erases the rounds rule from
  the defaults of every new activity.
- A term or clue that the AI answers with a list or an object instead of text is no longer saved
  as the word "Array": a term left empty is dropped as before, and a clue falls back to the
  definition field.

### Changed
- The activity icon is a new joystick drawing, in the plugin's own colours.

## [v1.0.8] — 2026-10-15

### Fixed
- The name of a PlayerHUD item no longer shows entities such as `&amp;` in the lobby cost
  and in the "you received" text: an item called "Tom & Jerry" is now shown as typed.
- The course and word-list columns each had a second index identical to the one Moodle already
  creates for the foreign key, so the database held two identical indexes on each. The upgrade
  removes the duplicate and leaves exactly one index on each column.

## [v1.0.7] — 2026-10-02

### Fixed
- Changing the "Maximum rounds per student" while "Average over all required rounds" is the
  grading method now recalculates every student's grade right away. Previously the grades
  already in the gradebook kept the old number of rounds as their divisor until each student
  played another round.
- Grades sent to the gradebook now carry their submission date: the time the student finished
  the round that produced the grade (for the average methods, the latest round). Moodle's
  reports, and plugins that read the gradebook such as late-penalty tools, no longer mistake a
  later recalculation for a new submission.

## [v1.0.6] — 2026-09-25

### Confirmed
- Tested and confirmed compatible with Moodle 5.3.

## [v1.0.5] — 2026-09-08

### Fixed
- A page load requested the activity's own stylesheet manually, on top of the copy Moodle
  already loads automatically for every plugin — a harmless but unnecessary duplicate request,
  flagged by a Moodle Plugin Directory review.
- Round state (the mystery phrase, clues, revealed letters, timer) moved from the raw session
  object to Moodle's Cache API in session mode, the platform's recommended approach for this
  kind of per-student data — no change in behaviour for players.

---

## [v1.0.4] — 2026-08-31

### Fixed
- Uninstalling the activity left every `mod_playercross_*` entry behind in the site's user
  preferences table (including the site-wide "seen intro" flag) instead of removing them,
  because the pre-uninstall cleanup hook was defined under a function name core never calls.

---

## [v1.0.3] — 2026-08-28

### Fixed
- A pass grade set on the activity was accepted by the form but never actually applied to the
  gradebook item, because core's grade update function silently drops that field. Grades below
  the configured pass mark could show as passed everywhere the gradebook reports pass/fail
  status.

---

## [v1.0.2] — 2026-08-22

### Fixed
- Item spends to start a round or reveal a clue's hint were recorded in PlayerHUD's ledger
  without attribution to PlayerCross, showing up in a student's history and reports as a
  generic transaction instead of tied to the activity.
- The PlayerHUD integration could throw a fatal error on a site running `block_playerhud` older
  than v1.7.1, instead of falling back to no integration as intended. The plugin's own settings
  page now also tells an outdated PlayerHUD apart from a missing one, pointing the admin at the
  real fix (upgrade the block) instead of a misleading "not installed" message.

---

## [v1.0.1] — 2026-08-22

### Fixed
- Restored `db/upgrade.php`, with no upgrade steps yet — the Moodle Plugins directory
  submission validator requires this file to exist in the plugin archive even when there
  is no migration to run.

---

## [v1.0.0] — 2026-08-22

### Added
- Initial stable release: a deduction crossword-style vocabulary activity for Moodle. Each
  round draws a mystery phrase (a course concept's own hint) and a set of clues (other
  concepts whose words share letters with it); solving a clue reveals its shared letters
  everywhere they occur, by letter identity rather than spatial position. Students can also
  risk a direct mystery-phrase guess at any point, earning a bonus proportional to how many
  clues were still unresolved.
- A configurable win condition: resolving every clue and guessing the mystery phrase, or the
  mystery-phrase guess alone (clues remain optional but still help by revealing letters). A
  clue that runs out of attempts under the "both required" condition ends the round
  immediately as a loss instead of leaving the student stuck.
- Word sources: manual entry, automatic import from the course Glossary (with per-activity
  stopword filtering), and AI-assisted generation via `local_aihub` (BYOK) or Moodle's
  `core_ai` subsystem, respecting the per-course "Enable AI tools" toggle. Inactive pool words
  are flagged automatically for whoever manages the activity.
- A toggleable per-clue hint system: hint reveal can be turned off entirely for the activity,
  capped to a fixed number of reveals per round (default 3), or left unlimited — optionally at
  a PlayerHUD item cost. Revealing enough hints to uncover every letter wins the round on its
  own.
- Configurable round rules: independent length ranges for the mystery phrase and the clue
  words, 3–10 clues per round, an optional attempts-per-clue cap, round limit (1–10 or
  unlimited) with a configurable cooldown between rounds, word mode (random or a shared
  sequence for the whole class), and accent-insensitive matching with true-spelling reveal —
  including a long-press accent picker on the on-screen keyboard's vowel keys.
- Optional integration with `block_playerhud`: an item can be required to start a round or to
  reveal a clue's hint, and an item can be granted for each round won, with an anti-farming
  rule that withholds the bonus XP on activities configured for unlimited rounds.
- Per-clue scoring (full credit on the first two attempts, then scaled down) plus an optional
  bonus for guessing the mystery phrase directly, combined with four grading methods (highest,
  average, first attempt, last attempt), fully integrated with the Moodle gradebook.
- Top-5 ranking leaderboard (respecting separate groups) and per-student attempt history, with
  a paginated report for whoever manages the activity.
- Custom activity completion rule (minimum completed rounds).
- First-visit onboarding: the how-to-play modal opens automatically once, site-wide, the very
  first time a student encounters the activity, and is always reachable again from the
  toolbar.
- Accessibility: WCAG AA contrast on every puzzle tile, non-colour state indicators,
  `aria-label`s on every input, and per-letter-box focus behaviour mirroring a
  verification-code input.
- Backup and restore (moodle2), full Privacy API compliance, and Portuguese (pt_br)
  translation alongside English.

---
