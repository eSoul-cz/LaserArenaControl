<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Core\Info;

/**
 * The group whose ranking the staff asked to see on the gate ("Vyhlásit výsledky"). It is kept as a game shown by hand
 * is: the gate shows it for a while, and whatever else the staff sends to the gate takes it away.
 */
final readonly class GroupAnnouncement
{
    public const string KEY = 'gate-group';

    public function __construct(private SessionGroupsSwitch $switch) {
    }

    /** The ranking takes the gate, also from an own event that would keep it off */
    public function show(int $groupId): void {
        Info::set('gate-event', null);
        Info::set(self::KEY, ['group' => $groupId, 'time' => time()]);
    }

    public function clear(): void {
        if ($this->switch->enabled) {
            Info::set(self::KEY, null);
        }
    }

    /**
     * @return array{group:int,time:int}|null The last one asked for and when, whether its time is over or not
     */
    public function last(): ?array {
        if ( ! $this->switch->enabled) {
            return null;
        }
        /** @var array{group:int,time:int}|null $shown */
        // Without a write of the cache: it would bring back an announcement deleted meanwhile
        $shown = Info::fresh(self::KEY);

        return $shown;
    }
}
