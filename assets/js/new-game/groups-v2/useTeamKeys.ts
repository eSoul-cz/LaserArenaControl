/**
 * A key of each team that lasts when another composition continues it (a team that has played is replaced, not changed):
 * its card, and what is typed in it, stay.
 */
import type { SessionTeam } from '@/design-system';

export function useTeamKeys() {
    const keys = new Map<number, number>();
    return (team: Pick<SessionTeam, 'id' | 'continues'>): number => {
        let key = keys.get(team.id);
        if (key === undefined) {
            key = team.continues === null ? team.id : (keys.get(team.continues) ?? team.continues);
            keys.set(team.id, key);
        }
        return key;
    };
}
