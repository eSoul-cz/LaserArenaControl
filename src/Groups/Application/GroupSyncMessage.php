<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Groups\Domain\RankedPerson;
use App\Groups\Domain\RankedTeam;
use App\Groups\Infrastructure\GroupRepository;
use Lsr\LgDomain\Contract\V2\GameLinks as GameMembers;
use Lsr\LgDomain\Contract\V2\GameSide;
use Lsr\LgDomain\Contract\V2\GameVest;
use Lsr\LgDomain\Contract\V2\GroupTeam;
use Lsr\LgDomain\Contract\V2\PersonStanding;
use Lsr\LgDomain\Contract\V2\RankingDocument;
use Lsr\LgDomain\Contract\V2\SessionGroupDocument;
use Lsr\LgDomain\Contract\V2\TeamStanding;
use Lsr\LgDomain\Group\RosterMember;
use Lsr\LgDomain\Group\SessionGroup;

/**
 * A group as LaserLiga gets it: its people, teams and stored games, and the ranking LAC itself shows and prints.
 *
 * What is not named here does not leave the arena: no payment, price group or reservation, and nothing of what the staff
 * notes about a person (stars, preferred vest, free, paused, who added them), of the queue, the tablets or the codes to
 * join.
 */
final readonly class GroupSyncMessage
{
    public function __construct(private GroupDetails $details, private GroupRepository $repository) {
    }

    /**
     * @throws GroupError When there is no such session group
     */
    public function of(int $groupId): SessionGroupDocument {
        $detail = $this->details->detail($groupId);
        $row = $this->repository->find($groupId) ?? throw GroupError::notFound();
        $group = new SessionGroup($detail->name, $row->createdAt, active: $detail->state === 'active');
        $group->assignId($groupId);

        $accounts = [];
        foreach ($detail->persons as $person) {
            $code = $person->code;
            // The contract has one person of an account in a group
            if ($code !== null) {
                $account = mb_strtolower($code);
                $code = isset($accounts[$account]) ? null : $code;
                $accounts[$account] = true;
            }
            $member = new RosterMember($person->displayName, $code);
            $member->assignId($person->id);
            $group->restore($member);
        }

        $games = [];
        foreach ($detail->gamesPlayed as $game) {
            // A loaded or running game is no result yet
            if ($game->state !== 'finished') {
                continue;
            }
            $members = [];
            foreach ($game->players as $player) {
                if ($player->personId !== null) {
                    $members[$player->vest] = $player->personId;
                }
            }
            $games[] = new GameMembers($game->code, $members);
        }

        $teams = [];
        foreach ($detail->teams as $team) {
            $teams[] = new GroupTeam($team->id, $team->name, $team->color, $team->people, $team->retired);
        }

        return new SessionGroupDocument(
            $group,
            $games,
            $teams,
            new RankingDocument(
                array_map(
                    static fn (RankedPerson $line) => new PersonStanding(
                        $line->place,
                        $line->personId,
                        $line->name,
                        $line->skill,
                        $line->games,
                        array_map(static fn (array $vest) => new GameVest($vest['code'], $vest['vest']), $line->vests),
                    ),
                    $detail->ranking->people,
                ),
                array_map(
                    static fn (RankedTeam $line) => new TeamStanding(
                        $line->place,
                        $line->teamId,
                        $line->name,
                        $line->color,
                        $line->people,
                        $line->points,
                        $line->wins,
                        $line->draws,
                        $line->losses,
                        $line->score,
                        $line->games,
                        array_map(static fn (array $side) => new GameSide($side['code'], $side['color']), $line->sides),
                    ),
                    $detail->ranking->teams,
                ),
            ),
        );
    }
}
