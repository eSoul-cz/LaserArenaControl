<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Groups\Application\Tablet\TabletFound;
use App\Models\Auth\Player;
use App\Services\LaserLiga\PlayerProvider;
use App\Services\LaserLiga\PlayerSearchMatch;

/**
 * Registered players as a tablet is offered them while a name is typed: by the nickname, with a reference to the account
 * that only the token of this sending opens. Searching stores nothing; a player is stored once somebody is added.
 */
final readonly class TabletAccounts
{
    /** Fewer letters would list the players rather than find one */
    private const int SHORTEST = 3;
    private const int LIMIT = 10;
    private const string CIPHER = 'aes-256-gcm';
    private const int IV = 12;
    private const int TAG = 16;

    /** How long a search waits for LaserLiga before it answers with the players the arena has */
    private const int SEARCH_SECONDS = 2;

    public function __construct(private PlayerProvider $players) {
    }

    /** @return list<TabletFound> */
    public function search(string $token, string $search): array {
        $search = trim($search);
        if (mb_strlen($search) < self::SHORTEST || str_contains($search, '@')) {
            return [];
        }
        $found = [];
        foreach ($this->players->findPlayersLocal($search, false) as $player) {
            $found[$player->getCode()] ??= $player->nickname;
        }
        // The arena's own players wait in the same answer: a LaserLiga that hangs is not waited for
        foreach ($this->players->findPlayersPublic($search, true, self::SEARCH_SECONDS) ?? [] as $player) {
            if (PlayerSearchMatch::matches($player, $search)) {
                $found[$player->getCode()] ??= $player->nickname;
            }
        }
        $result = [];
        foreach (array_slice($found, 0, self::LIMIT, true) as $code => $nickname) {
            $result[] = new TabletFound($nickname, $this->seal($token, (string) $code));
        }

        return $result;
    }

    /**
     * The account a reference stands for.
     *
     * @throws GroupError When it was not given to this sending
     */
    public function code(string $token, string $account): string {
        $raw = (string) base64_decode(strtr($account, '-_', '+/'), true);
        $code = strlen($raw) > self::IV + self::TAG
            ? openssl_decrypt(
                substr($raw, self::IV + self::TAG),
                self::CIPHER,
                self::key($token),
                OPENSSL_RAW_DATA,
                substr($raw, 0, self::IV),
                substr($raw, self::IV, self::TAG),
            )
            : false;

        return $code !== false ? $code : throw GroupError::invalid(lang('Neplatná hodnota: %s', context: 'groups', format: ['account']));
    }

    /** Store the player of an account that is being added, unless the arena has it already */
    public function keep(string $code): void {
        if (Player::getByCode($code) === null) {
            // Without LaserLiga the person keeps the code all the same
            $this->players->findPublicPlayerByCode($code);
        }
    }

    private function seal(string $token, string $code): string {
        $iv = random_bytes(self::IV);
        $tag = '';
        $cipher = openssl_encrypt($code, self::CIPHER, self::key($token), OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG);

        return rtrim(strtr(base64_encode($iv . $tag . $cipher), '+/', '-_'), '=');
    }

    private static function key(string $token): string {
        return hash('sha256', 'tablet-account:' . $token, true);
    }
}
