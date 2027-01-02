<?php

declare(strict_types=1);

namespace App\Modes;

/**
 * What one write does to a console, decided from the reading of the console taken for it. A preview says the same of a
 * reading that was not kept, and is never sent.
 */
final readonly class StylePlan
{
    /**
     * @param ?int                                                                                      $reading   The kept reading it was decided from; null for a preview
     * @param list<array{title: string, code: string, preset: ?string, settings: array<string, string>}> $styles    To send
     * @param list<string>                                                                              $remove    Titles to send as deleted; never one of `$styles`
     * @param list<string>                                                                              $add       Titles of `$styles` the console does not hold
     * @param list<string>                                                                              $change    Titles of `$styles` it holds with other values
     * @param list<array{title: string, code: ?string, preset: ?string, reason: 'own'|'tournament'|'partial'|'changed'|'media'}> $untouched
     *        Styles of the console this write leaves as they are although a mode or a person's decision names their title
     *        (`code` is the mode LAC therefore does not write): `own` somebody's style nobody said to replace,
     *        `tournament`, `partial` (the reading could not put it back), `changed` since the decision was made, `media`
     *        (LAC's style no mode gives any more, with music, effects or DMX somebody added: deleted only by decision)
     * @param array<string, array{title: string, code: string, preset: ?string, settings: array<string, string>}> $held
     *        The styles the reading showed as LAC's, by lower-case title
     */
    public function __construct(
        public ?int  $reading,
        public array $styles,
        public array $remove,
        public array $add,
        public array $change,
        public array $untouched,
        public array $held,
    ) {
    }

    public function changesNothing(): bool {
        return $this->add === [] && $this->change === [] && $this->remove === [];
    }

    /** Styles are added and deleted only with the console closed; values are written while it stands ready */
    public function needsClosedConsole(): bool {
        return $this->add !== [] || $this->remove !== [];
    }
}
