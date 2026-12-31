# Hiding results on the scoreboard

For the staff of an arena. The scoreboard (gate) can show a "results are secret" screen instead of a game's results.
Only the scoreboard hides them: printed results, LaserLiga and the players' own pages show them as always.

## Switching it on

On the new game page, press **Skrýt výsledky** (Hide results) and choose how long:

| Choice                      | What is hidden                                                                       |
| --------------------------- | ------------------------------------------------------------------------------------ |
| **Dokud to nevypnu**        | The results on the scoreboard now and of every next game, until you show them.       |
| **Na následující hru**      | The next game you load. A game played before keeps its results on the scoreboard.    |
| **Na následujících X her**  | The next X games you load.                                                           |
| **Na X minut**              | The results on the scoreboard now and of every game loaded in the next X minutes.    |

While something is hidden, a strip on the new game page says what and until when. It shows in every open window of the
page.

## Switching it off

- **Zobrazit** (Show): the scoreboard shows results again.
- **Vyhlásit výsledky** (Announce results): the scoreboard shows the results of the last finished game, and the hiding
  ends. Use it at the moment you announce the results to the players.
- **Změnit** (Change): choose again how long.

It also ends by itself:

- at **5:00** in the morning;
- after its games or minutes.

The first of these counts. A change of group ends nothing: the switch holds for every group until one of these. A game that was hidden **stays hidden** while the scoreboard shows it, also when the switch has
ended by itself meanwhile: only **Zobrazit** and **Vyhlásit výsledky** uncover it.

## Results of one group

With session groups ([session-groups.md](session-groups.md)), **Skrýt výsledky této skupiny** (Hide the results of this
group), under the group's ranking, hides the games of that group only, and those with one of its people. It ends when you
untick it, when you announce the group's ranking, or by itself at **5:00** in the morning, by the same rule as the switch
above (decided 30 December 2026; before, it never ended):

- the first 5:00 after you ticked it, on the arena's clock, also between midnight and 5:00 and over a change of daylight
  saving time;
- nothing has to run at 5:00, so it also ends when the application was off then;
- ticking it again starts a new period; renaming the group or other changes do not prolong it;
- a game loaded before 5:00 **stays hidden** while the scoreboard shows it by itself; asked for by hand, it is shown. As
  with the switch above, the new game page says so meanwhile, with **Zobrazit** to show it.

A group that was hidden when the application was updated to this stays hidden until the first 5:00 after the update.

After going back to a version of the application from before this, no group hides its results there: tick those that
should again. What is ticked there stays hidden after the next update, until the first 5:00 after it.

## What counts as a game

- A game counts when you load it. Loading it again, or loading another one while the loaded game never started, is still
  the same game.
- While the switch is on, results of an older game asked for by hand (for example "show last game") are hidden too. To
  show them, press **Vyhlásit výsledky** or **Zobrazit**.
- A game prepared with the old "hide results" checkbox switches the hiding on for the next game when you load it.

## The screen the players see

Each results screen in **Settings → Scoreboard** offers four screens (the default for existing scoreboards is the first
one, with the message after 30 seconds):

1. **Changing numbers, then the message** – the usual results with names and avatars, in a random order, with numbers that
   never stop changing; after the set seconds the message comes over them. It comes only if the results screen stays
   active longer than that ("time on screen").
2. **Changing numbers with the message at once** – the message large beside them.
3. **Podium with question marks**.
4. **Top secret** – the usual results screen of the game comes in with the players at zero, black boxes are drawn over
   everything and the stamp smashes in. It plays once for a game on a gate.

The first two keep the game's real data in the page behind the changing numbers. The fourth holds who played, in a
random order, and no result; the third holds nothing of the game.
