<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\EditRefusal;
use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\StoredGame;
use App\Gate\Hiding\ResultsHiding;
use App\Groups\Application\View\GroupDetail;
use App\Groups\Infrastructure\CurrentGame;
use App\Groups\Infrastructure\GroupMirror;
use App\Groups\Infrastructure\GroupRepository;
use App\Services\EventService;
use Closure;
use Lsr\LgDomain\Game\GameType;
use Lsr\LgDomain\Game\Player;

/**
 * A group itself: made (empty, from a game, from the form's players), renamed, archived and brought back.
 *
 * @phpstan-type FormPlayer array{name:string,code:string|null,vest:int|null,color:int|null}
 */
final readonly class Groups
{
    public function __construct(
        private GroupChanges    $changes,
        private GroupDetails    $details,
        private GroupMirror     $mirror,
        private GroupRepository $repository,
        private People          $people,
        private Teams           $teams,
        private StoredGameEdits $edits,
        private GroupAnnouncement $announcement,
        private ResultsHiding     $hiding,
        private EventService      $events,
        private Tablets         $tablets,
    ) {
    }

    public function create(?string $name): GroupDetail {
        return $this->created(fn () => $this->mirror->create($name ?? self::defaultName()));
    }

    /**
     * From the rows of the new game form: the people, and the sides as teams when the rows have colours.
     *
     * @param list<FormPlayer> $players
     */
    public function createFromPlayers(?string $name, array $players): GroupDetail {
        return $this->created(function () use ($name, $players): int {
            $id = $this->mirror->create($name ?? self::defaultName());
            $this->addSides($id, $players, []);
            return $id;
        });
    }

    /**
     * From a game: stored, or playing or loaded on a console (`<system>-playing`, `<system>-loaded`). The game belongs
     * to the new group.
     *
     * @throws GroupError
     */
    public function createFromGame(?string $name, string $code): GroupDetail {
        $current = $this->onConsole($code);
        if ($current !== null) {
            return $this->fromCurrent($name, $current);
        }

        $id = null;
        $revision = 0;
        try {
            $this->edits->edit($code, function (StoredGame $stored) use ($name, &$id, &$revision): EditedGame {
                $game = $stored->game;
                if ($game->groupId !== null) {
                    throw self::hasGroup($game->groupId);
                }
                // Also the group of one of its people: a new link would take the game from it
                $linked = $this->repository->memberGroups(
                    array_values(array_filter(array_map(static fn (Player $player) => $player->rosterMemberId, $game->players()))),
                );
                if ($linked !== []) {
                    throw self::hasGroup(array_first($linked));
                }
                $id = $this->mirror->create($name ?? self::defaultName());

                $players = array_values(array_filter($game->players(), static fn (Player $player) => trim($player->name) !== ''));
                $codes = $this->repository->codes(
                    array_values(array_filter(array_map(static fn (Player $player) => $player->userId, $players))),
                );
                $solo = $game->type === GameType::Solo;
                $rows = array_map(
                    static fn (Player $player) => [
                        'name'  => mb_substr(trim($player->name), 0, 50),
                        'code'  => $player->userId === null ? null : $codes[$player->userId] ?? null,
                        'vest'  => $player->vest,
                        'color' => $solo ? null : $player->team?->color,
                    ],
                    $players,
                );
                $names = [];
                foreach ($game->teams() as $team) {
                    if ($team->color !== null && $team->name !== '') {
                        $names[$team->color] = $team->name;
                    }
                }
                [$members, $teams] = $this->addSides($id, $rows, $names);
                foreach ($players as $player) {
                    $player->rosterMemberId = $members[$player->vest] ?? null;
                }
                foreach ($teams as $color => $teamId) {
                    $this->repository->playedAs($game->code, $color, $teamId);
                }
                $game->groupId = $id;
                $revision = $this->repository->touch($id);

                return new EditedGame($game);
            });
        } catch (EditRefused $e) {
            throw match ($e->reason) {
                EditRefusal::GameNotFound => GroupError::notFound(),
                EditRefusal::Busy         => GroupError::conflict('busy', lang('Hra se právě ukládá, zkuste to znovu.', context: 'groups')),
                default                   => $e,
            };
        }
        assert($id !== null);
        $this->changes->publish($id, $revision);

        return $this->details->detail($id);
    }

    public function update(int $groupId, ?string $name, ?bool $resultsHidden): GroupDetail {
        $group = $this->changes->change($groupId, function () use ($groupId, $name, $resultsHidden): void {
            if ($name !== null) {
                $this->rename($groupId, $name);
            }
            if ($resultsHidden !== null) {
                $this->repository->updateState($groupId, ['results_hidden' => (int) $resultsHidden]);
            }
        });
        if ($resultsHidden !== null) {
            if ($resultsHidden) {
                // Its announced ranking goes with it, and a game of it announced before is hidden again
                if (($this->announcement->last()['group'] ?? null) === $groupId) {
                    $this->announcement->clear();
                }
                $this->hiding->forgetAnnounced(array_column($group->gamesPlayed, 'code'));
            }
            $this->events->trigger('gate-reload', ['type' => 'results-hiding', 'time' => time()]);
        }

        return $group;
    }

    /** Inside {@see GroupChanges::change()} */
    public function rename(int $groupId, string $name): void {
        $this->mirror->rename($groupId, $name);
    }

    public function setArchived(int $groupId, bool $archived): GroupDetail {
        $group = $this->changes->change($groupId, fn () => $this->mirror->setActive($groupId, ! $archived));
        if ($archived) {
            $this->tablets->takeBackGroup($groupId);
        }

        return $group;
    }

    /**
     * "Vyhlásit pořadí skupiny": the group's ranking on the gate, and its results are hidden no longer. The gate's own
     * switch stays as it is: the ranking is shown all the same, because it was asked for by hand.
     *
     * @throws GroupError When the group has no result yet
     */
    public function announce(int $groupId): GroupDetail {
        $this->changes->open($groupId);
        if ($this->details->detail($groupId)->ranking->people === []) {
            throw GroupError::conflict('no-results', lang('Skupina zatím nemá žádné výsledky.', context: 'groups'));
        }
        // The ranking is on first: a gate that reloads while the hiding ends must not show the last game in between
        $this->announcement->show($groupId);
        $group = $this->update($groupId, null, false);
        $this->events->trigger('gate-reload', ['type' => 'group-results', 'group' => $groupId, 'time' => time()]);

        return $group;
    }

    /**
     * The game a console's code names. A game read as loaded may have started meanwhile: it is the playing one then.
     *
     * @return array{game:CurrentGame,group:int|null,vests:array<int,int>,teams:array<int,int>}|null
     */
    private function onConsole(string $code): ?array {
        $games = $this->details->currentGames(forNewGroup: true);
        $codes = [$code];
        if (str_ends_with($code, '-loaded')) {
            $codes[] = substr($code, 0, -strlen('loaded')) . 'playing';
        }
        foreach ($codes as $wanted) {
            foreach ($games as $current) {
                if ($current['game']->code === $wanted) {
                    return $current;
                }
            }
        }

        return null;
    }

    /**
     * @param Closure(): int $create
     */
    private function created(Closure $create): GroupDetail {
        [$id, $revision] = $this->changes->transaction(function () use ($create): array {
            $id = $create();
            return [$id, $this->repository->touch($id)];
        });
        $this->changes->publish($id, $revision);

        return $this->details->detail($id);
    }

    /**
     * @param array{game:CurrentGame,group:int|null,vests:array<int,int>,teams:array<int,int>} $current
     */
    private function fromCurrent(?string $name, array $current): GroupDetail {
        $game = $current['game'];
        if ($current['group'] !== null) {
            throw self::hasGroup($current['group']);
        }

        // Beside no other write of games: a second window making a group of this game, or the import of its result
        [$id, $revision] = $this->changes->games(function () use ($name, $game): array {
            if ($game->loadId !== null) {
                $recorded = $this->repository->loads([$game->loadId])[$game->loadId] ?? null;
                if ($recorded !== null) {
                    throw self::hasGroup((int) $recorded->group_id);
                }
            }
            $id = $this->mirror->create($name ?? self::defaultName());
            $players = array_values(array_filter($game->players, static fn (array $player) => trim($player['name']) !== ''));
            [$members, $teams] = $this->addSides(
                $id,
                array_map(
                    static fn (array $player) => [
                        'name'  => mb_substr(trim($player['name']), 0, 50),
                        'code'  => $player['code'],
                        'vest'  => $player['vest'],
                        'color' => $game->solo ? null : $player['color'],
                    ],
                    $players,
                ),
                $game->teams,
            );
            // The import of its result finds the group and the people by the load
            if ($game->loadId !== null) {
                $teamVests = [];
                foreach ($game->players as $player) {
                    if ($player['color'] !== null && isset($teams[$player['color']])) {
                        $teamVests[$teams[$player['color']]][] = $player['vest'];
                    }
                }
                $this->repository->recordLoad($game->loadId, $id, $members, $teamVests);
            }
            return [$id, $this->repository->touch($id)];
        });
        $this->changes->publish($id, $revision);

        return $this->details->detail($id);
    }

    /**
     * @param list<FormPlayer>  $players
     * @param array<int,string> $teamNames By colour
     *
     * @return array{array<int,int>,array<int,int>} The person of each vest and the team of each colour
     */
    private function addSides(int $groupId, array $players, array $teamNames): array {
        // Two vests are two people, also when one account is named on both: it is the first one's
        $accounts = [];
        foreach ($players as $i => $player) {
            if ($player['code'] === null) {
                continue;
            }
            if (isset($accounts[$player['code']])) {
                $players[$i]['code'] = null;
            }
            $accounts[$player['code']] = true;
        }
        $ids = $this->people->add(
            $groupId,
            array_map(
                static fn (array $player) => [
                    'name'          => $player['name'],
                    'code'          => $player['code'],
                    'label'         => null,
                    'stars'         => null,
                    'preferredVest' => null,
                    'teamId'        => null,
                    'addedBy'       => 'staff',
                ],
                $players,
            ),
            // Two people of one name in one game are two
            'new',
        );

        $vests = [];
        $sides = [];
        foreach ($players as $i => $player) {
            if ($player['vest'] !== null) {
                $vests[$player['vest']] = $ids[$i];
            }
            if ($player['color'] !== null) {
                $sides[$player['color']][] = $ids[$i];
            }
        }
        $teams = [];
        foreach ($sides as $color => $people) {
            $teams[$color] = $this->teams->add($groupId, $teamNames[$color] ?? null, $color, array_values(array_unique($people)));
        }

        return [$vests, $teams];
    }

    private static function hasGroup(int $groupId): GroupError {
        return GroupError::conflict('has-group', lang('Hra už do skupiny patří.', context: 'groups'), ['groupId' => $groupId]);
    }

    private static function defaultName(): string {
        return mb_substr(lang('Skupina %s', format: [date('d.m.Y H:i')]), 0, 50);
    }
}
