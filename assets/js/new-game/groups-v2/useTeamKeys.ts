/**
 * A key of each team that lasts when another composition continues it (a team that has played is replaced, not changed):
 * its card, and what is typed in it, stay.
 */
import { activeTeams, type SessionGroup, type SessionTeam } from '@/design-system';

/** The team an answer made: neither one of `known` nor the one that continues one of them after its people left. */
export const madeTeam = (group: SessionGroup, known: ReadonlySet<number>) =>
    activeTeams(group).find((team) => !known.has(team.id) && (team.continues === null || !known.has(team.continues)));

export type TeamKeyOf = (team: Pick<SessionTeam, 'id' | 'continues'>) => number;

export function useTeamKeys(): TeamKeyOf {
    const keys = new Map<number, number>();
    return (team) => {
        let key = keys.get(team.id);
        if (key === undefined) {
            key = team.continues === null ? team.id : (keys.get(team.continues) ?? team.continues);
            keys.set(team.id, key);
        }
        return key;
    };
}
