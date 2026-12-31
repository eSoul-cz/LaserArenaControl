<?php

declare(strict_types=1);

namespace App\Groups\Http;

use App\Groups\Application\GroupChanges;
use App\Groups\Application\GroupDetails;
use App\Groups\Application\GroupError;
use App\Groups\Application\GroupHiding;
use App\Groups\Application\Groups;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;

class GroupsController extends GroupController
{
    public function __construct(
        private readonly Groups       $groups,
        private readonly GroupDetails $details,
        private readonly GroupChanges $changes,
        private readonly GroupHiding  $hiding,
    ) {
    }

    public function list(Request $request): ResponseInterface {
        return $this->answer(function () use ($request): array {
            $query = new Input(['state' => $request->getGet('state'), 'search' => $request->getGet('search'), 'page' => $request->getGet('page')]);

            return $this->details->list(
                $query->choice('state', ['active', 'archived']) === 'active',
                $query->text('search', 50) ?? '',
                $query->int('page', 0, 100_000) ?? 0,
            );
        });
    }

    /** The game on a console of the system, named by its number or its type: what a group can be made from */
    public function running(Request $request): ResponseInterface {
        return $this->answer(function () use ($request): array {
            $system = $request->getGet('system');

            return $this->details->runningOn(is_scalar($system) ? (string) $system : '');
        });
    }

    public function hidden(): ResponseInterface {
        return $this->answer(fn (): array => $this->details->hidden() + ['lingering' => $this->hiding->lingering()]);
    }

    public function create(Request $request): ResponseInterface {
        return $this->answer(function () use ($request) {
            $input = $this->input($request);
            $name = $input->text('name', 50);
            if ($input->has('fromGame')) {
                return $this->groups->createFromGame($name, $input->text('fromGame', 30) ?? throw GroupError::notFound());
            }
            if ($input->has('fromPlayers')) {
                return $this->groups->createFromPlayers(
                    $name,
                    array_map(
                        static function (Input $player): array {
                            $code = $player->text('code', 20);
                            return [
                                'name'  => $player->name('name', $code !== null),
                                'code'  => $code,
                                'vest'  => $player->int('vest', 1, 255),
                                'color' => $player->int('color', 0, 15),
                            ];
                        },
                        $input->items('fromPlayers', 100),
                    ),
                );
            }

            return $this->groups->create($name);
        });
    }

    /**
     * The group, taken over when it was not a session group yet. With `peek` (a group only named in the form, not opened)
     * nothing is taken over: an answer without content when it is none.
     */
    public function detail(int $groupId, Request $request): ResponseInterface {
        if (($request->getQueryParams()['peek'] ?? null) === '1' && ! $this->details->taken($groupId)) {
            return $this->respond('', 204);
        }

        return $this->answer(function () use ($groupId) {
            $this->changes->open($groupId);
            return $this->details->detail($groupId);
        });
    }

    public function update(int $groupId, Request $request): ResponseInterface {
        return $this->answer(function () use ($groupId, $request) {
            $input = $this->input($request);
            return $this->groups->update(
                $groupId,
                $input->has('name') ? $input->text('name', 50) ?? throw GroupError::invalid(lang('Zadejte název skupiny.', context: 'groups')) : null,
                $input->has('resultsHidden') ? $input->bool('resultsHidden') : null,
            );
        });
    }

    public function announce(int $groupId): ResponseInterface {
        return $this->answer(fn () => $this->groups->announce($groupId));
    }

    public function archive(int $groupId): ResponseInterface {
        return $this->answer(fn () => $this->groups->setArchived($groupId, true));
    }

    public function restore(int $groupId): ResponseInterface {
        return $this->answer(fn () => $this->groups->setArchived($groupId, false));
    }
}
