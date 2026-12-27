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
 * With the switch on nothing writes the legacy tables. With it off the old code does, so the application that starts
 * with the switch off takes a checksum of them ({@see self::switchedOff()}); the one that starts with it on again
 * compares, and a database changed in between is not verified until `games:cutover` moved the changes. Checksumming
 * reads the whole tables (under half a second for 28 000 games), so no request does it after that one comparison.
 *
 * The record also goes with the database it was taken from: a dump loaded over it replaces `page_info` and its mark.
 */
final class CutoverState
{
    public const string TABLE = 'unified_cutover';
    private const string MARK = 'unified_cutover';
    private const array LEGACY_SYSTEMS = [System::Evo5, System::Evo6];
    private const array CHECKSUMMED = [
        'evo5_games', 'evo5_players', 'evo5_teams', 'evo5_hits', 'evo6_games', 'evo6_players', 'evo6_teams', 'evo6_hits',
    ];
    /** MariaDB: table does not exist, before the installer ran */
    private const int NO_TABLE = 1146;

    private const string VERIFIED = 'verified';
    /** The application ran with the switch off since; `content` holds the checksum from before */
    private const string OFF = 'off';
    /** The legacy tables changed while the switch was off */
    private const string STALE = 'stale';
    /** A repeated cutover is writing the new tables: what differs there from the verification is its own work */
    public const string MOVING = 'moving';

    /** Token of the record whose counts of the legacy tables this process has checked */
    private ?string $checked = null;
    private bool $served = false;
    /** This process took the checksum for the start with the switch off */
    private bool $tookChecksum = false;

    public function __construct(private readonly Connection $db) {
    }

    /**
     * Whether the database is verified now. For everything that writes with the switch on: a dump may have been loaded
     * since the last question.
     *
     * @throws Exception
     * @throws JsonException
     */
    public function verified(): bool {
        $record = $this->record();
        if ($record === null) {
            return ! $this->hasLegacyGames();
        }
        if ($record['state'] === self::VERIFIED && $this->checked === $record['token']) {
            return true;
        }
        $matches = $this->matches($record);
        if ($record['state'] === self::OFF) {
            // The first question with the switch on again: the answer is stored, so that the tables are read once
            $this->db->query(
                'UPDATE %n SET [state] = %s WHERE [state] = %s',
                self::TABLE,
                $matches ? self::VERIFIED : self::STALE,
                self::OFF,
            );
        } elseif ($matches) {
            $this->checked = $record['token'];
        }

        return $matches;
    }

    /**
     * Whether the legacy tables are still what the record says, storing nothing: the cutover may ask with the switch off.
     *
     * @param array{state: string, fingerprint: string, content: string, ...} $record
     *
     * @throws Exception
     */
    public function matches(array $record): bool {
        return match ($record['state']) {
            self::VERIFIED => $record['fingerprint'] === $this->fingerprint(),
            self::OFF      => $record['content'] === $this->content(),
            default        => false,
        };
    }

    /**
     * {@see self::verified()} for the pages, which only read: a yes is remembered for the life of the process, so that
     * a page costs no query for it. Every write asks anew.
     *
     * @throws Exception
     * @throws JsonException
     */
    public function mayServe(): bool {
        return $this->served = $this->served || $this->verified();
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
     * The application starts with the switch off: what the legacy tables hold now is what the move saw.
     *
     * @throws Exception
     * @throws JsonException
     */
    public function switchedOff(): void {
        if (($this->record()['state'] ?? null) !== self::VERIFIED) {
            return;
        }
        $this->db->query(
            'UPDATE %n SET [state] = %s, [content] = %s WHERE [state] = %s',
            self::TABLE,
            self::OFF,
            $this->content(),
            self::VERIFIED,
        );
        $this->tookChecksum = true;
    }

    /**
     * The installer changed the schema or rows of the legacy tables after {@see self::switchedOff()}: its own work is
     * no change of the old version's.
     *
     * @throws Exception
     */
    public function installed(): void {
        if ($this->tookChecksum) {
            $this->db->query('UPDATE %n SET [content] = %s WHERE [state] = %s', self::TABLE, $this->content(), self::OFF);
        }
    }

    /**
     * A repeated cutover is about to write the new tables: not verified, and no longer to be compared with what the
     * staff edited.
     *
     * @throws Exception
     */
    public function moving(): void {
        $this->db->query('UPDATE %n SET [state] = %s', self::TABLE, self::MOVING);
    }

    /**
     * @return array{verifiedAt: DateTimeImmutable, token: string, fingerprint: string, content: string, state: string,
     *         summary: array<array-key, mixed>}|null Null when this database was never verified, or a dump was loaded
     *         over it since
     * @throws Exception
     * @throws JsonException
     */
    public function record(): ?array {
        try {
            $rows = QueryRows::fetch(
                $this->db,
                'SELECT [c.verified_at], [c.token], [c.fingerprint], [c.content], [c.state], [c.summary] FROM %n [c]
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
            'token'       => $rows[0]->string('token'),
            'fingerprint' => $rows[0]->string('fingerprint'),
            'content'     => $rows[0]->string('content'),
            'state'       => $rows[0]->string('state'),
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
            "REPLACE INTO %n ([id], [token], [verified_at], [fingerprint], [content], [state], [summary])
             VALUES (1, %s, %dt, %s, '', %s, %s)",
            self::TABLE,
            $token,
            new DateTimeImmutable(),
            $fingerprint,
            self::VERIFIED,
            json_encode($summary, JSON_THROW_ON_ERROR),
        );
        $this->db->query('REPLACE INTO [page_info] ([key], [value]) VALUES (%s, %s)', self::MARK, $token);
    }

    /**
     * How many legacy games there are, the newest one and the last import: cheap enough to ask once per process.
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
     * A checksum of every row of the legacy game tables, of the stored columns. Not CHECKSUM TABLE: on MariaDB it takes
     * in what a virtual column (`kd` of the players) left in the table's buffer, so that reading a row changes it.
     *
     * @throws Exception
     */
    public function content(): string {
        $columns = [];
        foreach (
            QueryRows::fetch(
                $this->db,
                'SELECT [table_name] AS [t], [column_name] AS [c] FROM [information_schema.columns]
                 WHERE [table_schema] = DATABASE() AND [table_name] IN %in AND [is_generated] = %s
                 ORDER BY [ordinal_position]',
                self::CHECKSUMMED,
                'NEVER',
            ) as $row
        ) {
            $columns[$row->string('t')][] = 'QUOTE(`' . $row->string('c') . '`)';
        }
        $sums = [];
        foreach (self::CHECKSUMMED as $table) {
            $sums[] = QueryRows::fetch(
                $this->db,
                'SELECT CONCAT(COUNT(*), %s, COALESCE(SUM(CRC32(CONCAT_WS(%s, ' . implode(', ', $columns[$table]) . '))), 0))
                 AS [sum] FROM %n',
                ':',
                ',',
                $table,
            )[0]->string('sum');
        }

        return implode(' ', $sums);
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
