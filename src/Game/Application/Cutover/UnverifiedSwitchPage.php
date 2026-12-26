<?php

declare(strict_types=1);

namespace App\Game\Application\Cutover;

use App\Http\Controllers\Health;
use Dibi\Exception;
use JsonException;
use Lsr\Interfaces\RequestInterface;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * What every page and API answer says while the switch to the unified tables is on and the games of the database are not
 * moved and verified ({@see CutoverState}): showing an empty or an old list instead would look like lost games.
 */
final readonly class UnverifiedSwitchPage
{
    public function __construct(private CutoverState $state) {
    }

    /**
     * Null when the database is verified (or the request only asks for the health of the application). The language of
     * the request has to be set already.
     *
     * @throws Exception
     * @throws JsonException
     */
    public function response(RequestInterface $request): ?ResponseInterface {
        $path = $request->getUri()->getPath();
        if ($path === Health::PATH || $this->state->verified()) {
            return null;
        }
        $title = lang('Hry ještě nejsou převedené do nové databáze', context: 'cutover');
        $text = lang(
            'Přepínač LAC_UNIFIED_GAMES je zapnutý, ale převod her neproběhl nebo neprošel kontrolou. Spusťte „bin/console games:cutover“, nebo přepínač vypněte a aplikaci restartujte.',
            context: 'cutover',
        );
        if (str_starts_with($path, '/api/') || str_contains($request->getHeaderLine('Accept'), 'application/json')) {
            return new Response(503, ['Content-Type' => 'application/json'], json_encode(['error' => $title, 'message' => $text], JSON_THROW_ON_ERROR));
        }
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);

        return new Response(
            503,
            ['Content-Type' => 'text/html; charset=utf-8'],
            '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
            . '<title>' . $escape($title) . '</title></head>'
            . '<body style="font-family:sans-serif;max-width:40rem;margin:4rem auto;padding:0 1rem">'
            . '<h1>' . $escape($title) . '</h1><p>' . $escape($text) . '</p></body></html>',
        );
    }
}
