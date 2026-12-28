<?php

declare(strict_types=1);

namespace App\Groups\Http;

use App\Groups\Application\GroupChanges;
use App\Groups\Application\GroupError;
use App\Groups\Application\Teams;
use App\Groups\Domain\DivideWho;
use App\Groups\Infrastructure\DivisionJournal;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;

class TeamsController extends GroupController
{
    public function __construct(
        private readonly GroupChanges    $changes,
        private readonly Teams           $teams,
        private readonly DivisionJournal $divisions,
    ) {
    }

    public function add(int $groupId, Request $request): ResponseInterface {
        return $this->answer(function () use ($groupId, $request) {
            $input = $this->input($request);
            $name = $input->text('name', 50);
            $color = $input->int('color', 0, 15);
            $people = $input->ids('people');
            $first = $input->bool('first');

            return $this->changes->change($groupId, fn () => $this->teams->add($groupId, $name, $color, $people, $first));
        });
    }

    public function update(int $groupId, int $teamId, Request $request): ResponseInterface {
        return $this->answer(function () use ($groupId, $teamId, $request) {
            $input = $this->input($request);
            $changes = [];
            if (($name = $input->text('name', 50)) !== null) {
                $changes['name'] = $name;
            }
            if (($color = $input->int('color', 0, 15)) !== null) {
                $changes['color'] = $color;
            }
            if ($input->has('paused')) {
                $changes['paused'] = $input->bool('paused');
            }
            if ($input->has('people')) {
                $changes['people'] = $input->ids('people');
            }

            return $this->changes->change($groupId, fn () => $this->teams->update($groupId, $teamId, $changes));
        });
    }

    public function delete(int $groupId, int $teamId): ResponseInterface {
        return $this->answer(fn () => $this->changes->change($groupId, fn () => $this->teams->delete($groupId, $teamId)));
    }

    public function divide(int $groupId, Request $request): ResponseInterface {
        return $this->answer(function () use ($groupId, $request): array {
            $input = $this->input($request);
            $who = DivideWho::from($input->choice('who', ['all', 'free']));
            $size = $input->requiredInt('size', 1, 100);
            $fill = $input->bool('fill');
            $create = $input->bool('create');
            $fair = $input->bool('fair');

            if ($input->bool('dryRun')) {
                $this->changes->open($groupId);
                return ['plan' => $this->teams->describe($groupId, $this->teams->plan($groupId, $who, $size, $fill, $create, $fair))];
            }

            $described = $undo = null;
            $group = $this->changes->change(
                $groupId,
                function () use ($groupId, $who, $size, $fill, $create, $fair, &$described, &$undo): void {
                    $before = $this->divisions->capture($groupId);
                    $described = $this->teams->divide($groupId, $this->teams->plan($groupId, $who, $size, $fill, $create, $fair));
                    $undo = $this->divisions->record($groupId, $before);
                },
            );

            return ['plan' => $described, 'group' => $group, 'undo' => $undo];
        });
    }

    public function undoDivide(int $groupId, Request $request): ResponseInterface {
        return $this->answer(function () use ($groupId, $request) {
            $undo = $this->input($request)->text('undo', 40) ?? throw GroupError::notFound();

            return $this->changes->change($groupId, fn () => $this->teams->undoDivision($groupId, $undo));
        });
    }
}
