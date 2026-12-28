<?php

declare(strict_types=1);

namespace App\Groups\Http;

use App\Groups\Application\GroupChanges;
use App\Groups\Application\Queue;
use Closure;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;

class QueueController extends GroupController
{
    public function __construct(
        private readonly GroupChanges $changes,
        private readonly Queue        $queue,
    ) {
    }

    public function add(int $groupId, Request $request): ResponseInterface {
        return $this->change($groupId, function () use ($groupId, $request): void {
            $input = $this->input($request);
            $this->queue->add(
                $groupId,
                $input->choice('origin', ['teams', 'people', 'rotation']),
                $input->bool('solo'),
                $input->sides(),
                $input->choice('addedBy', ['staff', 'tablet', 'phone']),
                $input->bool('first'),
            );
        });
    }

    public function generate(int $groupId, Request $request): ResponseInterface {
        return $this->change($groupId, function () use ($groupId, $request): void {
            $input = $this->input($request);
            $this->queue->generate(
                $groupId,
                $input->requiredInt('size', 1, 100),
                $input->int('games', 1, 20) ?? 1,
                $input->bool('solo'),
                $input->bool('fair'),
                only: $input->ids('people'),
            );
        });
    }

    public function reorder(int $groupId, Request $request): ResponseInterface {
        return $this->change($groupId, fn () => $this->queue->reorder($groupId, $this->input($request)->ids('order')));
    }

    public function update(int $groupId, int $itemId, Request $request): ResponseInterface {
        return $this->change($groupId, fn () => $this->queue->update($groupId, $itemId, $this->input($request)->sides()));
    }

    public function delete(int $groupId, int $itemId): ResponseInterface {
        return $this->change($groupId, fn () => $this->queue->delete($groupId, $itemId));
    }

    /**
     * @param Closure(): void $write
     */
    private function change(int $groupId, Closure $write): ResponseInterface {
        return $this->answer(fn () => $this->changes->change($groupId, static fn () => $write()));
    }
}
