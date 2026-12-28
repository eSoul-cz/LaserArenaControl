<?php

declare(strict_types=1);

namespace App\Groups\Http;

use App\Groups\Application\GroupChanges;
use App\Groups\Application\People;
use Closure;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;

class PeopleController extends GroupController
{
    public function __construct(
        private readonly GroupChanges $changes,
        private readonly People       $people,
    ) {
    }

    public function add(int $groupId, Request $request): ResponseInterface {
        return $this->change($groupId, function () use ($groupId, $request): void {
            $input = $this->input($request);
            $people = array_map(
                static function (Input $person): array {
                    $code = $person->text('code', 20);
                    return [
                        'name'          => $person->name('name', $code !== null),
                        'code'          => $code,
                        'label'         => $person->text('label', 20),
                        'stars'         => $person->int('stars', 1, 6),
                        'preferredVest' => $person->int('preferredVest', 1, 255),
                        'teamId'        => $person->int('teamId'),
                        'addedBy'       => $person->choice('addedBy', ['staff', 'tablet', 'phone']),
                    ];
                },
                $input->items('people', 200),
            );
            $this->people->add($groupId, $people, $input->choice('sameName', ['ask', 'same', 'new']));
        });
    }

    public function update(int $groupId, int $personId, Request $request): ResponseInterface {
        return $this->change($groupId, function () use ($groupId, $personId, $request): void {
            $input = $this->input($request);
            $changes = [];
            $code = $input->has('code') ? $input->text('code', 20) : null;
            if ($input->has('name')) {
                // How long it may be depends on the account the person keeps: People checks
                $changes['name'] = $input->name('name', true);
            }
            if ($input->has('code')) {
                $changes['code'] = $code;
            }
            if ($input->has('label')) {
                $changes['label'] = $input->text('label', 20);
            }
            if ($input->has('stars')) {
                $changes['stars'] = $input->int('stars', 1, 6);
            }
            if ($input->has('preferredVest')) {
                $changes['preferredVest'] = $input->int('preferredVest', 1, 255);
            }
            foreach (['paused', 'free'] as $flag) {
                if ($input->has($flag)) {
                    $changes[$flag] = $input->bool($flag);
                }
            }
            if ($input->has('teamId')) {
                $changes['teamId'] = $input->int('teamId');
            }
            $this->people->update($groupId, $personId, $changes);
        });
    }

    public function delete(int $groupId, int $personId): ResponseInterface {
        return $this->change($groupId, fn () => $this->people->delete($groupId, $personId));
    }

    /** The answer is the group with `undo`, what takes the merge back */
    public function merge(int $groupId, int $personId, Request $request): ResponseInterface {
        return $this->answer(function () use ($groupId, $personId, $request): array {
            $into = $this->input($request)->requiredInt('into');
            $undo = '';
            $group = $this->changes->change($groupId, function () use ($groupId, $personId, $into, &$undo): void {
                $undo = $this->people->merge($groupId, $personId, $into);
            }, games: true);

            return [...get_object_vars($group), 'undo' => $undo];
        });
    }

    /** It writes the links of stored games, as the merge did */
    public function unmerge(int $groupId, Request $request): ResponseInterface {
        return $this->answer(fn () => $this->changes->change(
            $groupId,
            fn () => $this->people->unmerge($groupId, $this->input($request)->text('undo', 32) ?? ''),
            games: true,
        ));
    }

    public function distinct(int $groupId, int $personId, Request $request): ResponseInterface {
        return $this->change($groupId, fn () => $this->people->distinct($groupId, $personId, $this->input($request)->requiredInt('from')));
    }

    /**
     * @param Closure(): void $write
     */
    private function change(int $groupId, Closure $write): ResponseInterface {
        return $this->answer(fn () => $this->changes->change($groupId, static fn () => $write()));
    }
}
