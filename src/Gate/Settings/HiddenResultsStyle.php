<?php

declare(strict_types=1);

namespace App\Gate\Settings;

/** The screen a gate shows instead of hidden results. */
enum HiddenResultsStyle: string
{
    /** Results whose numbers never stop changing; after a while the message comes over them. */
    case REVEAL     = 'reveal';
    /** The same results with the message beside them from the start. */
    case MESSAGE    = 'message';
    /** A podium with question marks. */
    case PODIUM     = 'podium';
    /** The results screen of the game with everything blacked out, stamped top secret. */
    case CLASSIFIED = 'classified';

    /** Whether the screen is today's results, in a random order with numbers that never settle. */
    public function animatesResults(): bool {
        return $this === self::REVEAL || $this === self::MESSAGE;
    }

    public function getReadableName(): string {
        return match ($this) {
            self::REVEAL     => lang('Měnící se čísla, po chvíli zpráva', domain: 'gate', context: 'settings.hidden'),
            self::MESSAGE    => lang('Měnící se čísla se zprávou hned', domain: 'gate', context: 'settings.hidden'),
            self::PODIUM     => lang('Stupně vítězů s otazníky', domain: 'gate', context: 'settings.hidden'),
            self::CLASSIFIED => lang('Přísně tajné', domain: 'gate', context: 'settings.hidden'),
        };
    }
}
