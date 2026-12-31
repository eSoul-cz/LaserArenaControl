<?php

declare(strict_types=1);

namespace App\Core;

use App\Game\Application\Cutover\UnverifiedSwitchPage;
use App\Game\Application\UnifiedGamesSwitch;
use Lsr\Caching\Cache;
use Lsr\Core\DataObjects\PageInfoDto;
use Lsr\Core\Menu\MenuBuilder;
use Lsr\Core\Requests\Request;
use Lsr\Core\Routing\Exceptions\MethodNotAllowedException;
use Override;
use Psr\Http\Message\ResponseInterface;

class App extends \Lsr\Core\App
{
    /**
     * The layout puts the page info into every page, including the 405 error page, where resolving the route throws
     * the very exception the page reports.
     */
    #[Override]
    public function getPageInfo(): PageInfoDto {
        try {
            return parent::getPageInfo();
        } catch (MethodNotAllowedException) {
            $request = $this->getRequest();
            return new PageInfoDto($request->getType(), null, $request->getPath(), $request->getAttributes());
        }
    }

    /**
     * With the switch to the unified game tables on and the database not moved to them, a page says so
     * ({@see UnverifiedSwitchPage}) instead of showing games that are not there.
     */
    #[Override]
    public function run(): ResponseInterface {
        $request = $this->getRequest();
        if ($request instanceof Request && $request->getStaticFilePath() !== null) {
            return parent::run();
        }

        // Before the route is found: the error pages of an unknown address are rendered without it, and a worker would
        // still have the language of the request before.
        $this->translations->setLang($this->getDesiredLanguageCode());

        if (self::getServiceByType(UnifiedGamesSwitch::class)?->enabled === true) {
            $page = self::getServiceByType(UnverifiedSwitchPage::class);
            assert($page instanceof UnverifiedSwitchPage);
            $blocked = $page->response($request);
            if ($blocked !== null) {
                return $blocked;
            }
        }

        return parent::run();
    }

    /**
     * The `?v=` of asset URLs: a new image changes it, and so does the number in `config.ini` that the cache settings
     * increment.
     */
    #[Override]
    public function getCacheVersion(): int {
        return parent::getCacheVersion() + (BuildInfo::current()?->cacheVersion() ?? 0);
    }

    public static function getMenu(string $type = 'menu'): array {
        /** @var Cache $cache */
        $cache = self::getService('cache');
        $uri = self::getInstance()->getRequest()->getUri();
        $host = $uri->getScheme() . '_' . $uri->getHost() . ':' . $uri->getPort();
        return $cache->load(
            'menu.' . $type . '.items.' . self::getInstance()->translations->getLang() . '.' . $host,
            function () use ($type) {
                /** @var MenuBuilder $menuBuilder */
                $menuBuilder = self::getService('menu.builder');
                return $menuBuilder->getMenu($type);
            },
            [
                'tags'   => ['core', 'core.menu'],
                'expire' => '30 days',
            ],
        );
    }

    /**
     * @return non-empty-string
     */
    public static function getShortLanguageCode(): string {
        /** @phpstan-ignore return.type */
        return self::getInstance()->translations->getLang();
    }
}
