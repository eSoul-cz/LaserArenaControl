<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\System;
use App\Modes\ArenaModes;
use App\Modes\ConsoleStyles;
use App\Modes\ModeEditor;
use App\Modes\StylePlan;
use Lsr\Core\App;
use Lsr\LgDomain\Exception\InvalidModeSettings;
use RuntimeException;

/**
 * Writes of LAC to an invented console, for tests that extend PHPUnit's TestCase and hold a database connection in
 * `$this->db` ({@see UnifiedGamesSandbox}).
 */
trait ConsoleWrites
{
    /** An EVO-6 system, with the invented console's pods set up */
    private function console(bool $pods = true): System {
        $this->db->insert('systems', ['name' => 'Evo6', 'type' => 'evo6', 'default' => false, 'active' => true]);
        $system = System::get($this->db->getInsertId());
        if ($pods) {
            $this->service(ModeEditor::class)->saveLayout(InventedConsole::pods());
            self::assertEquals(InventedConsole::pods(), $this->service(ArenaModes::class)->layout());
        }

        return $system;
    }

    /** @param callable(): mixed $action */
    private function refused(callable $action, string $why): void {
        try {
            $action();
        } catch (RuntimeException | InvalidModeSettings $e) {
            self::assertStringContainsString($why, $e->getMessage());
            return;
        }
        self::fail('Not refused: ' . $why);
    }

    /**
     * One write of LAC to a console that holds these styles, confirmed.
     *
     * @param list<array<string, bool|int|string>> $console
     * @param array<string, string>                $approved
     *
     * @return array{0: list<array<string, bool|int|string>>, 1: StylePlan} The console afterwards, and the plan
     */
    private function write(System $system, array $console, array $approved = []): array {
        $styles = $this->service(ConsoleStyles::class);
        $plan = $this->plan($system, $console, $approved);
        $styles->sending($system, $plan);
        $console = InventedConsole::synced($console, $plan);
        $styles->written($system);

        return [$console, $plan];
    }

    /**
     * @param list<array<string, bool|int|string>> $console
     * @param array<string, string>                $approved
     */
    private function plan(System $system, array $console, array $approved = []): StylePlan {
        return $this->service(ConsoleStyles::class)->plan($system, InventedConsole::export($console), $approved);
    }

    /** @return array<string, bool|int|string> */
    private static function tournament(): array {
        return InventedConsole::style('00-T-TURNAJ', 'tdm');
    }

    /**
     * The list as a person approves it without changing a tick.
     *
     * @param list<array{title: string, remove: bool, seen: string}> $list
     *
     * @return array<string, string>
     */
    private static function approved(array $list): array {
        return array_column(array_filter($list, static fn (array $style): bool => $style['remove']), 'seen', 'title');
    }

    /** @return list<array{0: string, 1: ?string, 2: string}> */
    private static function untouched(StylePlan $plan): array {
        return array_map(static fn (array $style): array => [$style['title'], $style['code'], $style['reason']], $plan->untouched);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object {
        return App::getServiceByType($class) ?? self::fail('No service ' . $class . '.');
    }
}
