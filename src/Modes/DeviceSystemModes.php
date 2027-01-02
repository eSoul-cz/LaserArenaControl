<?php

declare(strict_types=1);

namespace App\Modes;

use App\Agent\AgentStatusReader;
use App\Devices\DeviceType;
use App\Devices\DibiDeviceStore;
use App\Game\Application\UnifiedGamesSwitch;
use App\Models\System;
use App\Models\SystemType;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;

/**
 * The two settings of a system, kept with the registrations of its console's program (`devices`).
 *
 * Whose styles a console holds is a fact about the console: it holds for every registration of the system's program,
 * also a revoked one, until the way back is taken. Whether LAC sets up every game is a choice of the connected program.
 */
final readonly class DeviceSystemModes implements SystemModes
{
    public const string ARENA = 'arena';
    public const string RELEASE = 'release';

    public function __construct(
        private Connection         $db,
        private AgentStatusReader  $status,
        private UnifiedGamesSwitch $unifiedGames,
    ) {
    }

    public function releaseStyles(System $system): bool {
        return $system->type === SystemType::EVO6 && QueryRows::fetch(
            $this->db,
            'SELECT 1 AS [found] FROM %n WHERE [type] = %s AND [id_system] = %i AND [console_styles] = %s LIMIT 1',
            DibiDeviceStore::TABLE,
            DeviceType::AGENT->value,
            (int) $system->id,
            self::RELEASE,
        ) !== [];
    }

    public function automaticUnavailable(System $system): ?string {
        if ($system->type !== SystemType::EVO6) {
            return 'evo5';
        }
        if ( ! $this->releaseStyles($system)) {
            return 'ownStyles';
        }

        return $this->automaticOn($system) ? $this->missing($system)[0] ?? null : 'off';
    }

    /** What the staff chose; whether it can be used now is {@see self::automaticUnavailable()} */
    public function automaticOn(System $system): bool {
        return QueryRows::fetch(
            $this->db,
            'SELECT 1 AS [found] FROM %n WHERE [type] = %s AND [id_system] = %i AND [revoked_at] IS NULL AND [automatic_modes] = 1 LIMIT 1',
            DibiDeviceStore::TABLE,
            DeviceType::AGENT->value,
            (int) $system->id,
        ) !== [];
    }

    /**
     * Everything the system lacks for automatic modes, apart from whose styles its console holds and from the switch
     * itself: `evo5`, `noProgram`, `noWriter`, `legacyTables`.
     *
     * @return list<'evo5'|'noProgram'|'noWriter'|'legacyTables'>
     */
    public function missing(System $system): array {
        if ($system->type !== SystemType::EVO6) {
            return ['evo5'];
        }
        $missing = [];
        $status = $this->status->forSystem((int) $system->id);
        // Who drives is what LMXControl itself says, and the settings' switch only while it does not say
        if ( ! $status->drivesConsole() || ! $status->isOnline()) {
            $missing[] = 'noProgram';
        }
        // The program says so only while the console's tables are linked and it may write into them
        if ($status->connection === null || ! in_array('profileWriter', $status->connection->capabilities, true)) {
            $missing[] = 'noWriter';
        }
        if ( ! $this->unifiedGames->enabled) {
            $missing[] = 'legacyTables';
        }

        return $missing;
    }

    /**
     * The way a system is set up (true) and the way back (false). The way back switches the automatic modes off too.
     */
    public function setReleaseStyles(System $system, bool $release): void {
        $values = ['console_styles' => $release ? self::RELEASE : self::ARENA];
        if ( ! $release) {
            $values['automatic_modes'] = false;
        }
        $this->db->query(
            'UPDATE %n SET %a WHERE [type] = %s AND [id_system] = %i',
            DibiDeviceStore::TABLE,
            $values,
            DeviceType::AGENT->value,
            (int) $system->id,
        );
    }

    public function setAutomatic(System $system, bool $on): void {
        $this->db->query(
            'UPDATE %n SET [automatic_modes] = %b WHERE [type] = %s AND [id_system] = %i AND [revoked_at] IS NULL',
            DibiDeviceStore::TABLE,
            $on,
            DeviceType::AGENT->value,
            (int) $system->id,
        );
    }
}
