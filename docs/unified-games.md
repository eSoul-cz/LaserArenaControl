# Moving a screen to the unified game tables

The application is switching from the per-system game tables (`evo5_*`, `evo6_*`) to the unified tables of
`lsr/lg-domain`. One switch chooses for the whole application: `LAC_UNIFIED_GAMES`, off by default. With it on, the
games must have been moved and verified by `games:cutover` (a database without legacy games needs nothing): otherwise
pages, the API, the import and the commands that write games refuse. `games:way-back` prepares the return to the old
version. The old code and the switch go away once every screen and writer has moved.

## 1. Switch

Inject `App\Game\Application\UnifiedGamesSwitch` and part the two paths once, at the entry of the action, screen or job.
Do not read the variable or the parameter anywhere else. With the switch off, the queries, classes used and output stay
exactly as they were.

## 2. Service

Read through `src/Game/Application/Query/` (inject the interface):

| Interface | For |
|---|---|
| `GameReader` | Whole games (`StoredGame`: the domain `Game` and the legacy mode number), one or a filtered page of them |
| `GameIndex` | Rows of a list, counts, games per day |
| `GameStatistics` | Totals, best players, places among a day's players, music counts |
| `RegressionData` | The samples the regression models are fitted on |

`GameFilter` says which games. A call costs a fixed number of queries, however many games it returns. Only
`GameIndex::countsPerDay()` is cached; a screen caches what it renders, with the tags the writers clean
(`games`, `games/<code>`, `games/<day>`, `games/<month>`). A writer of games cleans `GameIndex::CACHE_TAGS` and stores
the game's mode number in `game_legacy_modes` (`DibiModeNumbers::store()`).

A screen whose templates read the legacy game models gets the same games from `App\Game\Application\View\GameViews`:
a `GameView` has the member names of the legacy models (`$game->players`, `$player->favouriteTarget`,
`$game->mode->getWin($game)`, `$game::SYSTEM`), so one template shows either. A template that asks for a class
(`instanceof`) names the view beside the model. Missing a member? Add it to the view, with its value compared to the
legacy model in `tests/Integration/GameViewsTest.php`.

Missing something? Add it to one of these interfaces, with a test against the legacy values in
`tests/Integration/GameQueriesTest.php`.

### Legacy JSON and LaserLiga

Where the old format is still read (LaserLiga's v1 API, LAC's own API), build it with
`App\Game\Application\LegacyFormat\LegacyGameData`: `of()`/`ofAll()` give what `Game::jsonSerialize()` of a game loaded
from the database gave, byte for byte after the application's serializer, including its faults. Send stored games to
LaserLiga with `App\Services\LaserLiga\StoredGameSender`: `send()` marks what LaserLiga accepted, `resend()` takes the
mark back and sends or queues the game again, `sendImported()` sends right after an import. A writer of games calls
`LaserLigaOutbox::enqueueGame()` in its transaction.

#### Right after an import and later

The old code sends a game in two forms, and both are kept until LaserLiga has its new interface: what it sends right
after an import (the parser's objects) and what it sends later (the game loaded from the database: outbox, sync job,
sync button). Everything that tells them apart is in `LegacyFormat\SentAtImport` and `LegacyGameData::ofImported()`.

| Field | Right after an import | Later |
|---|---|---|
| players with one name in one team | one entry per vest | one entry without name, team, shots, hits or accuracy, with their hits counted onto each other's vests |
| an account LaserLiga names for a vest | given to that vest | given to every vest of the entry |
| `mode` of a game without a stored mode id | found by the game's type | looked up among team modes, also for a solo game |
| `playEnd`, `realEnd` | times from the result file | `null` |
| `players[].teamNum` | sent | not sent |
| `players[].relativeHits`, `relativeDeaths` | as computed | rounded to 4 decimals |
| `teams[].playerCount`, `players[].team.playerCount` | counted as the parser made the team | counted from the stored players |
| place of the `playerCount` key | after `group` | after `id` |

What differs from the old code, on both ways, comes from what the unified tables hold: the import stores its own skill
(`skill`, `avgSkill`), and later also its own relative values; a game loaded from the database also differs in the
average skill of a group whose second copies the migration left out, in `livesRest` (0 before April 2025) and in the
order of the players of a few re-imported games. A result file read again sends every vest right after the import, where
the old code sent one entry for players of one name. A game without an import time is neither sent nor marked (the old
code marked it without sending it).

## 3. Golden test

`composer test:db` renders the recorded pages (`tests/Golden/pages/`, group `golden`) twice: as before, and with the
switch on, on the same games migrated without recalculation and with the legacy games deleted
(`tests/Support/Pages/UnifiedPageRun.php`). A page that shows a game cannot take it from the legacy tables then. A page
that asks about no game (a day without games, an empty state) can pass while it still reads them, so check the queries
(`PageProbe::$queries`) of a page you move for `evo5_` and `evo6_`.

- Every page that cannot pass yet is listed in `tests/Support/Pages/UnmovedPages.php`. Remove the lines of the pages you
  move. The second run fails when a listed page passes.
- A new recorded page goes through `PageGolden::page()` in a test of group `golden`. Record it with
  `UPDATE_PAGE_GOLDEN=1`, which records from the legacy tables only.
- A request that only prepares the test's data passes `prepare: true` to `PageProbe::get()`.
- The migration makes a game that nobody played in a team a solo game, so such a page may differ from its recording.
  Get the difference approved before recording one for the second run.

## 4. Query count

Assert the number of queries of the moved page in its golden test, or in a query-count test of group `golden`: the
second run must not cost more than the first. Where the two differ, say both (`PageGolden::unified() ? … : …`).

The tests run without the application's cache. For a page that polls, such as a gate screen, compare the polls:
`PageProbe::get(..., warm: true)` gives the request the application's cache and counts the second one.

## Example

The calendar of the staff's game list: `App\Http\Controllers\GamesList::show()` (switch and `GameIndex`) and
`GameListsTest::the_calendar_of_the_staff_list_counts_the_finished_games_of_every_day` (golden file and query count in
both runs).

## The import

With the switch on, result files are stored by `App\Game\Application\UnifiedImport`, from `ResultFileImporter`.

- A file written again finds its game by the start (also `timing.before` later), and one import at a time looks and
  writes (a lock of the database connection): nothing in the schema refuses a second game with the same start.
- The stored game keeps its ids and code, the mode and group (`StaffChoices`, the one place of that rule), and the
  players, teams and hits the file no longer has, as the legacy tables keep them. The file renews the results; where the
  mode was changed by hand, the scores are counted by that mode.
- There is no rule about games that look solo: a team game stays one until the staff changes it.
- What a save of a legacy game writes beside it (table link, tournament match, LaserLiga outbox) is written by the same
  game data extensions, in the same transaction.

## Game API with the switch on

`GET /api/games` and `GET /api/games/{code}` answer with the same keys as before. A game is identified by its `code`,
which the migration keeps. `id_game` (rows), `id` (whole game) and the ids of its players and teams, also in
`hitPlayers`, are ids of the unified tables: they differ from the legacy ids and are unique across the systems, and
`orderBy=id_game` sorts by them. `POST /gate/set/{system}` and `POST /gate/loaded/{system}` take the same id.

No consumer outside this application was found to read them: the new game page reads the list by code, the console's
scripts and the agent read no games, the venue backend that sends prepared games only writes, and LaserLiga gets games
pushed. A consumer that stored a legacy id finds the new one in `game_legacy_ids`.

## Changes of a finished game by hand

With the switch on, every change of a stored game is one command (`src/CQRS`): mode, scores, skill and group of a
game, bonus points, reset and pairing of a tournament match. `App\Game\Application\Edit\StoredGameEdits` writes the
game, its mode number, tournament match, unsent mark and outbox row in one transaction, under the same lock as the
import (`GameWriteLock`), and then drops the caches (of the tournament too) and printed results. A change of a match
reads the match inside the lock. A refused change (`EditRefused`) writes nothing and answers why. Only the send to
LaserLiga without the outbox waits for the jobs queue.

Each change counts `meta.legacy.revision` up; a send marks a game as sent only while it has the revision it read.
An account LaserLiga gives a player is written under the same lock.

### Scores

One calculation, `App\Game\Domain\Scoring` (`Scoresheet`, `MatchOutcomes`), says what a score consists of and when
places follow from it; every change and a file imported again use it (`tests/Unit/Game/Scoring`).

- A player's score is the console's. A mode changes it only by the kind of game (team or solo) and by the survival bonus
  (`GameScores`). A change of kind adds the difference of what hits and deaths are worth; where the kind the game has
  cannot be counted (a migrated game does not know what a death by a team mate costs), the scores are counted from the
  data of the game.
- A team scores the sum of its players and whatever the console gave it besides (a row of a player may be missing, or
  left from an earlier import of the file): a change of mode keeps that difference on top of the new sum, a
  recalculation leaves it, and the answer names it. The one difference explained is the survival bonus older versions
  gave the players and not their team: such a team gets it. A change of the kind of game counts the teams from their
  players; the way back restores them.
- Bonus points of a tournament come on top of a team's score; together they are its total.
- Places of players and teams follow where a score (total) changed; elsewhere the ones the game has stay, as the console
  may rank by more than the score. Places typed by the staff win over both.
- A mode an arena made itself belongs to the base mode `LAC_MODE_MAPPING` gives its number. One of a survival base mode
  awards the bonus at the import and when the staff gives a game that mode; an older game imported again gets it too
  (decided 27 December).
- `games:migrate` and `games:cutover` do not add that bonus: they copy scores, bonuses and team scores as the old tables
  hold them, and the old application gives a mode an arena made itself none. Such a migrated game keeps its scores. It
  gets the bonus when its result file is imported again, or when the staff moves a game of another mode to a survival
  one. A game already of that mode gets nothing by hand: choosing its mode again changes nothing, and a change to another
  mode and back gives the game as it was.
- A game becomes a team game only when it has or remembers two teams with players.
- A recalculation changes no player's score: where the data of a game do not give the score it has, or lack a value, it
  says so instead.

### The game as it was

The first change of the mode keeps the game as it was in `meta.legacy.staff` (`OriginalState`): mode number and
catalogue code, kind, each player's score, survival bonus, place and team (by id, the colour as fallback) and each
team's score and place. Every later change of the mode is counted from that, and giving the game the mode it had
restores it exactly, whatever the changes between, also where the mode's row no longer names the game's system; bonus
points and typed places added since stay. A recalculation that repairs team scores repairs the remembered ones too.
Naming the mode of a game without a number (`games:game-modes`) keeps the catalogue code it has.

### A tournament match

- The points of a match are one rule (`MatchOutcomes`), at the import, on pairing and after every change: three or four
  teams by place, a team that scores as much as the one placed just above it sharing that place; otherwise the mode's
  winner, and nobody winning is a draw. Places typed by the staff decide alone.
- Pairing shows each team's total. A total typed other than shown is the team's result, kept as bonus points over its
  score; places typed other than shown stay until the next pairing or a reset. A reset of the match takes its bonus
  points and typed places with it.
- A score or points corrected on the match are kept with the game (`meta.legacy.hand`) and written again after any
  change, until the next pairing, bonus change or reset.

### Matches an older version scored wrong

Older versions stored every imported match of two teams as a draw. `bin/console tournament:recount` lists the matches
whose game has a winner, with the points they have and should have, and the later rounds that got other teams for it;
`--write` stores the points and counts the team totals again. Later rounds are never drawn again. It reads the game
tables in use, so it runs the same before and after the move.

**Check the list before `--write`:** a draw typed by hand over different scores in the time of the old tables left no
mark, so it cannot be told apart from the fault, also after the move to the unified tables.

`--write` reads every match again and leaves one that changed since it was listed; when something fails to save, nothing
is stored. LaserLiga keeps the old points of a finished public tournament: the command names it, and
`POST /api/tournament/{id}/sync/games` sends it again.

### A file imported again

What the staff set stays (`StaffChoices`): the mode, with its scores counted by the same calculation, the group, and the
tournament match with its teams, players, bonus points, typed places and corrected results, also a match that was taken
back. The remembered game is then the one of the new file, with the players the file lost kept as they were.

## Moving a database, and the way back

`games:cutover` moves a copy of the old database and records the verified move (`CutoverState`); the switch serves only
such a database, or one without legacy games. With `LAC_SESSION_GROUPS` set it also takes the old groups with games
over into session groups, as `groups:migrate` does later; a group that fails is reported and stays an old one. A run on
a database that is verified already does only this, so a run that was stopped is finished by running it again. With the
switch off the old code writes the legacy tables, so the
installer of a start with it off takes their checksum and the next one with it on compares: a changed database is not
verified until the cutover ran again. A repeated cutover moves what differs, and refuses when games were edited in the
new tables since the verification. Games played with the switch on that `games:way-back --switch-off` wrote into the old
tables stay as the new tables have them. A sent mark the way back wrote there is no difference of the
two: the time the unified tables have for the sending stays. Columns a foreign key empties are no part of what counts as edited; a mode number chosen by hand is, one gone with its
deleted mode is not.

No arena switches back and forth on one database: the old version runs on the old database again. `games:way-back`
writes a SQL file for it (the games it does not have, with their codes, and the games LaserLiga got, marked as sent) and
lists what staff have to enter again, compared with what the copy and the verification held (`CutoverBaseline`).

**A new table, or a new column of a game, needs a place in `CutoverBaseline`** (compared, or named with the reason it is
not): `WayBackTest` fails without one.
