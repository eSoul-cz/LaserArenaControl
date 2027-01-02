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
use App\Tools\GameLoading\Setup\LoadSetup;
use App\Tools\GameLoading\Setup\SetupRefused;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class GameLoader
{
    /** @var array<string, LoaderInterface> */
    private array $loaders = [];
    /** An outage of the store is logged when it starts, not with every load */
    private bool $loadNotRemembered = false;


    public function __construct(
        private readonly LoadSnapshotRecorder $snapshots,
        private readonly ResultsHiding        $hiding,
        private readonly GameLinks            $groupLinks,
        private readonly AgentStateStore      $agentState,
        private readonly ClockInterface       $clock,
        private readonly LoggerInterface      $logger,
        private readonly LoadSetup            $setups,
    ) {
    }

    /**
     * @param  array<string,mixed>  $data
     *
     * @return array<string, string|numeric> Metadata
     * @throws SetupRefused The console cannot be given the game's variations now: nothing was loaded
     */
    public function loadGame(string|int|System $system, array $data): array {
        return $this->load($system, $data)->meta;
    }

    /**
     * @param  array<string,mixed>  $data
     *
     * @throws SetupRefused
     */
    public function load(string|int|System $system, array $data): LoadedGame {
        $loader = $this->findGameLoader($system);
        if ( ! isset($loader)) {
            throw new InvalidArgumentException('Cannot find loader for system - ' . $system);
        }
        // Before anything is written: a load that cannot be what was asked for writes nothing
        $loader->setup = $setup = $this->setups->forLoad($loader->system, $data);

        try {
            $meta = $loader->loadGame($data);
        } finally {
            // After the load file, so that it never waits for this; in `finally`, so that a failed load counts too
            $this->rememberLoad((int) $loader->system->id);
        }
        // After the load file is written: what is kept about the load never delays or stops it
        if ($setup !== null) {
            $this->snapshots->recordResolved($meta, $setup->resolved);
        } else {
            $this->snapshots->record(
                $loader->system->type,
                $meta,
                is_numeric($data['game-mode'] ?? null) ? (int) $data['game-mode'] : null,
                (int) $loader->system->id,
            );
        }
        $this->hiding->gameLoaded($loader->system->type, $meta);
        $this->groupLinks->loaded($loader->system, $meta, $data);

        return new LoadedGame($meta, $setup);
    }

    /**
     * The alert for a silent console program asks whether the arena works. Not being able to tell it never stops a load.
     */
    private function rememberLoad(int $systemId): void {
        try {
            $this->agentState->recordLoad($systemId, $this->clock->now());
            $this->loadNotRemembered = false;
        } catch (Throwable $e) {
            if ( ! $this->loadNotRemembered) {
                $this->logger->warning('The time of a load was not stored.', ['exception' => $e]);
            }
            $this->loadNotRemembered = true;
        }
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
