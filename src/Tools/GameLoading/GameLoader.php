<?php

declare(strict_types=1);

namespace App\Tools\GameLoading;

use App\Agent\State\AgentStateStore;
use App\Core\App;
use App\Game\Application\LoadSnapshotRecorder;
use App\Gate\Hiding\ResultsHiding;
use App\Groups\Application\GameLinks;
use App\Models\System;
use App\Models\SystemType;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Throwable;

class GameLoader
{
    /** @var array<string, LoaderInterface> */
    private array $loaders = [];

    public function __construct(
        private readonly LoadSnapshotRecorder $snapshots,
        private readonly ResultsHiding        $hiding,
        private readonly GameLinks            $groupLinks,
        private readonly AgentStateStore      $agentState,
        private readonly ClockInterface       $clock,
    ) {
    }

    /**
     * @param  array<string,mixed>  $data
     *
     * @return array<string, string|numeric> Metadata
     */
    public function loadGame(string|int|System $system, array $data): array {
        $loader = $this->findGameLoader($system);
        if ( ! isset($loader)) {
            throw new InvalidArgumentException('Cannot find loader for system - ' . $system);
        }

        // Before the load, so that one that fails counts too: the alert for a silent program asks whether the arena works
        $this->agentState->recordLoad((int) $loader->system->id, $this->clock->now());
        $meta = $loader->loadGame($data);
        // After the load file is written: what is kept about the load never delays or stops it
        $this->snapshots->record(
            $loader->system->type,
            $meta,
            is_numeric($data['game-mode'] ?? null) ? (int) $data['game-mode'] : null,
        );
        $this->hiding->gameLoaded($loader->system->type, $meta);
        $this->groupLinks->loaded($loader->system, $meta, $data);

        return $meta;
    }

    /**
     * Find a game loader service based on system
     *
     * @param  string  $system
     *
     * @return LoaderInterface|null
     */
    private function findGameLoader(string|int|System $system): ?LoaderInterface {
        if (is_numeric($system)) {
            $system = System::get((int) $system);
        } elseif (is_string($system)) {
            $type = SystemType::tryFrom($system);
            if ($type === null) {
                throw new InvalidArgumentException('Invalid system type');
            }
            $systems = System::getForType($type);
            if (empty($systems)) {
                throw new InvalidArgumentException('Invalid system type');
            }
            /** @var System $system */
            $system = first($systems);
        }

        $systemStr = $system->type->value;

        try {
            $loader = App::getService($systemStr . '.gameLoader');
            assert($loader instanceof LoaderInterface);
            $loader->system = $system;
            $this->loaders[$systemStr] ??= $loader;
            return $this->loaders[$systemStr];
        } catch (Throwable) {
            return null;
        }
    }
}
