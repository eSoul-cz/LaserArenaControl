# Session groups

The groups of the new game page with people and teams, and the server side of paying. One switch turns them on:
`LAC_SESSION_GROUPS`, off by default, and only with `LAC_UNIFIED_GAMES` on. With it off nothing changes: no route, query
or screen; the installer creates the new tables empty.

**Do not turn it on at an arena yet.** A payment saved through the old group endpoint (`POST /gameGroups/{id}`) reaches
the old group only, not the payments of its session group. This note goes with the change that gives both one source.

## Turning them on

1. The arena works with the unified game tables ([unified-games.md](unified-games.md)).
2. Set `LAC_SESSION_GROUPS=true` in `.env` and restart the application (the routes are cached).
3. `bin/console groups:migrate` takes the old groups with games over, with the same ids: their people are the names in
   their games, the games counted as paid are their oldest ones. Groups of tables and tournaments are taken over only when
   somebody opens them. It can be run again. It refuses to run before step 2: the old drawer goes on counting paid
   games until then, and a group is taken over once.

A group keeps its id and its row in `game_groups`, so LaserLiga, photos, prints and old links work as before.

## What the application does by itself

- A group leaves the drawer (archived) 12 hours after its last game or, without one, its last change; it can be brought
  back. A group without people and games is deleted a day after its last change. A group with a game loaded or running
  is left alone, and so is every group while the state of a console cannot be read. This replaces the daily clean-up of
  old groups and runs every hour.
- A game loaded or running can become a group: its result is linked to the group's people when it is imported.
- Which games are paid is worked out from the payments: a game paid ahead pays the person's oldest unpaid game.

## Code

`src/Groups`: `Domain` (rules without the framework), `Application`, `Infrastructure`, `Http`; routes
`routes/sessionGroups.php`, tables `config/migrations/sessionGroups.neon`.

`php tests/bin/session-groups-demo.php` (with both switches on) makes a school and a birthday to try the drawer with.
