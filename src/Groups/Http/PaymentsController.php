<?php

declare(strict_types=1);

namespace App\Groups\Http;

use App\Groups\Application\GroupChanges;
use App\Groups\Application\GroupError;
use App\Groups\Application\Paying;
use App\Groups\Domain\PaymentCell;
use Closure;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;

class PaymentsController extends GroupController
{
    public function __construct(
        private readonly GroupChanges $changes,
        private readonly Paying       $paying,
    ) {
    }

    /**
     * One of `cells`, `person`, `game` or `everybody`. The answer is the group with `undo`, what takes the click back.
     */
    public function pay(int $groupId, Request $request): ResponseInterface {
        return $this->answer(function () use ($groupId, $request): array {
            $input = $this->input($request);
            $pay = match (true) {
                $input->has('cells') => $this->cells($groupId, $input),
                $input->has('person') => fn () => $this->paying->person($groupId, $input->requiredInt('person')),
                $input->has('game') => fn () => $this->paying->game(
                    $groupId,
                    $input->text('game', 30) ?? throw GroupError::notFound(),
                ),
                $input->has('everybody') => fn () => $this->paying->everybody($groupId, $input->requiredInt('everybody', 1, 100)),
                default => throw GroupError::invalid(lang('Neplatné označení zaplacených her.', context: 'groups')),
            };
            $undo = '';
            $group = $this->changes->change($groupId, static function () use ($pay, &$undo): void {
                $undo = $pay();
            });

            return [...get_object_vars($group), 'undo' => $undo];
        });
    }

    public function undo(int $groupId, Request $request): ResponseInterface {
        return $this->answer(function () use ($groupId, $request) {
            $undo = $this->input($request)->text('undo', 100_000) ?? '';

            return $this->changes->change($groupId, fn () => $this->paying->undo($groupId, $undo));
        });
    }

    /**
     * @return Closure(): string
     */
    private function cells(int $groupId, Input $input): Closure {
        $cells = array_map(
            static fn (Input $cell) => new PaymentCell(
                $cell->requiredInt('personId'),
                $cell->text('code', 30) ?? throw GroupError::notFound(),
                $cell->bool('paid'),
            ),
            $input->items('cells', 2000),
        );

        return fn () => $this->paying->cells($groupId, $cells);
    }
}
