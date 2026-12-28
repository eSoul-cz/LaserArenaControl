<?php

declare(strict_types=1);

namespace App\Groups\Http;

use App\Core\Info;
use App\Groups\Application\GroupChanges;
use App\Groups\Application\GroupDetails;
use App\Groups\Application\GroupError;
use App\Groups\Application\Groups;
use App\Groups\Application\OperatorWins;
use App\Groups\Application\People;
use App\Groups\Application\PhoneJoin;
use App\Groups\Application\Queue;
use App\Groups\Application\Tablet\TabletGameLink;
use App\Groups\Application\Tablet\TabletGroup;
use App\Groups\Application\TabletAccounts;
use App\Groups\Application\Tablets;
use App\Groups\Application\Teams;
use App\Groups\Application\View\GroupDetail;
use App\Groups\Application\View\GroupGame;
use App\Groups\Domain\DivideWho;
use Closure;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\Writer\SvgWriter;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;

/**
 * The group on a customers' tablet (G-36): read and changed only with the token the operator's sending gave. No request
 * names a group, nothing here touches payments, vests or a console, and everything it answers with is an object of
 * Application/Tablet.
 */
class TabletGroupController extends GroupController
{
    /** A shown name with its distinction is longer than a typed one */
    private const int SHOWN_NAME = 80;

    public function __construct(
        private readonly Tablets        $tablets,
        private readonly GroupChanges   $changes,
        private readonly GroupDetails   $details,
        private readonly Groups         $groups,
        private readonly People         $people,
        private readonly Teams          $teams,
        private readonly Queue          $queue,
        private readonly OperatorWins   $operator,
        private readonly TabletAccounts $accounts,
        private readonly PhoneJoin      $phones,
    ) {
    }

    public function show(Request $request): ResponseInterface {
        return $this->tablet($request, fn (int $groupId) => $this->details->detail($groupId));
    }

    /** Registered players while a name is typed */
    public function players(Request $request): ResponseInterface {
        return $this->answer(function () use ($request): array {
            $this->token($request);
            $search = $request->getGet('search', '');

            return $this->accounts->search($this->header($request), is_string($search) ? $search : '');
        });
    }

    public function rename(Request $request): ResponseInterface {
        return $this->write($request, function (int $groupId, Input $input): void {
            $name = $input->text('name', 50) ?? throw GroupError::invalid(lang('Zadejte název skupiny.', context: 'groups'));
            $this->operator->name($groupId, $input->text('was', 50) ?? '');
            $this->groups->rename($groupId, $name);
        });
    }

    public function addPeople(Request $request): ResponseInterface {
        return $this->tablet($request, function (int $groupId) use ($request): GroupDetail {
            $input = $this->input($request);
            $token = $this->header($request);
            // A tablet is given no code of an account: it sends back the reference its search gave
            $people = $input->people(function (Input $person) use ($token): ?string {
                $account = $person->text('account', 200);

                return $account === null ? null : $this->accounts->code($token, $account);
            });
            // Before the write: LaserLiga may be asked, and the group is not to wait for it
            foreach ($people as $person) {
                if ($person['code'] !== null) {
                    $this->accounts->keep($person['code']);
                }
            }
            // Who adds from a tablet is the tablet; who plays free is the operator's word
            $people = array_map(static fn (array $person): array => ['addedBy' => 'tablet'] + $person, $people);

            return $this->changes->change($groupId, fn () => $this->people->add(
                $groupId,
                $people,
                $input->choice('sameName', ['ask', 'same', 'new']),
                // Who is there already may have been set up by the operator
                keepTheirs: true,
            ));
        });
    }

    public function updatePerson(int $personId, Request $request): ResponseInterface {
        return $this->write($request, function (int $groupId, Input $input) use ($personId): void {
            $was = $input->object('was');
            $changes = [];
            $seen = [];
            if ($input->has('name')) {
                // How long it may be depends on the account the person keeps: People checks
                $changes['name'] = $input->name('name', true);
                $seen['name'] = $was->text('name', self::SHOWN_NAME);
            }
            foreach (['stars' => 6, 'preferredVest' => 255, 'teamId' => PHP_INT_MAX] as $field => $max) {
                if ($input->has($field)) {
                    $changes[$field] = $input->int($field, 1, $max);
                    $seen[$field] = $was->int($field, 1, $max);
                }
            }
            if ($input->has('paused')) {
                $changes['paused'] = $input->bool('paused');
                $seen['paused'] = $was->bool('paused');
            }
            $this->operator->person($groupId, $personId, $changes, array_intersect_key($seen, $was->keys()));
            // A name typed on a tablet is the whole name: a distinction would stay beside it
            $this->people->update($groupId, $personId, isset($changes['name']) ? $changes + ['label' => null] : $changes);
        });
    }

    public function deletePerson(int $personId, Request $request): ResponseInterface {
        return $this->write($request, function (int $groupId, Input $input) use ($personId): void {
            $was = $input->object('was');
            $this->operator->removedPerson($groupId, $personId, [
                'name'          => $was->text('name', self::SHOWN_NAME) ?? '',
                'stars'         => $was->int('stars', 1, 6),
                'preferredVest' => $was->int('preferredVest', 1, 255),
                'paused'        => $was->bool('paused'),
                'teamId'        => $was->int('teamId'),
            ]);
            try {
                $this->people->delete($groupId, $personId);
            } catch (GroupError $e) {
                // Money is not the tablet's to hear of
                throw $e->reason === 'has-payments'
                    ? GroupError::conflict('staff', lang('Tohle upraví jen obsluha.', context: 'groups'))
                    : $e;
            }
        });
    }

    public function addTeam(Request $request): ResponseInterface {
        return $this->write($request, function (int $groupId, Input $input): void {
            $people = $input->ids('people');
            if ($people !== []) {
                $was = [];
                foreach ($input->items('was', 200) as $person) {
                    $was[$person->requiredInt('id')] = $person->int('teamId');
                }
                array_diff($people, array_keys($was)) === []
                    || throw GroupError::invalid(lang('Neplatná hodnota: %s', context: 'groups', format: ['was']));
                $this->operator->membership($groupId, $was);
            }
            $this->teams->add($groupId, $input->text('name', 50), $input->int('color', 0, 15), $people);
        });
    }

    public function updateTeam(int $teamId, Request $request): ResponseInterface {
        return $this->write($request, function (int $groupId, Input $input) use ($teamId): void {
            $was = $input->object('was');
            $changes = [];
            $seen = [];
            if (($name = $input->text('name', 50)) !== null) {
                $changes['name'] = $name;
                $seen['name'] = $was->text('name', 50);
            }
            if (($color = $input->int('color', 0, 15)) !== null) {
                $changes['color'] = $color;
                $seen['color'] = $was->int('color', 0, 15);
            }
            if ($input->has('paused')) {
                $changes['paused'] = $input->bool('paused');
                $seen['paused'] = $was->bool('paused');
            }
            $this->operator->team($groupId, $teamId, $changes, array_intersect_key($seen, $was->keys()));
            $this->teams->update($groupId, $teamId, $changes);
        });
    }

    public function deleteTeam(int $teamId, Request $request): ResponseInterface {
        return $this->write($request, function (int $groupId, Input $input) use ($teamId): void {
            $was = $input->object('was');
            $this->operator->removedTeam($groupId, $teamId, $was->text('name', 50) ?? '', $was->ids('people'));
            $this->teams->delete($groupId, $teamId);
        });
    }

    public function divide(Request $request): ResponseInterface {
        return $this->write($request, function (int $groupId, Input $input): void {
            $was = [];
            foreach ($input->items('was', 100) as $team) {
                $was[$team->requiredInt('id')] = $team->ids('people');
            }
            $this->operator->division($groupId, $was);
            $this->teams->divide($groupId, $this->teams->plan(
                $groupId,
                DivideWho::from($input->choice('who', ['all', 'free'])),
                $input->requiredInt('size', 1, 100),
                $input->bool('fill'),
                $input->bool('create'),
                $input->bool('fair'),
            ));
        });
    }

    public function queue(Request $request): ResponseInterface {
        return $this->write($request, function (int $groupId, Input $input): void {
            $this->queue->add(
                $groupId,
                $input->choice('origin', ['teams', 'people', 'rotation']),
                $input->bool('solo'),
                $input->sides(),
                'tablet',
            );
        });
    }

    public function generate(Request $request): ResponseInterface {
        return $this->write($request, function (int $groupId, Input $input): void {
            $this->queue->generate(
                $groupId,
                $input->requiredInt('size', 1, 100),
                $input->int('games', 1, 20) ?? 1,
                $input->bool('solo'),
                $input->bool('fair'),
                'tablet',
                $input->ids('people'),
            );
        });
    }

    public function unqueue(int $itemId, Request $request): ResponseInterface {
        return $this->write($request, function (int $groupId) use ($itemId): void {
            $this->operator->removable($groupId, $itemId);
            $this->queue->delete($groupId, $itemId);
        });
    }

    /** The code for phones, as the drawer's (G-61) */
    public function join(Request $request): ResponseInterface {
        return $this->answer(fn () => PhoneCode::of($this->phones->open($this->token($request))));
    }

    /**
     * LaserLiga's page of one of the group's games, with its QR code (G-67).
     *
     * @param non-empty-string $code
     */
    public function game(string $code, Request $request): ResponseInterface {
        return $this->answer(function () use ($code, $request): TabletGameLink {
            $games = $this->details->detail($this->token($request))->gamesPlayed;
            array_any($games, static fn (GroupGame $game) => $game->code === $code && $game->state === 'finished')
                || throw GroupError::notFound();
            $url = trailingSlashIt(Info::get('liga_api_url', 'https://laserliga.cz')) . 'g/' . $code;

            return new TabletGameLink(
                $url,
                new Builder(writer: new SvgWriter(), data: $url, encoding: new Encoding('UTF-8'))->build()->getString(),
            );
        });
    }

    /** A refusal of a tablet names only what the tablet asks about */
    protected function answer(Closure $action): ResponseInterface {
        return parent::answer(static function () use ($action): mixed {
            try {
                return $action();
            } catch (GroupError $e) {
                throw $e->only(...($e->reason === 'same-name' ? ['existing', 'suggestion'] : []));
            }
        });
    }

    private function header(Request $request): string {
        return $request->getHeaderLine('X-Tablet-Token');
    }

    private function token(Request $request): int {
        return $this->tablets->group($this->header($request));
    }

    /**
     * @param Closure(int $groupId): GroupDetail $action
     */
    private function tablet(Request $request, Closure $action): ResponseInterface {
        return $this->answer(fn () => TabletGroup::of($action($this->token($request))));
    }

    /**
     * @param Closure(int $groupId, Input $input): void $write Runs inside the group's transaction
     */
    private function write(Request $request, Closure $write): ResponseInterface {
        return $this->tablet($request, function (int $groupId) use ($request, $write): GroupDetail {
            $input = $this->input($request);

            return $this->changes->change($groupId, static fn () => $write($groupId, $input));
        });
    }
}
