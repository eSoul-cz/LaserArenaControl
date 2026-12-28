<?php

declare(strict_types=1);

namespace App\Groups\Infrastructure;

use App\Core\App;
use App\Models\GameGroup;
use DateTimeImmutable;
use Dibi\Row;
use Lsr\Db\Connection;
use Lsr\Orm\ModelRepository;
use Nette\Caching\Cache;

/**
 * A session group is one row in `game_groups` and one in `session_groups` of the same id: what LaserLiga, photos, prints,
 * tables and tournaments read stays where it was. This is the one place that writes the two, so their names and their
 * state stay equal. The tables of the arena and `game_groups` give the id.
 */
final readonly class GroupMirror
{
    public function __construct(private Connection $db) {
    }

    /** @return int The id of the new group */
    public function create(string $name): int {
        $now = new DateTimeImmutable();
        $this->db->query('INSERT INTO [game_groups] %v', ['name' => $name, 'active' => 1, 'created_at' => $now]);
        $id = $this->db->getInsertId();
        $this->db->query('INSERT INTO [session_groups] %v', ['id' => $id, 'name' => $name, 'active' => 1, 'created_at' => $now]);
        $this->db->query('INSERT INTO [session_group_state] %v', ['group_id' => $id, 'last_activity_at' => $now]);

        return $id;
    }

    /**
     * Make a session group of a group that is none yet.
     *
     * @return bool False when it is one already
     */
    public function adopt(GroupRow $group): bool {
        // Locked, so that two requests opening the group do not fill it twice. What is copied is read here: the old
        // endpoint may have changed the group since `$group` was read.
        $row = $this->db->query(
            'SELECT [name], [active], [created_at] FROM [game_groups] WHERE [id_group] = %i FOR UPDATE',
            $group->id,
        )->fetch();
        if (
            ! $row instanceof Row
            || $this->db->query('SELECT 1 FROM [session_group_state] WHERE [group_id] = %i FOR UPDATE', $group->id)->fetch() !== null
        ) {
            return false;
        }
        // The old drawer let a group go without a name, a session group has one
        $name = (string) $row->name;
        if (trim($name) === '') {
            $name = mb_substr(lang('Skupina %s', format: [$row->created_at->format('d.m.Y H:i')]), 0, 50);
            $this->db->query('UPDATE [game_groups] SET [name] = %s WHERE [id_group] = %i', $name, $group->id);
        }
        $this->db->query(
            'INSERT IGNORE INTO [session_groups] %v',
            ['id' => $group->id, 'name' => $name, 'active' => (int) $row->active, 'created_at' => $row->created_at],
        );
        $lastGame = $this->db->query('SELECT MAX(COALESCE([end], [start])) FROM [games] WHERE [group_id] = %i', $group->id)
            ->fetchSingle();
        $lastActivity = $lastGame > $row->created_at ? $lastGame : $row->created_at;
        $this->db->query(
            'INSERT INTO [session_group_state] %v',
            [
                'group_id'         => $group->id,
                'last_activity_at' => $lastActivity,
                'archived_at'      => $row->active ? null : $lastActivity,
            ],
        );

        return true;
    }

    public function rename(int $id, string $name): void {
        $this->db->query('UPDATE [game_groups] SET [name] = %s WHERE [id_group] = %i', $name, $id);
        $this->db->query('UPDATE [session_groups] SET [name] = %s WHERE [id] = %i', $name, $id);
    }

    /** Archive or bring back */
    public function setActive(int $id, bool $active): void {
        $this->db->query('UPDATE [game_groups] SET [active] = %i WHERE [id_group] = %i', (int) $active, $id);
        $this->db->query('UPDATE [session_groups] SET [active] = %i WHERE [id] = %i', (int) $active, $id);
        $this->db->query(
            'UPDATE [session_group_state] SET %a WHERE [group_id] = %i',
            $active ? ['archived_at' => null, 'last_activity_at' => new DateTimeImmutable()] : ['archived_at' => new DateTimeImmutable()],
            $id,
        );
    }

    /**
     * After the old endpoint of the groups changed one: copy its name and state. The change counts as activity, so that a
     * restored group is not archived again at once.
     *
     * @return int|null The new revision of the session group, null when the group is none
     */
    public function follow(int $id): ?int {
        $this->db->query(
            'UPDATE [session_groups] [s] JOIN [game_groups] [g] ON [g.id_group] = [s.id]
             SET [s.name] = [g.name], [s.active] = [g.active] WHERE [s.id] = %i',
            $id,
        );
        $this->db->query(
            'UPDATE [session_group_state] [s] JOIN [game_groups] [g] ON [g.id_group] = [s.group_id]
             SET [s.archived_at] = IF([g.active] = 1, NULL, COALESCE([s.archived_at], %dt)), [s.last_activity_at] = %dt,
                 [s.revision] = [s.revision] + 1
             WHERE [s.group_id] = %i',
            new DateTimeImmutable(),
            new DateTimeImmutable(),
            $id,
        );
        $revision = $this->db->query('SELECT [revision] FROM [session_group_state] WHERE [group_id] = %i', $id)->fetchSingle();

        return is_numeric($revision) ? (int) $revision : null;
    }

    /** Delete the group, with everything LAC keeps of it */
    public function delete(int $id): void {
        $this->db->query('DELETE FROM [session_groups] WHERE [id] = %i', $id);
        $this->db->query('DELETE FROM [game_groups] WHERE [id_group] = %i', $id);
    }

    /** Forget the cached group models; after the commit */
    public function forget(int ...$ids): void {
        if ($ids === []) {
            return;
        }
        ModelRepository::clearInstances(GameGroup::class);
        GameGroup::clearModelCache();
        GameGroup::clearQueryCache();
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        $tags = ['gameGroups'];
        foreach ($ids as $id) {
            $tags[] = 'group/' . $id . '/games';
            $tags[] = 'group/' . $id . '/players';
        }
        $cache->clean([Cache::Tags => $tags]);
    }
}
