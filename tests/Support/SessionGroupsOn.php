<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Info;
use App\CQRS\AsyncCommandBus;
use App\CQRS\CommandHandlers\ClearGroupsCommandHandler;
use App\CQRS\CommandHandlers\ImportResultFileCommandHandler;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\UnifiedImport;
use App\Groups\Application\SessionGroupsSwitch;
use App\Groups\Infrastructure\CurrentGames;
use App\Services\EventService;
use App\Services\ImportService;
use App\Services\Mercure\MercureHub;
use App\Services\ResultFileImporter;
use App\Services\ResultFileImportFinalizer;
use App\Services\ResultFileRewriteCheck;
use Lsr\Core\App;
use Lsr\Core\Routing\Router;
use Lsr\CQRS\CommandBus;
use Lsr\Orm\ModelRepository;
use Lsr\Roadrunner\Tasks\Serializers\TaskSerializerInterface;
use Lsr\Roadrunner\Tasks\TaskProducer;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use RuntimeException;
use Tests\Support\HandEdits\RecordingMercureHub;
use Tests\Support\HandEdits\RecordingTaskProducer;

/**
 * Events go to {@see self::$hub}, tasks of the queue nowhere.
 *
 * Runs a test with the unified tables and the session groups switched on, as an arena with both variables has them: the
 * services that read the switches are built anew and the routes of the groups are registered.
 */
trait SessionGroupsOn
{
    private RecordingMercureHub $hub;

    /** @var array<string,object> The services replaced, by name */
    private array $doubled = [];

    #[Before]
    protected function turnSessionGroupsOn(): void {
        $container = App::getContainer();
        $this->hub = new RecordingMercureHub();
        $tasks = new RecordingTaskProducer($container->getByType(TaskSerializerInterface::class));
        foreach ([MercureHub::class => $this->hub, TaskProducer::class => $tasks] as $type => $double) {
            $name = $container->findByType($type)[0] ?? throw new RuntimeException('No service ' . $type);
            $this->doubled[$name] = $container->getService($name);
            $container->removeService($name);
            $container->addService($name, $double);
        }
        self::switches(true);
    }

    #[After]
    protected function turnSessionGroupsOff(): void {
        $container = App::getContainer();
        foreach ($this->doubled as $name => $service) {
            $container->removeService($name);
            $container->addService($name, $service);
        }
        self::switches(false);
        // What LAC remembers of the consoles
        Info::set(CurrentGames::MEMORY, null);
    }

    private static function switches(bool $on): void {
        $container = App::getContainer();
        $unified = new UnifiedGamesSwitch($on);
        foreach (
            [
                UnifiedGamesSwitch::class        => $unified,
                SessionGroupsSwitch::class       => new SessionGroupsSwitch($on, $unified),
                ClearGroupsCommandHandler::class => null,
                UnifiedImport::class             => null,
            ] as $type => $service
        ) {
            $name = $container->findByType($type)[0] ?? throw new RuntimeException('No service ' . $type);
            if ($container->isCreated($name)) {
                $container->removeService($name);
            }
            if ($service !== null) {
                $container->addService($name, $service);
            }
        }
        // Built from the switches: built again when asked for
        foreach ($container->findByTag('controllers') + $container->findByTag('commands') as $name => $tag) {
            if ($container->isCreated($name)) {
                $container->removeService($name);
            }
        }
        // What an earlier test built may hold the switch as it was
        foreach (
            [
                EventService::class,
                AsyncCommandBus::class,
                CommandBus::class,
                ResultFileImporter::class,
                ImportService::class,
                ResultFileImportFinalizer::class,
                ResultFileRewriteCheck::class,
                ImportResultFileCommandHandler::class,
            ] as $type
        ) {
            foreach ($container->findByType($type) as $name) {
                if ($container->isCreated($name)) {
                    $container->removeService($name);
                }
            }
        }
        foreach (['game.edits', 'groups.details', 'groups.changes', 'groups.adoption', 'groups.takeover', 'groups.groups', 'groups.people', 'groups.teams', 'groups.clearing', 'groups.gameLinks', 'groups.results', 'groups.queue', 'groups.paying', 'groups.tablets', 'groups.operatorWins', 'groups.announcement', 'groups.hiding', 'gate', 'gate.screens.results', 'gate.hiding', 'groups.phoneSetup', 'groups.phoneEntries', 'groups.phoneJoin', 'cron.groupPhone', 'groups.syncMessage', 'groups.sync', 'cron.groupSync', 'gamesLoad'] as $name) {
            if ($container->isCreated($name)) {
                $container->removeService($name);
            }
        }

        $router = App::getServiceByType(Router::class) ?? throw new RuntimeException('No router.');
        $router->unregisterAll();
        $router->loadRoutes();
        ModelRepository::clearInstances();
    }
}
