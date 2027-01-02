<?php

declare(strict_types=1);

namespace App\Modes;

use JsonException;
use Lsr\LgDomain\Mode\GameMode;
use Lsr\LgDomain\Mode\ModeResolver;
use Lsr\LgDomain\Mode\Setting\StandardSettings;
use Nette\Utils\Strings;
use UnexpectedValueException;

/**
 * The modes that come with the release (`config/modes/central.json`) and which `game_modes` rows stand for them.
 */
final readonly class CentralDefinitions
{
    public const string FORMAT = 'lac-modes/1';

    /**
     * @param array<string, GameMode>                                      $modes    By code
     * @param array<string, list<array{code: string, preset: ?string}>>    $legacy   By lower-case name of the row
     * @param array<string, list<int>>                                     $noPlayerColors By code of a mode: team colours of
     *                                                                     the console (0 red to 5 ocean) that are no
     *                                                                     players, such as guns handed to a player
     * @param list<string>                                                 $notReady Codes of modes whose rules are not
     *                                                                               known yet: kept, not offered
     */
    private function __construct(public array $modes, private array $legacy, public array $notReady, public array $noPlayerColors) {
    }

    public static function fromFile(string $file): self {
        $json = file_get_contents($file);
        if ($json === false) {
            throw new UnexpectedValueException('Cannot read the mode definitions ' . $file . '.');
        }
        try {
            /** @var array<string, mixed> $data */
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new UnexpectedValueException('The mode definitions ' . $file . ' are not JSON: ' . $e->getMessage(), previous: $e);
        }

        return self::fromArray($data);
    }

    /** @return list<string> The codes of the modes an arena offers */
    public function readyCodes(): array {
        return array_values(array_diff(array_keys($this->modes), $this->notReady));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws UnexpectedValueException When a mode is invalid, a console title is missing or used twice, or `legacy`
     *                                  names a mode the file does not have
     */
    public static function fromArray(array $data): self {
        if (($data['format'] ?? null) !== self::FORMAT || ! is_array($data['modes'] ?? null) || ! is_array($data['legacy'] ?? null)) {
            throw new UnexpectedValueException('Not mode definitions of the format ' . self::FORMAT . '.');
        }
        $resolver = new ModeResolver(StandardSettings::schema());
        $modes = [];
        $titles = [];
        $noPlayerColors = [];
        foreach ($data['modes'] as $definition) {
            if ( ! is_array($definition)) {
                throw new UnexpectedValueException('A mode definition is not an object.');
            }
            $mode = GameMode::fromArray($definition);
            $problems = $resolver->problems($mode);
            if (isset($modes[$mode->code])) {
                $problems[] = 'The code is used twice.';
            }
            foreach ([null, ...array_keys($mode->presets)] as $preset) {
                $title = $preset === null ? $mode->title : $mode->presets[$preset]->title;
                if ($title === null) {
                    $problems[] = ($preset === null ? 'The mode' : 'The named mode ' . $preset) . ' has no console title.';
                    continue;
                }
                if (isset($titles[strtolower($title)])) {
                    $problems[] = 'The console title ' . $title . ' is used twice.';
                }
                $titles[strtolower($title)] = true;
            }
            if ($problems !== []) {
                throw new UnexpectedValueException('The mode ' . $mode->code . ' is invalid: ' . implode(' ', $problems));
            }
            $modes[$mode->code] = $mode;
            $colors = (array) ($definition['noPlayerColors'] ?? []);
            foreach ($colors as $color) {
                if ( ! is_int($color) || $color < 0 || $color > 5) {
                    throw new UnexpectedValueException('The mode ' . $mode->code . ' names a team colour the console does not have.');
                }
                $noPlayerColors[$mode->code][] = $color;
            }
        }

        $legacy = [];
        foreach ($data['legacy'] as $name => $targets) {
            if ( ! is_array($targets)) {
                throw new UnexpectedValueException('The legacy row ' . $name . ' names no mode.');
            }
            $targets = array_is_list($targets) ? $targets : [$targets];
            foreach ($targets as $target) {
                $code = is_array($target) ? $target['code'] ?? null : null;
                $preset = is_array($target) ? $target['preset'] ?? null : null;
                if ( ! is_string($code) || ! isset($modes[$code]) || ($preset !== null && ! (is_string($preset) && isset($modes[$code]->presets[$preset])))) {
                    throw new UnexpectedValueException('The legacy row ' . $name . ' names a mode that the file does not have.');
                }
                $legacy[self::key((string) $name)][] = ['code' => $code, 'preset' => $preset];
            }
        }

        $notReady = [];
        foreach ((array) ($data['notReady'] ?? []) as $code) {
            if ( ! is_string($code) || ! isset($modes[$code])) {
                throw new UnexpectedValueException('`notReady` names a mode that the file does not have.');
            }
            $notReady[] = $code;
        }

        return new self($modes, $legacy, $notReady, $noPlayerColors);
    }

    /**
     * Which mode each row of `game_modes` stands for, by its name (case and accents aside). A name of several modes (a
     * team and a solo row called "Survival") is told apart by the row's type; a name of one mode is that mode whatever the
     * row's type says (the old rows' types do not always match the game). A row that stays ambiguous, or whose name is
     * none of the release's, gets none.
     *
     * @param list<array{id: int, name: string, type: string}> $rows
     */
    public function codesOfRows(array $rows): RowCodes {
        $codes = [];
        $unknown = [];
        $ambiguous = [];
        foreach ($rows as $row) {
            $targets = $this->legacy[self::key($row['name'])] ?? [];
            if (count($targets) > 1) {
                $targets = array_values(array_filter(
                    $targets,
                    fn (array $target): bool => $this->modes[$target['code']]->type->value === $row['type'],
                ));
                if (count($targets) !== 1) {
                    $ambiguous[$row['id']] = $row['name'];
                    continue;
                }
            }
            if ($targets === []) {
                $unknown[$row['id']] = $row['name'];
                continue;
            }
            $codes[$row['id']] = $targets[0];
        }

        return new RowCodes($codes, $unknown, $ambiguous);
    }

    private static function key(string $name): string {
        return mb_strtolower(Strings::toAscii(trim($name)));
    }
}
