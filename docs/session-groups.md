# Session groups

The groups of the new game page with people, teams, paying and prepared games. One switch turns them on:
`LAC_SESSION_GROUPS`, off by default, and only with `LAC_UNIFIED_GAMES` on. With it off nothing changes: no route, query
or screen; the installer creates the new tables empty.

## Turning them on

1. The arena works with the unified game tables ([unified-games.md](unified-games.md)).
2. Set `LAC_SESSION_GROUPS=true` in `.env` and restart the application (the routes are cached).
3. `bin/console groups:migrate` takes the old groups with games over, with the same ids: their people are the names in
   their games, the games counted as paid are their oldest ones. A group without a name is named `Skupina <date made>`.
   Groups of tables and tournaments are taken over only when somebody opens them. The name is written to the group
   itself, also when it is taken over by being opened or by a game stored into it, so LaserLiga and the prints show it. It can be run again. It refuses to run before step 2: the old drawer goes on counting paid
   games until then, and a group is taken over once.

A group keeps its id and its row in `game_groups`, so LaserLiga, photos, prints and old links work as before.

## What the application does by itself

- A group leaves the drawer (archived) 12 hours after its last game or, without one, its last change; it can be brought
  back. A group without people and games is deleted a day after its last change. A group with a game loaded or running
  is left alone, and so is every group while the state of a console cannot be read. This replaces the daily clean-up of
  old groups and runs every hour.
- "Skrýt výsledky této skupiny" ends by itself at 5:00
  ([hidden-results.md](hidden-results.md#results-of-one-group)).
- A game loaded or running can become a group: its result is linked to the group's people when it is imported.
- At each load of a group LAC records who was put on which vest (never in the console's file). The import links the
  results by the vests; a name typed without a person joins the group. Another import of the file and hand edits keep the
  links. A game with people of two groups shows in both, each counts its own people. A guest of another group on a side
  does not change which team the side is.
- A new game whose file names a group but that no load recorded (loaded before the switch, say) links its players by the
  account, else by the name; who is new joins the group. They owe the game like anybody else.
- A game given to a group from the game list links its players as taking a group over does: by the account, else by the
  name, else as a new person. Moved to another group or taken out, the old group's people no longer play it; what they
  paid for it goes to who plays it now, or stays with them as paid ahead. A stored game keeps the names of when it was
  played, so here a name also finds the one person who played under it before (renamed since, or merged into another);
  a name two people have had is not guessed between.
- Which games are paid is worked out from the payments: a game paid ahead pays the person's oldest unpaid game.
  A game that runs or is loaded is paid under its load, and the import makes that the payment of the result.
- A result the staff gave to another person, or to nobody, stays: another import of the file does not bring the old name
  back, saving the game's group again does not link a result of nobody by its name, and LaserLiga's account of that vest is not put on it again.
- The session group keeps the payments. A payment saved through the old group endpoint (`POST /gameGroups/{id}`) is
  copied to it: what it adds to the paid games of a name, or takes off.

## Sending to LaserLiga

With the address and the key of LaserLiga set, a changed group goes to `POST /api/session-groups` within seconds (job
`groupSync`): its name and whether it is archived, its people with the account code of those who have one, its teams,
its finished games with who wore which vest, and the ranking exactly as LAC shows and prints it.

Nothing else leaves the arena: no payment, price or reservation, no stars, preferred vest, label of its own, free or
paused mark, no queue, tablet or code to join.

- What is sent is the present state: one message replaces the group on LaserLiga. While LaserLiga cannot be reached the
  group waits and is sent once it can; a LaserLiga that does not know the address yet (404) is asked again after an
  hour, so **update LaserLiga first**.
- A deleted group is removed from LaserLiga.
- The groups there are when this version is installed are not sent. Only one that changes afterwards goes out, so no
  history is uploaded at once; archiving by the daily clean-up alone does not count.
- The printed sheet's QR code opens the group's page once LaserLiga named it, until then the latest game of the group.

## Joining by phone

"QR kód" in a group opens a page on LaserLiga (no account); LAC exchanges entries with it every few seconds (job
`groupPhone`, protocol: `tests/Fixtures/GroupJoin/messages.json`).

- A phone adds people and teams and changes only what it added. The operator's version holds.
- It reads the whole group: names and teams, no money, stars, notes or accounts. With each exchange LAC sends those
  names, the account code of who has one and which phone entry made whom; the codes and entries are only for checking a
  typed name and are shown to no phone.
- A phone makes no second person of one name (accents, case and punctuation don't count, as everywhere): the page says to
  add a letter of the surname or a nickname. LaserLiga refuses it while it is typed, also when another phone was a moment
  sooner; LAC refuses it again for a name the staff gave somebody in the last seconds. The staff still add a second one
  ("Honza 2").
- An older LaserLiga shows no group and refuses nothing itself: LAC's refusal reaches the phone as "removed by the
  staff". **Update LaserLiga first.**

## Code

`src/Groups`: `Domain` (rules without the framework), `Application`, `Infrastructure`, `Http`; routes
`routes/sessionGroups.php`, tables `config/migrations/sessionGroups.neon`. The load request names the person of a vest
(`player[<vest>][person]`), the team of a side (`team[<colour>][team]`) and the prepared game it came from (`groupQueue`).

`php tests/bin/session-groups-demo.php` (with both switches on) makes a school and a birthday to try the drawer with.
