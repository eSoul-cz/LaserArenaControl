<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use Dibi\Exception;
use InvalidArgumentException;
use JsonException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Mode\Fork\ModeFork;
use Lsr\LgDomain\Mode\GameMode;
use Lsr\LgDomain\Mode\ModeLookup;
use Lsr\LgDomain\Mode\Pod\PodLayout;
use Lsr\LgDomain\Mode\Pod\PodRole;
use Lsr\LgDomain\Mode\Pod\PodSlot;
use Lsr\LgDomain\Mode\SettingsSnapshot;
use Throwable;

/**
 * The mode catalogue of the arena (`mode_catalogue`, the release's modes with the forks of `mode_forks` on top,
 * `arena_pods`) and the snapshots of its loads.
 */
final readonly class DibiModeCatalogue implements ModeLookup
{
    public function __construct(private Connection $db, private DibiLoadSnapshots $loads) {
    }

    /**
     * @throws Exception
     * @throws JsonException
     */
    public function byCode(string $code, ?int $arenaId = null): ?GameMode {
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [definition], [origin] FROM [mode_catalogue] WHERE [code] = %s AND [active] = 1 AND %SQL ORDER BY [origin] LIMIT 1',
            $code,
            $this->visibleTo($arenaId),
        );
        if ( ! isset($rows[0])) {
            return null;
        }
        $mode = self::mode($rows[0]->string('definition'));

        return $rows[0]->string('origin') === 'central' ? $this->fork($mode->code, $arenaId)?->apply($mode) ?? $mode : $mode;
    }

    /**
     * The release's definition, without the arena's fork.
     *
     * @throws Exception
     * @throws JsonException
     */
    public function central(string $code): ?GameMode {
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [definition] FROM [mode_catalogue] WHERE [code] = %s AND [active] = 1 AND [origin] = %s AND [arena_id] IS NULL',
            $code,
            'central',
        );

        return isset($rows[0]) ? self::mode($rows[0]->string('definition')) : null;
    }

    /**
     * Central modes the release no longer has stay in the table, out of use.
     *
     * @param list<string> $codes The codes the release has
     *
     * @throws Exception
     */
    public function retireCentral(array $codes): void {
        $this->db->query('UPDATE [mode_catalogue] SET [active] = 0 WHERE [origin] = %s AND [code] NOT IN %in', 'central', $codes);
    }

    /**
     * @throws Exception
     * @throws JsonException
     */
    public function fork(string $code, ?int $arenaId = null): ?ModeFork {
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [definition] FROM [mode_forks] WHERE [arena_key] = %i AND [mode_code] = %s AND [active] = 1',
            $arenaId ?? 0,
            $code,
        );

        return isset($rows[0]) ? self::forkOf($rows[0]->string('definition')) : null;
    }

    /**
     * @throws Exception
     * @throws JsonException
     */
    public function saveFork(ModeFork $fork, ?int $arenaId = null): void {
        $values = [
            'arena_id'   => $arenaId,
            'mode_code'  => $fork->modeCode,
            'active'     => true,
            'definition' => json_encode($fork->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        $this->db->query('INSERT INTO [mode_forks] %v ON DUPLICATE KEY UPDATE %a', $values, $values);
    }

    /**
     * @throws Exception
     */
    public function deleteFork(string $code, ?int $arenaId = null): void {
        $this->db->query('DELETE FROM [mode_forks] WHERE [arena_key] = %i AND [mode_code] = %s', $arenaId ?? 0, $code);
    }

    public function snapshotOfLoad(string $loadId): ?SettingsSnapshot {
        return $this->loads->find($loadId);
    }

    /**
     * @return list<GameMode>
     * @throws Exception
     * @throws JsonException
     */
    public function modes(?int $arenaId = null): array {
        $forks = [];
        foreach (QueryRows::fetch($this->db, 'SELECT [mode_code], [definition] FROM [mode_forks] WHERE [arena_key] = %i AND [active] = 1', $arenaId ?? 0) as $row) {
            $forks[$row->string('mode_code')] = self::forkOf($row->string('definition'));
        }
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [code], [origin], [definition] FROM [mode_catalogue] WHERE [active] = 1 AND %SQL ORDER BY [origin], [code]',
            $this->visibleTo($arenaId),
        );
        $modes = [];
        foreach ($rows as $row) {
            $code = $row->string('code');
            if (isset($modes[$code])) {
                continue;
            }
            $mode = self::mode($row->string('definition'));
            $modes[$code] = $row->string('origin') === 'central' ? ($forks[$mode->code] ?? null)?->apply($mode) ?? $mode : $mode;
        }

        return array_values($modes);
    }

    /**
     * Put a mode into the cache, replacing the one with its code and arena. As in the domain, a local mode never uses the
     * code of a central mode, whatever the arena and the case of the letters.
     *
     * @param bool $local A mode of the arena only; the schema refuses a rankable one
     *
     * @throws InvalidArgumentException The code belongs to a mode of the other origin; nothing is written
     * @throws Exception
     * @throws JsonException
     * @throws Throwable
     */
    public function save(GameMode $mode, bool $local = false, ?int $arenaId = null): void {
        $origin = $local ? 'local' : 'central';
        $values = [
            'arena_id'   => $arenaId,
            'origin'     => $origin,
            'code'       => $mode->code,
            'name'       => $mode->name,
            'game_type'  => $mode->type->value,
            'systems'    => $mode->systems === []
                ? null
                : implode(',', array_map(static fn (System $system): string => $system->value, $mode->systems)),
            'rankable'   => $mode->rankable,
            'public'     => $mode->public,
            'active'     => true,
            'definition' => json_encode($mode->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        $this->db->transaction(function () use ($values, $mode, $origin): bool {
            // The collation of the column compares the codes without case; the lock holds until the write
            $taken = $this->db->query(
                'SELECT [code] FROM [mode_catalogue] WHERE [code] = %s AND [origin] <> %s LIMIT 1 FOR UPDATE',
                $mode->code,
                $origin,
            )->fetchSingle();
            if ($taken !== null) {
                throw new InvalidArgumentException(
                    'The ' . $origin . ' mode ' . $mode->code . ' cannot be saved: a '
                    . ($origin === 'local' ? 'central' : 'local') . ' mode already has this code.',
                );
            }
            $this->db->query('INSERT INTO [mode_catalogue] %v ON DUPLICATE KEY UPDATE %a', $values, $values);

            return true;
        });
    }

    /**
     * The pods of the arena; a slot without a row has nothing installed.
     *
     * @throws Exception
     */
    public function layout(?int $arenaId = null): PodLayout {
        $slots = PodLayout::empty()->slots;
        foreach (QueryRows::fetch($this->db, 'SELECT * FROM [arena_pods] WHERE [arena_key] = %i', $arenaId ?? 0) as $row) {
            $index = $row->int('slot');
            $slots[$index] = new PodSlot(
                $index,
                $row->string('name'),
                $row->string('location'),
                $row->bool('installed'),
                PodRole::tryFrom($row->string('role')),
                self::types($row->stringOrNull('types')),
            );
        }

        return new PodLayout($slots);
    }

    /**
     * @throws Exception
     * @throws JsonException
     * @throws Throwable
     */
    public function saveLayout(PodLayout $layout, ?int $arenaId = null): void {
        $this->db->transaction(function () use ($layout, $arenaId): bool {
            $this->db->query('DELETE FROM [arena_pods] WHERE [arena_key] = %i', $arenaId ?? 0);
            foreach ($layout->slots as $slot) {
                $this->db->insert('arena_pods', [
                    'arena_id'  => $arenaId,
                    'slot'      => $slot->index,
                    'name'      => $slot->name,
                    'location'  => $slot->location,
                    'installed' => $slot->installed,
                    'role'      => $slot->role?->value,
                    'types'     => $slot->types === [] ? null : json_encode($slot->types, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
                ]);
            }

            return true;
        });
    }

    /** For `%SQL`, which takes the text as it is: identifiers are quoted here, not by dibi. */
    private function visibleTo(?int $arenaId): string {
        return $arenaId === null
            ? '`arena_id` IS NULL'
            : "((`arena_id` IS NULL AND `origin` = 'central') OR `arena_id` = " . $arenaId . ')';
    }

    /**
     * @return array<int, int> Catalogue pod type => the arena's preset number
     * @throws JsonException
     */
    private static function types(?string $json): array {
        /** @var array<int, int> $types */
        $types = $json === null ? [] : json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $types;
    }

    /**
     * @throws JsonException
     */
    private static function forkOf(string $definition): ModeFork {
        /** @var array<array-key, mixed> $data */
        $data = json_decode($definition, true, 512, JSON_THROW_ON_ERROR);

        return ModeFork::fromArray($data);
    }

    /**
     * @throws JsonException
     */
    private static function mode(string $definition): GameMode {
        /** @var array<array-key, mixed> $data */
        $data = json_decode($definition, true, 512, JSON_THROW_ON_ERROR);

        return GameMode::fromArray($data);
    }
}
