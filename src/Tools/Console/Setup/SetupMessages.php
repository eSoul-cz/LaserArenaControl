<?php

declare(strict_types=1);

namespace App\Tools\Console\Setup;

/**
 * What the staff read when a run did not end well: what happened, why as far as LAC knows, and what to do.
 */
final class SetupMessages
{
    private const string DOMAIN = 'gameLoad';

    /**
     * @param ?string $settings What became of the style; null for a load without settings
     * @param string  $code     Of the reply (`busy`, `console`, `unsupported`, `timeout`…) or `offline`, `noProgram`,
     *                          `noSettings`, `waited`, `cancelled`, `replaced`
     */
    public static function failure(?string $settings, string $code): string {
        if ($code === 'cancelled') {
            return lang('Načtení hry bylo zrušeno dřív, než se dostalo do konzole.', domain: self::DOMAIN);
        }
        if ($code === 'replaced') {
            return lang('Tahle hra se do konzole nenačte, nahradila ji novější.', domain: self::DOMAIN);
        }

        return match ($settings) {
            'notWritten'  => lang('Nastavení hry se do konzole nezapsalo a hra se nenačetla.', domain: self::DOMAIN)
                             . ' ' . self::why($code),
            'unconfirmed' => lang('Není jisté, jestli si konzole nové nastavení načetla.', domain: self::DOMAIN)
                             . ' ' . lang('Zkontrolujte na konzoli, že v ní není otevřené okno ani načtená hra, a zkuste to znovu.', domain: self::DOMAIN),
            'written'     => lang('Nastavení je v konzoli, ale hra se nenačetla.', domain: self::DOMAIN)
                             . ' ' . self::why($code),
            default       => lang('Hra se do konzole nenačetla.', domain: self::DOMAIN) . ' ' . self::why($code),
        };
    }

    private static function why(string $code): string {
        return match ($code) {
            'busy'        => lang('Konzole zrovna nahrává hru, hraje nebo stahuje výsledky. Počkejte, až skončí, a zkuste to znovu.', domain: self::DOMAIN),
            'offline'     => lang('LMXControl neběží, nebo je bez spojení. Zkontrolujte počítač konzole.', domain: self::DOMAIN),
            'noProgram'   => lang('Konzoli teď neovládá LMXControl. Nahrajte hru znovu.', domain: self::DOMAIN),
            'noSettings'  => lang('Nahrajte hru znovu z formuláře.', domain: self::DOMAIN),
            'unsupported' => lang('LMXControl teď nastavení zapsat neumí.', domain: self::DOMAIN),
            'waited'      => lang('Konzole byla moc dlouho zaneprázdněná jiným zápisem. Zkuste to znovu.', domain: self::DOMAIN),
            default       => lang('Zkontrolujte konzoli a zkuste to znovu.', domain: self::DOMAIN),
        };
    }

    /** A stop whose whole work was to drop the load that waited */
    public static function waitingDropped(): string {
        return lang('Čekající hra se nenahraje.', domain: self::DOMAIN);
    }

    /** The program says it wrote nothing it was asked to, yet reports the game loaded */
    public static function loadedUnconfirmed(): string {
        return lang('Konzole hru načetla, ale nastavení nepotvrdila. Zrušte hru v konzoli a načtěte ji znovu.', domain: self::DOMAIN);
    }
}
