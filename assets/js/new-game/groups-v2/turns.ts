/**
 * The overview of "Střídání": who has played and has prepared how many games, who has waited longest, and who played
 * with and against whom. Read off the group as LAC answers it; who is on turn and the rounds are the server's.
 */
import { activeTeams, type Person, type SessionGroup, type SessionTeam } from '@/design-system';

export interface Meeting {
    name: string;
    games: number;
}

interface Turn {
    /** Finished games. */
    played: number;
    /** Games in the line and the one loaded on the vests. */
    prepared: number;
    /** When their last game started: running or finished; null before the first one. */
    last: string | null;
    /** The most often met first. */
    against: Meeting[];
}

export interface PersonTurn extends Turn {
    person: Person;
    with: Meeting[];
}

export interface TeamTurn extends Turn {
    team: SessionTeam;
}

/** Never played before everybody else; then the earliest last game. */
const longer = (a: string | null, b: string | null) => (a === null ? 0 : Date.parse(a)) - (b === null ? 0 : Date.parse(b));

function meetings<T extends number | string>(met: Map<T, number>, name: (key: T) => string): Meeting[] {
    return [...met].map(([key, games]) => ({ name: name(key), games })).sort((a, b) => b.games - a.games || a.name.localeCompare(b.name));
}

/**
 * The people of the group, the next to play first: those on a pause last, then those on turn, then who has had the
 * fewest games, the running one counted (of equals the one with none prepared, then the one not in the arena), then who
 * has waited longest.
 */
export function personTurns(group: SessionGroup): PersonTurn[] {
    const persons = new Map(group.persons.map((person) => [person.id, person]));
    const last = new Map<number, string>();
    const loaded = new Map<number, number>();
    /** In the arena now: that game is neither a finished one nor one to come, and counts in the order all the same. */
    const running = new Set<number>();
    const together = new Map(group.persons.map((person) => [person.id, new Map<number, number>()]));
    const opposed = new Map(group.persons.map((person) => [person.id, new Map<number, number>()]));

    for (const game of group.gamesPlayed) {
        const players = game.players.filter((player) => player.personId !== null && persons.has(player.personId));
        for (const { personId, color } of players) {
            const id = personId!;
            // A loaded game has not been played yet
            if (game.state === 'loaded') {
                loaded.set(id, 1);
                continue;
            }
            if (game.state === 'playing') running.add(id);
            if (game.start !== null && longer(last.get(id) ?? null, game.start) < 0) last.set(id, game.start);
            for (const other of players) {
                if (other.personId === id) continue;
                // Without teams everybody plays against everybody
                const met = (!game.solo && other.color === color ? together : opposed).get(id)!;
                met.set(other.personId!, (met.get(other.personId!) ?? 0) + 1);
            }
        }
    }

    const name = (id: number) => persons.get(id)!.displayName;
    const inArena = (turn: PersonTurn) => Number(running.has(turn.person.id));
    return group.persons
        .map((person) => ({
            person,
            played: person.played,
            prepared: person.queued + (loaded.get(person.id) ?? 0),
            last: last.get(person.id) ?? null,
            with: meetings(together.get(person.id)!, name),
            against: meetings(opposed.get(person.id)!, name),
        }))
        .sort(
            (a, b) =>
                Number(a.person.paused) - Number(b.person.paused) ||
                Number(b.person.onTurn) - Number(a.person.onTurn) ||
                a.played + a.prepared + inArena(a) - b.played - b.prepared - inArena(b) ||
                // Of two with as many, the one with nothing coming first
                a.prepared - b.prepared ||
                inArena(a) - inArena(b) ||
                longer(a.last, b.last) ||
                name(a.person.id).localeCompare(name(b.person.id)),
        );
}

/** The teams that still play and have people, ordered like the people. */
export function teamTurns(group: SessionGroup): TeamTurn[] {
    const names = new Map(group.teams.map((team) => [team.id, team.name]));
    const running = new Set(group.gamesPlayed.flatMap((game) => (game.state === 'playing' ? game.sides.map((side) => side.teamId) : [])));
    const inArena = (turn: TeamTurn) => Number(running.has(turn.team.id));
    return activeTeams(group)
        .filter((team) => team.people.length > 0)
        .map((team) => {
            let last: string | null = null;
            let prepared = group.queue.filter((game) => game.sides.some((side) => side.teamId === team.id)).length;
            const opposed = new Map<string, number>();
            for (const game of group.gamesPlayed) {
                if (!game.sides.some((side) => side.teamId === team.id)) continue;
                if (game.state === 'loaded') {
                    prepared++;
                    continue;
                }
                if (game.start !== null && longer(last, game.start) < 0) last = game.start;
                for (const side of game.sides) {
                    // A side that is no team goes by the name it played under
                    if (side.teamId === team.id) continue;
                    const name = (side.teamId !== null && names.get(side.teamId)) || side.name;
                    opposed.set(name, (opposed.get(name) ?? 0) + 1);
                }
            }
            return { team, played: team.games, prepared, last, against: meetings(opposed, (side) => side) };
        })
        .sort(
            (a, b) =>
                Number(a.team.paused) - Number(b.team.paused) ||
                a.played + a.prepared + inArena(a) - b.played - b.prepared - inArena(b) ||
                inArena(a) - inArena(b) ||
                longer(a.last, b.last) ||
                a.team.name.localeCompare(b.team.name),
        );
}

/**
 * Who has waited longest for a game, out of those who have nothing coming: not on a pause, not playing, nothing
 * prepared. Everybody who never played waits equally long.
 */
export function longestWaiting(turns: readonly PersonTurn[]): { people: Person[]; since: string | null } {
    const free = turns.filter((turn) => !turn.person.paused && !turn.person.playing && turn.prepared === 0);
    const since = free.reduce<string | null | undefined>(
        (found, turn) => (found === undefined || longer(turn.last, found) < 0 ? turn.last : found),
        undefined,
    );
    return { people: free.filter((turn) => turn.last === since).map((turn) => turn.person), since: since ?? null };
}
