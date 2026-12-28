// @vitest-environment happy-dom
import { loadTexts } from '@/copy';
import { HttpError, type RequestOptions } from '@/utils/http';
import { beforeAll, describe, expect, it } from 'vitest';
import { TabletApi, type TabletGroup } from './api';

type Body = Record<string, never> & {
    teamId?: number | null;
    stars?: number;
    name?: string;
    was: { teamId?: number | null; stars?: number | null; name?: string; people?: number[] } & { id: number; people: number[] }[];
};

/** LAC as far as the operator's version goes: a write is taken only over what is there, and a played team is continued. */
class Lac {
    revision = 1;
    persons = [1, 2, 3, 4].map((id) => ({
        id,
        displayName: `P${id}`,
        registered: false,
        stars: null as number | null,
        preferredVest: null,
        paused: false,
        teamId: (id < 4 ? 11 : 12) as number | null,
        played: 1,
        queued: 0,
        playing: false,
        onTurn: false,
        round: null,
        last: null,
    }));
    teams = [this.newTeam(11, 'Draci', [1, 2, 3], null), this.newTeam(12, 'Sokoli', [4], null)];
    private next = 20;

    newTeam(id: number, name: string, people: number[], continues: number | null) {
        return { id, name, color: 0, people, paused: false, retired: false, continues, games: 1, sort: continues ?? id, last: null };
    }

    /** Everybody has played: another composition is another team that continues it. */
    private compose(teamId: number, people: number[]) {
        const team = this.teams.find((item) => item.id === teamId)!;
        team.retired = true;
        const made = this.newTeam(this.next++, team.name, people, team.id);
        this.teams.push(made);
        for (const person of this.persons) if (people.includes(person.id)) person.teamId = made.id;
    }

    move(personId: number, to: number | null) {
        const person = this.persons.find((item) => item.id === personId)!;
        const from = this.teams.find((team) => team.id === person.teamId);
        person.teamId = to;
        if (from)
            this.compose(
                from.id,
                from.people.filter((id) => id !== personId),
            );
        if (to !== null) this.compose(to, [...this.teams.find((team) => team.id === to)!.people, personId]);
        this.revision++;
    }

    answer(): TabletGroup {
        return structuredClone({
            id: 4,
            name: 'Oslava',
            revision: this.revision,
            persons: this.persons,
            teams: this.teams,
            gamesPlayed: [],
            queue: [],
            suggestion: null,
            rotation: { round: 0 },
            phone: false,
        }) as unknown as TabletGroup;
    }

    send = async <T>(url: string, options: RequestOptions = {}): Promise<T> => {
        if (!options.method) return this.answer() as T;
        const body = options.body as unknown as Body;
        const refuse = () => {
            throw new HttpError(409, 'refused', '', { values: { reason: 'operator' } });
        };
        const person = this.persons.find((item) => url === `/public/tablet/group/people/${item.id}`);
        const active = this.teams.filter((team) => !team.retired);
        if (person && body.teamId !== undefined) {
            if (body.was.teamId !== person.teamId) refuse();
            if (body.teamId !== null && !active.some((team) => team.id === body.teamId)) refuse();
            this.move(person.id, body.teamId);
        } else if (person) {
            if (body.stars !== undefined && body.was.stars !== person.stars) refuse();
            person.stars = body.stars!;
            this.revision++;
        } else if (url.endsWith('/teams/divide')) {
            const seen = JSON.stringify(body.was.map((team) => [team.id, [...team.people].sort()]).sort());
            if (seen !== JSON.stringify(active.map((team) => [team.id, [...team.people].sort()]).sort())) refuse();
            this.revision++;
        } else {
            const team = active.find((item) => url === `/public/tablet/group/teams/${item.id}`) ?? refuse();
            if (body.was.name !== team!.name) refuse();
            if (options.method === 'DELETE') {
                if (JSON.stringify([...body.was.people!].sort()) !== JSON.stringify([...team!.people].sort())) refuse();
                team!.retired = true;
                for (const member of this.persons) if (member.teamId === team!.id) member.teamId = null;
            } else team!.name = body.name!;
            this.revision++;
        }
        return this.answer() as T;
    };
}

/** A tablet that shows the group; what is asked of it next is asked over this picture, one write after another. */
async function tablet() {
    const lac = new Lac();
    const api = new TabletApi('token', () => {}, lac.send);
    const group = await api.get(4);
    const active = group.teams.filter((team) => !team.retired);
    return { lac, api, shown: group.revision, teamsWas: active.map((team) => ({ id: team.id, people: [...team.people] })) };
}
const teamOf = (lac: Lac, person: number) => lac.teams.find((team) => !team.retired && team.people.includes(person))?.name ?? null;

beforeAll(() => loadTexts(['tablet']));

describe('a tablet’s quick changes, each asked before the one before it was answered', () => {
    it('moves two people out of a team that has played, into one that has played', async () => {
        const { lac, api, shown } = await tablet();
        await api.updatePerson(4, 1, { teamId: 12 }, { teamId: 11 }, shown);
        await api.updatePerson(4, 2, { teamId: 12 }, { teamId: 11 }, shown);
        expect([teamOf(lac, 1), teamOf(lac, 2), teamOf(lac, 3)]).toEqual(['Sokoli', 'Sokoli', 'Draci']);
        // And back again, over a picture that never showed the first move
        await api.updatePerson(4, 1, { teamId: 11 }, { teamId: 11 }, shown);
        expect(teamOf(lac, 1)).toBe('Draci');
    });

    it('divides right after a drag, renames and removes what it just changed', async () => {
        const { lac, api, shown, teamsWas } = await tablet();
        await api.updatePerson(4, 1, { teamId: null }, { teamId: 11 }, shown);
        await api.divide(4, { who: 'all', size: 2, fill: false, create: true, fair: false }, teamsWas, shown);
        await api.updateTeam(4, 11, { name: 'Draci 2' }, { name: 'Draci' }, shown);
        await api.updateTeam(4, 11, { name: 'Draci 3' }, { name: 'Draci' }, shown);
        await api.removeTeam(4, 11, { name: 'Draci', people: [1, 2, 3] }, shown);
        expect(lac.teams.filter((team) => !team.retired).map((team) => team.name)).toEqual(['Sokoli']);
    });

    it('sets the stars twice', async () => {
        const { lac, api, shown } = await tablet();
        await api.updatePerson(4, 1, { stars: 3 }, { stars: null }, shown);
        await api.updatePerson(4, 1, { stars: 4 }, { stars: null }, shown);
        expect(lac.persons[0]!.stars).toBe(4);
    });

    it('is still refused over what the operator changed meanwhile', async () => {
        const { lac, api, shown, teamsWas } = await tablet();
        await api.updatePerson(4, 1, { teamId: 12 }, { teamId: 11 }, shown);
        lac.move(2, null);
        await expect(api.updatePerson(4, 2, { teamId: 12 }, { teamId: 11 }, shown)).rejects.toThrow(HttpError);
        await expect(api.divide(4, { who: 'all', size: 2, fill: false, create: true, fair: false }, teamsWas, shown)).rejects.toThrow(HttpError);
        expect(teamOf(lac, 2)).toBeNull();
    });

    it('does not take over as its own what the operator changed and its write’s answer brought', async () => {
        const { lac, api } = await tablet();
        lac.teams.push(lac.newTeam(13, 'Rysi', [], null));
        const shown = (await api.get(4)).revision;
        // The operator renames a team the tablet does not touch and adds somebody to the one it drags a person to
        lac.teams.find((team) => team.id === 13)!.name = 'Operátor';
        lac.persons.push({ ...lac.persons[3]!, id: 5, displayName: 'P5' });
        lac.teams.find((team) => team.id === 12)!.people.push(5);
        lac.revision++;
        await api.updatePerson(4, 1, { teamId: 12 }, { teamId: 11 }, shown);

        await expect(api.removeTeam(4, 13, { name: 'Rysi', people: [] }, shown)).rejects.toThrow(HttpError);
        await expect(api.removeTeam(4, 12, { name: 'Sokoli', people: [4] }, shown)).rejects.toThrow(HttpError);
        expect(lac.teams.filter((team) => !team.retired).map((team) => team.name)).toContain('Operátor');
    });
});
