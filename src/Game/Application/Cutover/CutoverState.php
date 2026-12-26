<?php

declare(strict_types=1);

namespace App\Game\Application\Cutover;

use DateTimeImmutable;
use Dibi\Exception;
use JsonException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\System;
use RuntimeException;

/**
 * Whether the games of this database were moved to the unified tables and verified (`games:cutover`).
 *
 * The switch to the unified tables (`LAC_UNIFIED_GAMES`) may only be on for such a database: with the switch on and an
 * unverified one, the pages would show an empty or an old list and new results would be written beside games not moved
 * yet. A database without legacy games (a new installation) has nothing to move and counts as verified.
 *
 * The record holds the state of the legacy tables at the verification: games stored into them afterwards (the switch was
 * turned off again, or another copy of the database was loaded) take the verification back. Its token is also kept in
 * `page_info`, which every dump of an arena's database replaces.
 */
final class CutoverState
{
    public const string TABLE = 'unified_cutover';
    private const string MARK = 'unified_cutover';
    private const array LEGACY_SYSTEMS = [System::Evo5, System::Evo6];
    /** MariaDB: table does not exist, before the installer ran */
    private const int NO_TABLE = 1146;

    private bool $verified = false;

    public function __construct(private readonly Connection $db) {
    }

    /**
     * The positive answer is remembered: with the switch on nothing writes the legacy tables, and a worker process
     * starts again after a database is replaced.
     *
     * @throws Exception
     * @throws JsonException
     */
    public function verified(): bool {
        if ($this->verified) {
            return true;
        }
        $record = $this->record();
        if ($record !== null && $record['fingerprint'] === $this->fingerprint()) {
            return $this->verified = true;
        }

        return $this->verified = ! $this->hasLegacyGames();
    }

    /**
     * For whatever writes the new tables with the switch on, outside the cutover itself.
     *
     * @throws RuntimeException When this database is not verified
     * @throws Exception
     * @throws JsonException
     */
    public function assertVerified(): void {
        if ( ! $this->verified()) {
            throw new RuntimeException(
                'LAC_UNIFIED_GAMES is on, but the games of this database were not moved and verified: run '
                . 'bin/console games:cutover, or turn the switch off. Nothing was written.',
            );
        }
    }

    /**
     * @return array{verifiedAt: DateTimeImmutable, fingerprint: string, summary: array<array-key, mixed>}|null Null
     *         when this database was never verified, or a dump was loaded over it since
     * @throws Exception
     * @throws JsonException
     */
    public function record(): ?array {
        try {
            $rows = QueryRows::fetch(
                $this->db,
                'SELECT [c.verified_at], [c.fingerprint], [c.summary] FROM %n [c]
                 JOIN [page_info] [p] ON [p.key] = %s AND [p.value] = [c.token]',
                self::TABLE,
                self::MARK,
            );
        } catch (Exception $e) {
            if ($e->getCode() === self::NO_TABLE) {
                return null;
            }
            throw $e;
        }
        if ($rows === []) {
            return null;
        }
        $summary = json_decode($rows[0]->string('summary'), true, 512, JSON_THROW_ON_ERROR);
        if ( ! is_array($summary)) {
            throw new RuntimeException('The record of the cutover is damaged.');
        }

        return [
            'verifiedAt'  => new DateTimeImmutable($rows[0]->string('verified_at')),
            'fingerprint' => $rows[0]->string('fingerprint'),
            'summary'     => $summary,
        ];
    }

    /**
     * @param array<string, mixed> $summary
     *
     * @throws Exception
     * @throws JsonException
     */
    public function markVerified(array $summary, string $fingerprint): void {
        $token = bin2hex(random_bytes(16));
        $this->db->query(
            'REPLACE INTO %n ([id], [token], [verified_at], [fingerprint], [summary]) VALUES (1, %s, %dt, %s, %s)',
            self::TABLE,
            $token,
            new DateTimeImmutable(),
            $fingerprint,
            json_encode($summary, JSON_THROW_ON_ERROR),
        );
        $this->db->query('REPLACE INTO [page_info] ([key], [value]) VALUES (%s, %s)', self::MARK, $token);
        $this->verified = true;
    }

    /**
     * The state of the legacy game tables: games, the newest one and the last import. Only an import changes it.
     *
     * @throws Exception
     */
    public function fingerprint(): string {
        $state = [];
        foreach (self::LEGACY_SYSTEMS as $system) {
            $row = QueryRows::fetch(
                $this->db,
                'SELECT COUNT(*) AS [games], MAX([id_game]) AS [newest], MAX([import_time]) AS [imported] FROM %n',
                $system->value . '_games',
            )[0];
            $state[] = $system->value . ':' . $row->int('games') . ':' . $row->int('newest') . ':' . $row->string('imported');
        }

        return implode(' ', $state);
    }

    /**
     * @throws Exception
     */
    private function hasLegacyGames(): bool {
        foreach (self::LEGACY_SYSTEMS as $system) {
            try {
                if (QueryRows::fetch($this->db, 'SELECT [id_game] FROM %n LIMIT 1', $system->value . '_games') !== []) {
                    return true;
                }
            } catch (Exception $e) {
                if ($e->getCode() !== self::NO_TABLE) {
                    throw $e;
                }
            }
        }

        return false;
    }
}
