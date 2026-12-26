<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\App;
use App\Core\Extensions\ControllerDecoratorInterface;
use App\DataObjects\NewGame\HookedTemplates;
use App\Exceptions\NoActiveSystemsException;
use App\Game\Application\LegacyFormat\LegacyGameData;
use App\Game\Application\Query\GameReader;
use App\Game\Application\UnifiedGamesSwitch;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use App\GameModels\Vest;
use App\Gate\Models\MusicGroupDto;
use App\Http\Templates\NewGame\NewGameParams;
use App\Models\Playlist;
use App\Models\PriceGroup;
use App\Models\System;
use App\Services\FeatureConfig;
use Lsr\Core\Requests\Request;
use Lsr\Interfaces\RequestInterface;
use Lsr\Interfaces\SessionInterface;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Symfony\Component\Serializer\SerializerInterface;
use Throwable;

/**
 * @property NewGameParams $params
 */
trait NewGameTrait
{
    public HookedTemplates $hookedTemplates;
    /** @var ControllerDecoratorInterface[] */
    protected array $decorators = [];

    public function __construct(
        private readonly FeatureConfig       $featureConfig,
        private readonly SessionInterface    $session,
        private readonly UnifiedGamesSwitch  $unified,
        private readonly GameReader          $reader,
        private readonly LegacyGameData      $legacyData,
        private readonly SerializerInterface $serializer,
    ) {

        $this->params = new NewGameParams();
    }

    protected function baseInit(RequestInterface $request): void {
        /** @var array<string, mixed> $decorators */
        $decorators = App::getContainer()->findByTag('newGameDecorator');
        bdump($decorators);
        foreach ($decorators as $name => $attributes) {
            /** @var ControllerDecoratorInterface $decorator */
            /** @phpstan-ignore-next-line */
            $this->decorators[$name] = $decorator = App::getService($name);
            $decorator->setController($this)->init();
        }
    }

    protected function initMusicGroups(): void {
        $this->params->musicGroups = [];
        foreach ($this->params->musicModes as $music) {
            if ( ! $music->public) {
                continue;
            }
            $group = empty($music->group) ? $music->name : $music->group;
            $this->params->musicGroups[$group] ??= new MusicGroupDto($group);
            $this->params->musicGroups[$group]->music[] = $music;
        }
    }

    protected function initNewGameParams(Request $request): void {
        $this->hookedTemplates = new HookedTemplates();
        $this->params->addedTemplates = $this->hookedTemplates;
        // Decorators append their scripts; without this every request would add them once more.
        $this->params->addJs = [];
        $this->params->featureConfig = $this->featureConfig;

        $this->params->systems = System::getActive();

        $systemId = $request->getGet('system');
        if ($systemId === null) {
            $systemId = $this->session->get('active_lg_system');
        }
        if ($systemId === null) {
            $this->params->system = System::getDefault();
        } else {
            if (is_numeric($systemId)) {
                try {
                    $this->params->system = System::get((int) $systemId);
                } catch (ModelNotFoundException) {
                    $this->params->system = System::getDefault();
                }
            } else {
                $this->params->system = array_find(
                    $this->params->systems,
                    static fn (System $system) => $system->type->value === $systemId,
                );
            }
        }

        if ($this->params->system === null) {
            $this->params->system = first($this->params->systems);
        }
        if ($this->params->system === null) {
            throw new NoActiveSystemsException('No active systems found');
        }
        $this->session->set('active_lg_system', $this->params->system->id);

        $this->params->vests = Vest::getForSystem($this->params->system);
        $this->params->colors = $this->params->system->type->getColors();
        $this->params->teamNames = $this->params->system->type->getTeamNames();
        $this->params->playlists = Playlist::getAll();
        $this->params->priceGroups = PriceGroup::getAll();
        $this->params->priceGroupsAll = PriceGroup::query()->get(); // Get event the deleted price groups
    }

    /**
     * The stored game `?game=` asks for, for a form to import: the legacy model, or with the unified tables its legacy
     * JSON, decoded.
     *
     * @return Game|array<string,mixed>|null
     * @throws Throwable
     * @phpstan-ignore missingType.generics
     */
    private function storedGame(?string $code): Game|array|null {
        if (empty($code)) {
            return null;
        }
        if ( ! $this->unified->enabled) {
            return GameFactory::getByCode($code);
        }
        $stored = $this->reader->byCode($code);
        return $stored === null ? null : $this->decoded($this->legacyData->of($stored));
    }

    /**
     * As the Latte pages wrote a game (`|json` of the serializer): it cuts the cycle of a player and his game.
     *
     * @param object|array<string,mixed> $game
     *
     * @return array<string,mixed>
     * @throws Throwable
     */
    private function decoded(object|array $game): array {
        /** @var array<string,mixed> $data */
        $data = json_decode($this->serializer->serialize($game, 'json'), true, flags: JSON_THROW_ON_ERROR);
        return $data;
    }
}
