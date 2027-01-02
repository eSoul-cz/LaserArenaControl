<?php

declare(strict_types=1);

namespace App\Modes;

use Lsr\LgDomain\Mode\GameMode;
use Lsr\LgDomain\Mode\Setting\StandardSettings;

/**
 * What the staff read instead of a setting's key and of its value (gettext domain `modes`). Keys are those of
 * `SettingDifference`: a logical setting, `mines`, or `pods.<slot>.type` / `pods.<slot>.team`.
 */
final class SettingLabels
{
    private const string DOMAIN = 'modes';
    private const string POD_KEY = '~^pods\.(\d+)\.(type|team)$~D';

    public static function label(string $key): string {
        if (preg_match(self::POD_KEY, $key, $pod) === 1) {
            $text = $pod[2] === 'type' ? lang('Pod %d: co dělá', domain: self::DOMAIN) : lang('Pod %d: čí je', domain: self::DOMAIN);

            return sprintf($text, (int) $pod[1] + 1);
        }

        return match ($key) {
            GameMode::MINES        => lang('Miny', domain: self::DOMAIN),
            'gameStyle'            => lang('Druh hry', domain: self::DOMAIN),
            'teamHits'             => lang('Zásahy spoluhráčů', domain: self::DOMAIN),
            'startTime'            => lang('Příprava před startem', domain: self::DOMAIN),
            'playTime'             => lang('Délka hry', domain: self::DOMAIN),
            'gameOverTime'         => lang('Doběh po konci hry', domain: self::DOMAIN),
            'lives'                => lang('Životy', domain: self::DOMAIN),
            'ammo'                 => lang('Náboje', domain: self::DOMAIN),
            'ammoClips'            => lang('Přebíjení', domain: self::DOMAIN),
            'ammoAsClips'          => lang('Nastavení zásobníků (číslo konzole)', domain: self::DOMAIN),
            'virtualAmmoClips'     => lang('Zásobníky jen v počítadle vesty', domain: self::DOMAIN),
            'virtualAmmoClipsAuto' => lang('Zásobníky se mění samy', domain: self::DOMAIN),
            'pointsHitOther'       => lang('Body za zásah soupeře', domain: self::DOMAIN),
            'pointsHitOwn'         => lang('Body za zásah spoluhráče', domain: self::DOMAIN),
            'pointsDeathOther'     => lang('Body, když hráče zasáhne soupeř', domain: self::DOMAIN),
            'pointsDeathOwn'       => lang('Body, když hráče zasáhne spoluhráč', domain: self::DOMAIN),
            'pointsPod'            => lang('Body za zásah minou', domain: self::DOMAIN),
            'pointsShot'           => lang('Body za výstřel', domain: self::DOMAIN),
            'pointsMachineGun'     => lang('Body za bonus Kulomet', domain: self::DOMAIN),
            'pointsInvisibility'   => lang('Body za bonus Neviditelnost', domain: self::DOMAIN),
            'pointsShield'         => lang('Body za bonus Štít', domain: self::DOMAIN),
            'pointsAgent'          => lang('Body za bonus Agent', domain: self::DOMAIN),
            'pointsPower'          => lang('Body za bonus', domain: self::DOMAIN),
            'pointsPenalty'        => lang('Body za trest', domain: self::DOMAIN),
            'highScore'            => lang('Rekord zobrazený na konzoli', domain: self::DOMAIN),
            'accuracyBonusType'    => lang('Bonus za přesnost', domain: self::DOMAIN),
            'accuracyBonusParam1'  => lang('Bonus za přesnost: od kolika procent', domain: self::DOMAIN),
            'accuracyBonusParam2'  => lang('Bonus za přesnost: body', domain: self::DOMAIN),
            'encouragementType'    => lang('Bonus pro nejslabší', domain: self::DOMAIN),
            'encouragementBonus'   => lang('Bonus pro nejslabší: body', domain: self::DOMAIN),
            'activityBonusType'    => lang('Bonus za aktivitu', domain: self::DOMAIN),
            'activityBonusPoints'  => lang('Bonus za aktivitu: body', domain: self::DOMAIN),
            'knockoutOn'           => lang('Bonus za vyřazení', domain: self::DOMAIN),
            'knockoutBonusPoints'  => lang('Bonus za vyřazení: body', domain: self::DOMAIN),
            'hitTime'              => lang('Návrat do hry po zásahu', domain: self::DOMAIN),
            'respawnWhen'          => lang('Návrat hráče bez životů', domain: self::DOMAIN),
            'respawnLives'         => lang('Životy po návratu', domain: self::DOMAIN),
            'respawnParam'         => lang('Pauza před návratem', domain: self::DOMAIN),
            'triggerSpeed'         => lang('Rychlost spouště', domain: self::DOMAIN),
            'rapidFire'            => lang('Střelba drženou spouští', domain: self::DOMAIN),
            'frontTrigger'         => lang('Střílí i přední tlačítko', domain: self::DOMAIN),
            'blastDouble'          => lang('Kulomet střílí dvojitě', domain: self::DOMAIN),
            'hitGainAmmo'          => lang('Náboje za zásah', domain: self::DOMAIN),
            'hitGainLives'         => lang('Životy za zásah', domain: self::DOMAIN),
            'hitGainSeconds'       => lang('Jak dlouho platí zisk za zásah', domain: self::DOMAIN),
            'vipOn'                => lang('VIP hráči', domain: self::DOMAIN),
            'vipLives'             => lang('Životy VIP', domain: self::DOMAIN),
            'vipAmmo'              => lang('Náboje VIP', domain: self::DOMAIN),
            'vipKills'             => lang('Zasažený VIP končí', domain: self::DOMAIN),
            'vipTeamKill'          => lang('S VIP vypadne celý tým', domain: self::DOMAIN),
            'vipHitScore'          => lang('Body za zásah VIP', domain: self::DOMAIN),
            'vipIgnoreTeamHits'    => lang('VIP nezraní spoluhráči', domain: self::DOMAIN),
            'vipBlastShots'        => lang('VIP střílí kulometem', domain: self::DOMAIN),
            'vipHitTimeOn'         => lang('VIP má vlastní dobu návratu', domain: self::DOMAIN),
            'vipHitTime'           => lang('Návrat VIP po zásahu', domain: self::DOMAIN),
            'zombieOn'             => lang('Zombíci', domain: self::DOMAIN),
            'zombieTeam'           => lang('Číslo barvy zombíků', domain: self::DOMAIN),
            'zombieLives'          => lang('Životy zombíka', domain: self::DOMAIN),
            'zombieAmmo'           => lang('Náboje zombíka', domain: self::DOMAIN),
            'zombieInfectHits'     => lang('Zásahy k nakažení', domain: self::DOMAIN),
            'zombieSpecialPlayers' => lang('Zombíci se zvláštními schopnostmi', domain: self::DOMAIN),
            'switchOn'             => lang('Přebarvování hráčů', domain: self::DOMAIN),
            'switchHits'           => lang('Zásahy k přebarvení', domain: self::DOMAIN),
            'hitstreakOn'          => lang('Bonus za sérii zásahů', domain: self::DOMAIN),
            'hitstreakLength'      => lang('Kolik zásahů v řadě', domain: self::DOMAIN),
            'hitstreakReward'      => lang('Které bonusy série dává (číslo konzole)', domain: self::DOMAIN),
            'assistOn'             => lang('Pomoc vybraným hráčům', domain: self::DOMAIN),
            'assistBlast'          => lang('Pomoc: kulomet', domain: self::DOMAIN),
            'assistDoubleHits'     => lang('Pomoc: dvojité zásahy', domain: self::DOMAIN),
            'assistIgnoreTeamHits' => lang('Pomoc: spoluhráči je nezraní', domain: self::DOMAIN),
            'showdownOn'           => lang('Finále na konci hry', domain: self::DOMAIN),
            'showdownMinutes'      => lang('Délka finále', domain: self::DOMAIN),
            'showdownBlast'        => lang('Finále: kulomet', domain: self::DOMAIN),
            'showdownHitType'      => lang('Finále: síla zásahu', domain: self::DOMAIN),
            'reality'              => lang('Režim Reality', domain: self::DOMAIN),
            'printCards'           => lang('Konzole tiskne kartičky s výsledky', domain: self::DOMAIN),
            'packsColor'           => lang('Barvy světel na vestě (číslo konzole)', domain: self::DOMAIN),
            'armedFlash'           => lang('Světla před startem', domain: self::DOMAIN),
            'startFlash'           => lang('Světla při odpočtu', domain: self::DOMAIN),
            'playFlash'            => lang('Světla během hry', domain: self::DOMAIN),
            'hitFlash'             => lang('Světla po zásahu', domain: self::DOMAIN),
            'gameOverFlash'        => lang('Světla na konci hry', domain: self::DOMAIN),
            'soundOn'              => lang('Zvuky vesty', domain: self::DOMAIN),
            'vibratorOn'           => lang('Vibrace vesty', domain: self::DOMAIN),
            'voiceCoachOn'         => lang('Hlášky z vesty', domain: self::DOMAIN),
            'displayTime'          => lang('Čas na displeji vesty', domain: self::DOMAIN),
            'searchLightOn'        => lang('Svítilna na zbrani', domain: self::DOMAIN),
            default                => $key,
        };
    }

    public static function value(string $key, bool|int|string $value): string {
        if (preg_match(self::POD_KEY, $key, $pod) === 1) {
            if ($pod[2] === 'team') {
                return (int) $value === 6 ? lang('všech týmů', domain: self::DOMAIN) : sprintf(lang('týmu %d', domain: self::DOMAIN), (int) $value);
            }

            return match ((int) $value) {
                0       => lang('vypnutý', domain: self::DOMAIN),
                1       => lang('mina', domain: self::DOMAIN),
                4       => lang('základna', domain: self::DOMAIN),
                8       => lang('dobývání základny', domain: self::DOMAIN),
                default => (string) $value,
            };
        }
        if ($key === GameMode::MINES) {
            return $value ? lang('s minami', domain: self::DOMAIN) : lang('bez min', domain: self::DOMAIN);
        }
        if (is_bool($value)) {
            return $value ? lang('ano', domain: self::DOMAIN) : lang('ne', domain: self::DOMAIN);
        }
        $choices = self::choices($key);
        if ($choices !== []) {
            return $choices[$value] ?? (string) $value;
        }
        if (($key === 'lives' && (int) $value >= 999) || (($key === 'ammo' || $key === 'vipAmmo' || $key === 'zombieAmmo') && (int) $value >= 9999)) {
            return lang('neomezeně', domain: self::DOMAIN);
        }
        $unit = self::unit($key);

        return $unit === '' ? (string) $value : $value . ' ' . $unit;
    }

    /** The unit written after a number, '' for none */
    public static function unit(string $key): string {
        return match ($key) {
            'playTime', 'showdownMinutes'                                                   => 'min',
            'startTime', 'gameOverTime', 'hitTime', 'respawnParam', 'hitGainSeconds', 'vipHitTime' => 's',
            default                                                                         => '',
        };
    }

    public static function hint(string $key): string {
        return match ($key) {
            'lives'           => lang('999 a víc znamená neomezeně.', domain: self::DOMAIN),
            'ammo'            => lang('9999 znamená neomezeně.', domain: self::DOMAIN),
            'hitTime'         => lang('Kolik sekund je zasažený hráč mimo hru.', domain: self::DOMAIN),
            'hitstreakReward' => lang('15 znamená všechny bonusy.', domain: self::DOMAIN),
            'ammoAsClips'     => lang('Náboje v zásobníku a počet zásobníků krát 256.', domain: self::DOMAIN),
            'assistOn'        => lang('Hráči, které obsluha označí, mají po celou hru pomoc.', domain: self::DOMAIN),
            default           => '',
        };
    }

    /**
     * The choices of a setting that has them, by the value the setting stores.
     *
     * @return array<int|string, string>
     */
    public static function choices(string $key): array {
        $off = static fn (): string => lang('Vypnuto', domain: self::DOMAIN);

        return match ($key) {
            'gameStyle' => [
                lang('Sólo', domain: self::DOMAIN),
                lang('Týmy', domain: self::DOMAIN),
                lang('Dobývání v týmech', domain: self::DOMAIN),
                lang('Zombíci, sólo', domain: self::DOMAIN),
                lang('Zombíci v týmech', domain: self::DOMAIN),
                lang('VIP', domain: self::DOMAIN),
                lang('Křížová palba', domain: self::DOMAIN),
                lang('Sensor tag, sólo', domain: self::DOMAIN),
                lang('Sensor tag v týmech', domain: self::DOMAIN),
                lang('Kámen, nůžky, papír', domain: self::DOMAIN),
                lang('Souběžná hra', domain: self::DOMAIN),
            ],
            'ammoClips' => [
                0  => $off(),
                41 => lang('Po 5 sekundách', domain: self::DOMAIN),
                42 => lang('Po 5 stisknutích spouště', domain: self::DOMAIN),
                3  => lang('Tlačítkem na hrudi', domain: self::DOMAIN),
            ],
            'accuracyBonusType' => [$off(), lang('Podle přesnosti', domain: self::DOMAIN), lang('Od hranice', domain: self::DOMAIN)],
            'encouragementType' => [$off(), lang('Dorovnání do 100', domain: self::DOMAIN), lang('Pevný bonus', domain: self::DOMAIN)],
            'activityBonusType', 'reality' => [$off(), lang('Zapnuto', domain: self::DOMAIN)],
            'respawnWhen' => [
                0 => lang('Obvyklý', domain: self::DOMAIN),
                1 => lang('Po pauze', domain: self::DOMAIN),
                4 => lang('Vlastní', domain: self::DOMAIN),
            ],
            'triggerSpeed' => [lang('Rychlá', domain: self::DOMAIN), lang('Pomalá', domain: self::DOMAIN)],
            'showdownHitType' => [lang('Obvyklá', domain: self::DOMAIN), lang('Dvojitá', domain: self::DOMAIN), lang('Bazuka', domain: self::DOMAIN)],
            'armedFlash', 'startFlash', 'playFlash', 'hitFlash', 'gameOverFlash' => self::flashes(),
            default => [],
        };
    }

    /**
     * The settings with their choices' values as the schema stores them, for a form.
     *
     * @return list<array{value: int|string, label: string}>
     */
    public static function options(string $key): array {
        $definition = StandardSettings::schema()->get($key);
        $options = [];
        foreach (self::choices($key) as $value => $label) {
            /** @var int|string $stored A choice is never stored as bool */
            $stored = $definition->normalise($value);
            $options[] = ['value' => $stored, 'label' => $label];
        }

        return $options;
    }

    /**
     * @return list<string> By the value of the light setting
     */
    private static function flashes(): array {
        return [
            lang('Vypnuto', domain: self::DOMAIN),
            lang('Svítí', domain: self::DOMAIN),
            lang('Prolíná se bleskově', domain: self::DOMAIN),
            lang('Prolíná se velmi rychle', domain: self::DOMAIN),
            lang('Prolíná se rychle', domain: self::DOMAIN),
            lang('Prolíná se', domain: self::DOMAIN),
            lang('Prolíná se pomalu', domain: self::DOMAIN),
            lang('Bliká bleskově', domain: self::DOMAIN),
            lang('Bliká velmi rychle', domain: self::DOMAIN),
            lang('Bliká rychle', domain: self::DOMAIN),
            lang('Bliká', domain: self::DOMAIN),
            lang('Bliká pomalu', domain: self::DOMAIN),
            lang('Tep', domain: self::DOMAIN),
            lang('Rychlý tep', domain: self::DOMAIN),
            lang('Obrácený tep', domain: self::DOMAIN),
            lang('Zhasíná', domain: self::DOMAIN),
            lang('Duha', domain: self::DOMAIN),
            lang('Silné blikání', domain: self::DOMAIN),
            lang('Policejní maják', domain: self::DOMAIN),
        ];
    }
}
