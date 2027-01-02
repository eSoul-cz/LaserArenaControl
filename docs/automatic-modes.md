# Game modes set up by LAC

LAC becomes the source of game modes. A console is set up with LAC's styles only, and a load can put every setting of a
game into the console by itself. This document is the contract between the parts that build it.

The messages to the program on the console PC (`lac-agent`) are in its `docs/protocol.md` ("Automatic game modes"); the
catalogue model is `lsr/lg-domain` (`docs/modes.md`), version 0.1.0-alpha.8.

## Three levels, one model

| What staff see | In the model | Example |
|---|---|---|
| **base mode** (Deathmatch, Team deathmatch, Barvičky, other special ones) | a `GameMode`; linked to its `game_modes` row | Team deathmatch |
| **named mode**: the base mode with some settings changed | a `Preset` of that `GameMode`; the base mode's own values are its first named mode | "13 minutes, with mines" |
| **variations**: changes for one game | adjustments of the settings the mode marks adjustable, and `mines` where the mode has `podSwitch` | 8 minutes, hit streak after 4, with mines |

There is no other model. A named mode saved by an arena is a preset (`saved-<number>`) in the arena's fork; its other
differences from the release are the same fork's overrides. A named mode that needs other special rules or other raw
console columns than its base mode is a base mode of its own.

Editing happens in LAC only. The central definitions come with each release. Arenas are free to change settings; the
arenas we maintain keep the release's values (no fork).

**Tournament modes are not in the catalogue.** They are made by hand on the console before each tournament, loaded by
name by the tournament module, have no variations and are not synced; their integration comes after 1.0. LAC never
changes or deletes them, the first cleaning included.

## How a system loads

Two settings per system:

| `devices.console_styles` | `devices.automatic_modes` | The new game page offers | A load |
|---|---|---|---|
| `arena` (default): the arena's own styles | off | today's modes and variations | as today |
| `release`: the console was set up by LAC | off | named modes | the named mode's **plain style**, unchanged |
| `release` | on | named modes and their variations | the base mode's **working style** `LAC-<CODE>` with every setting of the game |

- `automatic_modes` needs `release`, an EVO-6 console, control by `lac-agent`, the `profileWriter` capability and the
  unified game tables. When one of the last three is missing at a load, the load goes by the plain style and the page
  says why.
- EVO-5 stays on `arena`; the server refuses the rest, not only the page.
- A `LAC-` style is never loaded without settings; every load sends the whole definition.
- With `arena`, loads are unchanged byte for byte.

## Parts and what each owns

Nobody edits another part's classes or tables; they use the interfaces below.

| Part | Owns |
|---|---|
| catalogue | `App\Modes\*` except `SystemModes` (new), `App\Game\Infrastructure\DibiModeCatalogue`, `config/modes/central.json`, `config/migrations/modes.neon`, `App\Cli\Commands\Modes\*` |
| screens | settings pages of modes, named modes, pods and the console; `App\Modes\SystemModes` and the two `devices` columns; `ConsoleProgramSettings`, `systems.latte` |
| load | `App\Tools\GameLoading\*`, `App\Tools\Console\*`, `App\Agent\Commands\*`, `App\Game\Application\LoadSnapshotRecorder`, the control endpoints |
| page | `assets/js/game-form/`, `assets/js/new-game/`, the new game components, `NewGame::modes()` |
| results | the imports, `App\Game\Application\UnifiedImport`, `LegacyFormat\*`, every reader of the ranking rule, result pages, prints, gate, live screen |
| LaserLiga | its import and ranks (last section) |

## Data (catalogue part)

### Central definitions: `config/modes/central.json`

Written from the mode cards, shipped with the release, read into `mode_catalogue` (`origin` `central`, `arena_id` NULL)
at installation and update.

```json
{"format": "lac-modes/1",
 "legacy": {"Team deathmatch": {"code": "tdm", "preset": null}, "T.M.A": {"code": "tdm", "preset": "tma"},
            "T.M.A - solo": {"code": "dm", "preset": "tma"}},
 "modes": [
  {"code": "tdm", "name": "Team deathmatch", "description": "Text for players.", "type": "TEAM", "systems": ["evo6"],
   "rankable": true, "public": true, "title": "TDM", "podSwitch": true, "audience": "public", "audienceReason": "",
   "settings": {
     "playTime": {"value": 15, "mark": "adjustable", "min": 1, "max": 60, "rankNeutral": true, "rankMin": 5, "rankMax": 20, "rankMinPerMinute": null},
     "hitTime":  {"value": 5, "mark": "adjustable", "min": 1, "max": 60, "rankNeutral": true, "rankMin": 3, "rankMax": 10, "rankMinPerMinute": null},
     "ammo":     {"value": 9999, "mark": "adjustable", "min": 0, "max": 9999, "rankNeutral": true, "rankMin": null, "rankMax": null, "rankMinPerMinute": 70},
     "lives":    {"value": 999, "mark": "adjustable", "min": 1, "max": 999, "rankNeutral": false, "rankMin": null, "rankMax": null, "rankMinPerMinute": null}},
   "presets": {"13min-mines": {"code": "13min-mines", "name": "13 minutes, with mines", "description": "", "title": "TDM 13 MINY",
                            "settings": {"playTime": 13}, "podOverrides": {"mine": {"type": 1, "team": null}},
                            "public": true, "rankable": true, "audience": null, "audienceReason": ""}},
   "pods": [{"role": "mine", "type": 0, "team": 6}],
   "rules": [], "advanced": {"evo6": {"ConsoleColumnWithoutAName": 1}}}
]}
```

Exactly `GameMode::toArray()`. The file must pass `ModeResolver::problems()` (a test reads it), every mode and named mode
has a `title`, titles are unique across the file, and `advanced` holds every console column no setting names, so that a
style can be built from the definition alone.

- **`legacy`**: which `game_modes` row (by its name, case and accents aside) stands for which base and named mode. A name
  that several modes have (a team and a solo row both called "Survival") gets a list `[{code, preset}, …]`, and the row's
  type decides; a name of one mode is that mode whatever the row's type says. A row that stays ambiguous or has no mode's
  name stands for no mode, and the install says so. The rows stay: pages, filters,
  history, the mode's own rules and screens (100 nábojů) and LaserLiga keep naming them. A named mode without a row of
  its own is stored under its base's row.
- **`noPlayerColors`** (beside the mode's own keys): console team colours (0 red to 5 ocean) that are no players, such
  as Capture's pink and ocean extra guns. Results drop their packs.
- **`notReady`**: codes of modes whose rules are not known yet (none now). The definition is kept; the mode is not offered
  and gets no console style.
- **Pod types** are the catalogue's numbers: 0 off, 1 mine, 4 base (8 capture base). Each arena's `podpresets.lmx`
  numbers them its own way (`PodSlot::$types`; for example `{0: 1, 1: 2}` or `{0: 0, 1: 1}`), set per arena, never in
  this file. "BM" in the old titles means without mines. No number is assumed (`ReleaseStyles::numbered()`): a mode
  that uses a preset the slot's `types` do not name gets no style there (the capture base is 8 at one arena and another
  number at the next).
- **Pod roles:** a slot has one role. The two bases of an arena are two of its mine pods: give them `base-top` and
  `base-bottom`, and a mode that names no base has its mines there too. A slot the mode uses is set also when it is off.
- **Defaults:** the deathmatch family is 15 minutes without mines (mine pods at type 0, `podSwitch` true); an arena may
  change its own default.
- **`audience`**: `public`, or `groups` (booked clubs and camps only, with `audienceReason` for the staff). A named mode
  without one follows its mode. `public` (self-service) may be true only for a `public` audience. CSGO, Barvičky and
  Apokalypsa are for `groups`.
- **Barvičky** hides the starting teams by default.
- **Assisted** on the console (`assistOn`, `assistDoubleHits`) means the players whom staff or LAC mark special take two
  lives, for the whole game; **showdown** (`showdownOn`, `showdownMinutes`) is the last minutes with their own rules.
  Both are settings of the mode. Gladiator uses the assist: LAC marks every player special.

### What counts for the rankings

`ModeResolver` decides it: the mode and the named mode are rankable, every variation changes only rank-neutral
settings, and every setting with a ranked range (`rankMin`, `rankMax`, `rankMinPerMinute`) is inside it. In the central
definitions: play time 5 to 20 minutes, mines on or off (both), hit streak and friendly fire count; ammunition of at
least 70 shots per minute of play time (`ammo.rankMinPerMinute` 70: 1,050 in 15 minutes; reload settings are neutral,
so T.M.A.'s reloading, five pulls of the trigger, is a variation, on by default); back in the game after 3 to 10 seconds;
lives do not. **Points never decide**: ranks are computed from skills, so no points setting takes a game out, whatever its
value and whoever set it, and points need no range.
Revolver, gladiator, rock-paper-scissors, survival and limited ammunition are not rankable modes. Games stored before
keep what they have. `ammoClips` (how one reloads) is rank-neutral; `ammoAsClips` and `virtualAmmoClips` (magazines and
their rounds) are not, since they can leave a player fewer shots than `ammo` says.

**An arena's own values** follow the same rule per setting, so the central definition says what an arena may set and
still count: a rank-neutral setting, inside its ranked range if it has one, also when it is fixed per game, and any
points. Mines as the default count. A setting that is not rank-neutral, changed in an arena's fork, takes that arena's mode out of the
rankings (a named mode the arena adds or changes: only that one), unless the owner approves it. This concerns consoles
set up by LAC; an arena on its own styles counts as today.

### Tables

`mode_catalogue`, `mode_forks`, `arena_pods`, `mode_load_snapshots`, `game_snapshots` exist. One LAC is one arena:
`arena_id` is NULL everywhere.

- `mode_forks.definition` = `ModeFork::toArray()`; the effective mode is `$fork->apply($central)`.
- `arena_pods`: slot 0–7, name, location, installed, role (`mine`, `base-top`, `base-bottom`, `bonus`), `types` (JSON,
  the arena's preset numbers). The pods page pre-fills from `PodProposal`, which proposes only what the console's styles
  show beyond doubt: only switched-on pods count (a pod no style switches on keeps its name and is not proposed as
  there); "off" and the mine come from styles that exist with and without `-BM`, the base and capture numbers from
  switched-on pods of those types, the upper and lower base from the pod's name or a "…-MZ" style, and an extra pod is
  one no style ever sets to "off". The rest stays empty for a person.

New, in `config/migrations/modes.neon`:

| Table | Columns | Holds |
|---|---|---|
| `game_mode_codes` | `id_mode` int unsigned PK, `code` varchar(64), `preset` varchar(64) NULL | which base and named mode a `game_modes` row is (from `legacy`) |
| `console_release_styles` | `id_system` int unsigned, `title` varchar(40), `code` varchar(64), `preset` varchar(64) NULL, `settings` longtext NULL, `pending` longtext NULL, `synced_at` datetime; PK (`id_system`,`title`) | what LAC wrote to the console (`settings`, confirmed) and sent to be written (`pending`; `[]` a deletion); see below |
| `console_style_backups` | `id` PK, `id_system` int unsigned, `taken_at` datetime, `export` longtext, `replaced` longtext NULL | the console's styles as read before a write, the way back to what it deleted or wrote over (`replaced`: those titles) |

The working style of a base mode is titled `LAC-` and its code in capitals. A console holds the plain styles (one per
named mode), the working styles and the styles people make by hand (tournaments), at most 98 together. LAC's own set
leaves at least 10 places free; a set that would not is refused.

**One rule decides what LAC may write over or delete:** it is decided from a reading of the console taken for that very
write, never from an older one. A **working style** (`LAC-…`) LAC has a record of is LAC's whatever it holds, because
every load writes into it. **Any other style is LAC's only while that reading still equals what LAC wrote** (every
column of `settings`, or of `pending` when the write's answer never came). Everything else is **somebody's own**: a style
made or changed by hand, a renamed one, and whatever the console holds after LAC's database was restored. LAC writes over
it or deletes it only when a person decided so about the style as they saw it, and only when the reading can put it back
(read with every column, no value shortened with `…`, not a tournament style). Otherwise LAC leaves it and does not write
the mode whose title it has; the rest is written. Music, light effects and DMX scenes LAC does not set are seen only as
being there: a style with one is never deleted, and never ticked for deletion, without a person's decision. A named mode
never takes the title of somebody's own style of the last reading, nor one that reads as a tournament style; a title the
mode already has does not block its other changes. Without a reading of the console LAC writes nothing.

A write that got no answer needs no step: the next reading confirms what arrived (values LAC sent, deletions, a working
style LAC added), and the rest is sent again.

What happens to a console style, by the state it is in:

| The style is | A mode gives its title: write | No mode gives it: delete | An arena saves a named mode with the title | The list a person decides from | After the way back (LAC has forgotten the console) |
|---|---|---|---|---|---|
| not on the console | added | nothing to do | allowed | not listed | nothing of LAC's |
| LAC's, as written | written where it differs | deleted | refused when another mode has the title | not listed | somebody's own |
| LAC's working style, whatever it holds | written; named as a change only when what LAC writes into it changed | deleted | never, `LAC-` titles are refused | not listed | somebody's own |
| LAC's, with added music, effects or scenes | written, the added ones stay | left (`media`) until a person decides | as LAC's | when no mode gives it: listed, unticked | somebody's own |
| LAC's, with a value the reading holds only in part | written, that value stays | left (`partial`) | as LAC's | listed only with music, cannot be ticked | somebody's own |
| somebody's own: made, changed or renamed by hand | left (`own`), the mode is not written; written over after a decision | never, but in the first cleaning | refused (a title the mode already has stays) | first: every one; later: only with a title LAC writes, unticked | untouched |
| a tournament style (`TURNAJ`) | cannot happen, no mode's title reads as one | left | refused | listed as kept | untouched |
| changed since a person decided about it | left (`changed`) | left (`changed`) | as somebody's own | listed again | untouched |
| sent, no answer yet | confirmed by the next reading if it arrived, else sent again | forgotten if it arrived, else deleted again | as LAC's | as LAC's | forgotten too |
| deleted by hand | added again | its record goes with the next write | allowed | not listed | stays deleted, unless the database copy has it |
| LAC's by an older record (LAC's database restored) | LAC's only where the console still holds that record's values; working styles stay LAC's | the same | as the state it reads as | the same | somebody's own |

A console holds at most 98 styles: a write that would leave more, hand-made ones counted, is refused.

`bin/console modes:import <export>` compares an export of a console's styles with the modes and proposes the pods; it
saves only with `--approve`. A style is recognised only when a mode or named mode plays it as it is, with or without
changes for one game. Anything else, a style that does not say its kind of game, or one several modes play equally is
**not recognised**, with the reason (and the nearest mode to look at). The arena's differences of a mode are never taken
from styles on their own: `--differences=mode=STYLE` names the style that is the arena's version of the mode, and its
differences are listed before they are approved (pods are not among them). `modes:cleaning [export]` lists what a person
would decide about, `modes:styles <export>` what a write would do to the console as that export shows it; both keep and
record nothing. None of the three touches the console.

### Interfaces

```php
namespace App\Modes;

use App\Models\System;
use Lsr\LgDomain\Mode\{GameMode, ResolvedMode, SettingDifference};
use Lsr\LgDomain\Mode\Fork\ModeFork;
use Lsr\LgDomain\Mode\Pod\PodLayout;

interface ArenaModes {
    /** @return array{mode: GameMode, preset: ?string}|null What a `game_modes` row stands for; null = none */
    public function forRow(int $modeId): ?array;
    /** The row a game of the named mode is stored under: its own, else the base mode's */
    public function rowOf(string $code, ?string $preset): ?int;
    /** @return array<string, GameMode> All effective definitions, by code */
    public function all(): array;
    public function layout(): PodLayout;
    public function workingStyle(GameMode $mode): string;
    /** The plain style on the console that holds the named mode; null when it is not written there */
    public function plainStyle(System $system, GameMode $mode, ?string $preset): ?string;
    /** @return array{modeId: int, code: string, preset: ?string}|null What a style of the console stands for */
    public function ofStyle(System $system, string $title): ?array;
    /** What to offer when the game cannot be written: the plain style and how it differs from what was wanted */
    public function fallback(System $system, GameMode $mode, ?string $preset, ResolvedMode $wanted): ?Fallback;
}

final readonly class Fallback {
    /**
     * @param ?string $preset Of the style offered; another than asked when that one is not on the console
     * @param list<SettingDifference> $differences expected = wanted, observed = what the style plays
     */
    public function __construct(public string $title, public ?string $preset, public array $differences) {}
}

interface ModeEditor {
    public function central(string $code): ?GameMode;
    public function fork(string $code): ?ModeFork;
    public function saveFork(ModeFork $fork): void;
    public function saveLayout(PodLayout $layout): void;
}

interface ConsoleStyleSet {
    /** @return list<string> The titles LAC's modes give the console, whatever it holds */
    public function planned(System $system): array;
    /**
     * The list of the first cleaning, from the last kept reading. `remove` is ticked where deciding is possible, not for
     * tournament styles (`kept`) and styles that could not be put back (`restorable`); `needed`: LAC writes a style of
     * this title; `seen` goes back to `plan()` with the title.
     *
     * @return list<array{title: string, remove: bool, kept: bool, restorable: bool, needed: bool, seen: string}>
     */
    public function cleaning(System $system): array;
    /**
     * What a write would do to the console as `$now`, read for this write, shows it; `$now` is kept first.
     *
     * @param array<string, string> $approved What a person decided in the cleaning list: title => `seen`
     */
    public function plan(System $system, ConsoleExport $now, array $approved = []): StylePlan;
    /** Before the write is sent, so that LAC knows its styles whatever becomes of it */
    public function sending(System $system, StylePlan $plan): void;
    /** The console confirmed the write last passed to `sending()` */
    public function written(System $system): void;
}

final readonly class StylePlan {
    /**
     * `styles` (title, code, preset, settings) and `remove` are what `sync` gets, never one title in both; `add` and
     * `change` name what differs from the reading; `untouched` (title, code, preset, reason) are styles left as they are
     * although a mode or a decision names their title: `own`, `tournament`, `partial` (could not be put back), `changed`
     * (since the decision).
     */
    public function changesNothing(): bool;
    /** Styles are added or deleted: only with the console closed */
    public function needsClosedConsole(): bool;
}

interface SystemModes {
    public function releaseStyles(System $system): bool;
    /** Null = automatic can be used; else why not: `evo5`, `off`, `ownStyles`, `noProgram`, `noWriter`, `legacyTables` */
    public function automaticUnavailable(System $system): ?string;
}
```

A setting of a style is `ResolvedMode::styleSettings()` of the mode or named mode; a working style holds the base mode's.
A named mode an arena saves gets a `title` of its own so that it has a plain style: printable ASCII, at most 40
characters, without `{ } # , " [ ]`, not beginning with `LAC-`, unique without regard to case.
`fallback()` offers the plain style of the named mode, or of the base mode when that named mode is not on the console,
and compares the wanted game with what was written into that style, not with the mode as it is defined today.

## Setting a console up (screens and load parts)

**Every write** is: read the styles (`styles` command); `plan()` with that reading (it keeps it first and takes from it
what arrived of an unconfirmed write; the program copies the database before it changes anything); `sending()`; `sync`
with the plan's `styles` and `remove`; `written()` once the console confirmed it.
`ConsoleStyleCommands::sync($system, $plan)` does `sending()` as it queues the command, and the request that brings a
`written` reply does `written()`, so neither waits for a page.
LAC stops the console only when
`needsClosedConsole()`; values alone are written while it stands ready.

**The first time:**

1. Read the styles.
2. The **cleaning list** (`cleaning($system, $reading)`, which keeps the reading): every style the console holds, each
   marked to be deleted, except the tournament styles (titles with `TURNAJ`), listed as kept, styles that could not be put
   back (neither can be ticked), and styles with added music or effects (not ticked). A style with a title LAC needs is
   replaced by LAC's when ticked; unticked it stays and LAC does not write that mode. A person approves the list; nothing
   not ticked is deleted or written over.
3. With no game loaded or running, a person confirms and LAC stops the console through the program.
4. Read again, then `plan($system, $now, $approved)`: the decision holds for the styles that are still as listed (high
   scores aside); a style changed since is left and named, and the person looks at the list again.
5. `sending()`, `sync`, the console is started again.
6. `written()`; the system's `console_styles` becomes `release`.

**Later** (an update, a named mode saved): the same write without decisions. It removes only LAC's own styles that no
mode gives any more. A style somebody made by hand is never in it; the console page names the modes it stands in the way
of. To give such a style back to LAC, `cleaning()` with a fresh reading lists it, unticked, and a ticked one goes with its
`seen` to `plan()`; the same for a style of LAC's with added music that no mode gives. Nothing else can be deleted after
the first cleaning. LAC never stops the console by itself.

**The way back** is the database backup (console closed) with `console_styles` back to `arena`, or with the previous LAC. Switching back
also makes LAC forget the console's styles (`ConsoleStyleStore::forget()`), so none of them is its own afterwards.
Style changes made after the backup are lost, as are the high scores the console shows per style. Styles whose values the
export shortens cannot be restored from a reading, which is why LAC neither deletes nor replaces them.

## The load (load part)

- `release` and automatic: `ModeResolver::resolve(mode, system, preset, adjustments, layout)`; the console command gets
  `mode` = `workingStyle()`, `settings` = `styleSettings()`. Beside `0000.game` the loader writes `0000.settings.json`,
  `{"style": "LAC-TDM", "settings": {…}, "setup": {…}}` (`setup` as below, for the fallback); any other load deletes
  it. The gateway sends `settings` only when `style` equals the title it loads.
- `release`, not automatic (or automatic unavailable): `mode` = `plainStyle()`, no settings. A game with variations,
  or a named mode that is not on the console, is refused with a fallback and nothing is written: they are never dropped
  by themselves. The variation styles of `game_modes_variations` are refused on a `release` console. `adjust` fields at
  the named mode's own value are no variations.
- A game whose pods the arena has no console number for is refused: the catalogue's number is never written instead.
- The tournament module's load names a style made by hand: sent as it is, no settings, on either setting.
- Meta of the game (it comes back in the result file): `meta.mode` stays the title sent (the hash is made of it);
  `release` loads add `meta.setup`:

```json
{"v": 1, "modeId": 1, "code": "tdm", "preset": "13min-bm", "presetName": "13 minutes, without mines",
 "adjust": {"lives": 5}, "notRanked": true, "reasons": ["lives"]}
```

`modeId` = `rowOf(code, preset)`; `presetName` = the named mode's name (left out without one); `adjust` holds only the
variations that change something (`{}` when none); `reasons` = `ResolvedMode::$unrankedBy`; `notRanked` =
`! isRankable()`. The row of `modeId` also decides what shapes the load (solo teams, a mode's own load rules).
- `LoadSnapshotRecorder` records `ResolvedMode::snapshot()` under the load id (`hash`-`loadTime`). The load of a legacy
  mode (`LAC_MODE_SNAPSHOT`) is recorded only for a style LAC wrote: what a hand-made one plays is not known.
- Commands `prepare`, `styles`, `sync`; timeouts: 50 s for `load`/`loadStart` with settings and `prepare`, 15 s for
  `styles`, 65 s for `sync`; `AgentReply` keeps `settings` and `export`. LAC sends `prepare` between games, when the next
  game is chosen and the console stands by.

### Writes nobody waits for

No request waits for a write that may take longer than one of today's loads (30 s). A load with settings, a `prepare`,
a `sync` and any load behind an unanswered write are **runs** (`App\Tools\Console\Setup\ConsoleSetups`): the command is
queued, the request answers at once, and the program's reply is taken by the request that brings it. The run is kept in
Redis, so the page finds it after a reload and LAC after a restart; a held request would lose the outcome in both, and
would hold one of the few web workers (`.rr.yaml` ends one after 60 s, which a load behind a `prepare` would pass). No
web server or PHP limit had to change.

- Commands go to whoever drives the console (what LMXControl itself says, the switch in the settings only while it does
  not say). While LMXControl does not drive, automatic modes are unavailable (`noProgram`), no write is sent, also one
  that already waited, and the styles are not written, the console not stopped or started.
- States of a run: `waiting`, `writing`, `done`, `failed`. Every change is the live event `console-setup`:
  `{system, id, kind: load|loadStart|prepare|sync, state, title, settings, message, detail, fallback, startedAt,
  deadline}`. `message` is for the staff, `detail` is the program's own text. `deadline` is 0 while it waits.

### One write at a time

The program answers one command at a time, in the order they came, so LAC gives a system's console one write at a time
(`ConsoleSetups`, one slot in Redis per system). A write is **unanswered** from the moment it is sent until its reply or
until its time passes; only then does the time of the next one start. A slot is idle, or holds an unanswered `load`,
`prepare` or `sync`, and behind it at most one **waiting load**.

An ordinary or tournament load on an idle slot is sent by its own request, which waits for the program as it always
did; the slot holds it (no run for the page) until that request ends. Every other load that cannot go at once waits.

| Event | idle | `load` unanswered | `prepare` or `sync` unanswered | and a load already waits |
|---|---|---|---|---|
| load with settings | sent (202) | waits (202) | waits (202) | the newest waits; the older fails `replaced` |
| ordinary or tournament load | sent by its request, as today | waits (202) | waits (202) | the newest waits; the older fails `replaced` |
| load that is refused (409) | its run is the last one | the write under way is untouched | the same | the waiting one fails `replaced`, the write under way is untouched |
| `prepare` | sent | `busy` | `busy` | `busy` |
| `sync` | sent | refused | refused | refused |
| stop | `end` | `end`: the load was sent before it, so the program loads and then stops | `end` | the waiting one fails `cancelled` **first**, then `end` (below) |
| reply `written` (`ok`) | ignored | `done` | `done`; a `sync` is recorded and finished | the same, and the waiting one is sent |
| reply `notWritten` | ignored | `failed`, with a fallback | `failed`; a `sync` is not recorded | the same, and the waiting one is sent |
| reply `unconfirmed` | ignored | `failed`, with a fallback | `failed`; a `sync` is not recorded | the same, and the waiting one is sent |
| its time passes | — | `unconfirmed` | `unconfirmed` | the same, and the waiting one is sent, or fails `waited` after 60 s in the queue |
| restart of LAC | nothing | nothing: the slot is in Redis | the same | the same |
| program gone | a new write fails `offline` | nothing until the time passes | the same | the waiting one fails `offline` when its turn comes |

- **Stop wins.** The waiting load is dropped under the slot's lock before anything may run out or be sent, and before
  `end` goes out, so no order of replies, no lost connection and no passed time can send it. It is dropped also when the
  stop itself fails.
- A console with nothing loaded or running refuses `end`, and one busy writing may answer it too late. Where dropping
  the waiting load was all there was to stop (it waited behind a `prepare` or a `sync`, and the console says `STANDBY`,
  or `UNKNOWN` while it is closed), the stop still succeeds and says "Čekající hra se nenahraje.". Otherwise the
  refusal is the answer, as before.
- A reply after the time, or to a command the slot no longer holds, changes nothing.
- Time passes when the slot is next read or written (a page polls it), so a load waiting behind a write that is never
  answered needs the page open.
- A load sent by its own request that gets no answer in 30 s frees the slot when the request gives up: a waiting load
  is then sent behind it.
- The way of control without the program (TCP) is never queued: it loads as today.
- A replaced or cancelled load offers no fallback: nothing was tried.

### With the page (load ↔ page)

- `NewGame::modes()` adds to a mode of a `release` system:
  `setup: {rankable, podSwitch, named: [{preset: string|null, name, description, settings, pods, rankable, public,
  audience, audienceReason, plain: bool}], adjustable: [{key, label, type, min, max, rankNeutral, rankMin, rankMax}]}`
  (`adjustable` empty and `podSwitch` false when not automatic). A mode for `groups` is marked "Jen pro kroužky a
  tábory" on the staff's page and never offered in self-service.
- The load form adds `preset: string|null` and `adjust: {<key>: value}` (`mines: true|false` among them).
- `/api/game/load/{system}` answers, besides today's values,
  `setup: {automatic: bool, why: string|null, notRanked: bool, reasons: []}`.
- The control endpoints (`load`, `loadSafe`, `startSafe`) answer a run with 202 and `values.console` (the run as above),
  and with 409, `values.console` and `values.fallback` when it cannot even be sent. Loads of today's way answer as
  today, unless a write is unanswered: then they wait and answer 202 like any run. `GET /control/setup/{system}`
  answers `values.console`: the system's waiting or last run, or null.
- A failed automatic load carries `fallback: {settings: "notWritten"|"unconfirmed"|"written", message, title:
  string|null, preset: string|null, differences: [{key, label, wanted, got}]}`: in the run, and in `values.fallback` of
  a 409 (also of `/api/game/load` when it refuses variations). `title` is null when no plain style is on the console:
  only a retry is left. `label`, `wanted` and `got` are texts for the staff. The page never loads it by itself;
  accepting it is the same load with `plain: true` (the plain style, variations dropped). `settings: "written"` also
  offers a retry that writes nothing: the same control call again.
- `POST /control/prepare/{system}`, the body of a load; answers `{prepared: bool, why: string|null, console}`.
  `prepared` means the program was asked; the run says how it ended. `why` is a reason of `automaticUnavailable()`, or
  `notModeGame`, `notReady`, `busy`, `notWritten`.
- "Save as a named mode" posts the current choice; the screens part's endpoint stores it in the fork.

## Results and ranks (results part)

- Mode, named mode and mark of a `release` game come from `meta.setup` and the load's snapshot, never from the title.
  Code that reads a title (`LiveModeNames`, `LiveRules::isColourGame()`, `Game::COLOUR_CHANGING_TITLE`, the base sides
  of Zakladny) reads `meta.setup` first.
- At import `ObservedSettings` and the file's `MINESTYLE` lines (`ObservedPod::fromResultArguments()` with the file's
  firmware) are compared with the snapshot as `ModeAssigner` does: a difference that does not keep the rank marks the
  game. A hand start gives `ModeAssigner` the arena's pods.
- A hand start on the console of a plain style: `ofStyle()` gives mode and named mode; marked when its definition is not
  rankable.
- A tournament style, or any other made by hand: as today, the mode from the words of its title, not marked.
- A hand start of a `LAC-` style without load data: matched by its settings (`ModeMatcher`, which compares again without
  the points when nothing matches with them, so an arena's or a hand-changed point value takes nothing out) and by the
  arena's pods (other pods than the mode's: the game keeps the mode and is marked; a mine switched where the mode may
  switch its mines is not "other"). No match: no mode, staff choose, marked (a working style holds whatever the last
  load left in it).
- Results of games from before keep their stored mode. A result file with an old style's title is recognised as today
  (words of `game_modes-names` in the title), whether the style still exists or not.
- `Game::$notRanked` is decided when a game is first stored (`meta.setup.notRanked`, the comparison, or an unrankable
  definition of its base mode) and kept by a repeated import.
- **The rule** is `Lsr\LgDomain\Game\RankingRule`: counts = mode ranked and game not marked. Readers that ask only the
  mode's flag today: `Game/Infrastructure/GameFilterSql`, `DibiRegressionData`, `LegacyRegressionModels`,
  `SwitchedRegressionStatCalculator`, `GameModels/Tools/Lasermaxx/RegressionStatCalculator`, `Gate/Widgets/WithGameIds`,
  `Gate/Screens/MonthStats/*`, `Game/Application/View/ModeView`. A marked game is used to fit no model; its skill is
  still computed and shown.

## For LaserLiga

LaserLiga takes games by `POST /api/games` (`src/Controllers/Api/GamesImport.php`,
`src/Models/DataObjects/Import/GameImportDto.php`). LAC sends in the game object:

| Field | Type | |
|---|---|---|
| `notRanked` | bool, sent only as `true` | the game does not count; LAC sends it every time the game is sent while it holds |
| `metaData.setup` | object as above | named mode and variations, for the game page |

LaserLiga stores `notRanked` with the game, in `not_ranked` of the unified and of the legacy tables, clears it when a
game arrives without it, and asks `RankingRule` wherever only the mode's flag decides. It must also take the mode of a game
with `metaData.setup` from `mode.name`: today the title wins there, and the release's titles name no mode. **An arena may not make a marked game
before the LaserLiga it sends to does this**: today's LaserLiga ignores the field and counts the game.
