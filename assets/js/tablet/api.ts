/**
 * The tablet's side of LAC (routes/sessionGroups.php, `/public/tablet`). The group's endpoints are those of the drawer
 * under another address: they take the token of the sent group instead of its id, give only what a tablet may see, and a
 * change says what the tablet showed, so that what the operator changed meanwhile holds.
 */
import { langText } from '@/copy';
import type { SessionGroup, TeamKey } from '@/design-system';
import { GroupsApi, type Divide, type PersonPatch, type Send, type TeamPatch } from '@/new-game/groups-v2/api';
import { HttpError, request, type RequestOptions } from '@/utils/http';

export interface TabletSent {
    groupId: number;
    revision: number;
    token: string;
}

export interface TabletState {
    id: number;
    name: string;
    sent: TabletSent | null;
}

/** What the tablet showed of a person before changing them. */
export interface PersonWas {
    name?: string;
    stars?: number | null;
    preferredVest?: number | null;
    teamId?: number | null;
    paused?: boolean;
}

export interface TeamWas {
    name?: string;
    color?: TeamKey;
    paused?: boolean;
}

type Hidden = 'code' | 'free' | 'averageSkill' | 'strength' | 'owed' | 'prepaid' | 'similarTo';

/** A group as LAC gives it to a tablet (App\Groups\Application\TabletView). */
export interface TabletGroup extends Pick<SessionGroup, 'id' | 'name' | 'state' | 'revision' | 'games' | 'queue' | 'suggestion' | 'rotation'> {
    persons: (Omit<SessionGroup['persons'][number], Hidden> & { registered: boolean })[];
    teams: Omit<SessionGroup['teams'][number], 'strength'>[];
    gamesPlayed: (Omit<SessionGroup['gamesPlayed'][number], 'players' | 'otherGroups'> & {
        players: Omit<SessionGroup['gamesPlayed'][number]['players'][number], 'vest' | 'skill'>[];
    })[];
}

/** The shape the drawer's components work with; what a tablet is not given is empty. */
export function toGroup(data: TabletGroup): SessionGroup {
    return {
        ...data,
        people: data.persons.length,
        unpaidPeople: 0,
        playing: data.gamesPlayed.some((game) => game.state === 'playing'),
        lastActivity: null,
        resultsHidden: false,
        payments: [],
        persons: data.persons.map(({ registered, ...person }) => ({
            ...person,
            // Only that there is an account, never which
            code: registered ? '' : null,
            free: false,
            averageSkill: null,
            strength: 0,
            owed: 0,
            prepaid: 0,
            similarTo: [],
        })),
        ranking: { people: [], teams: [] },
        teams: data.teams.map((team) => ({ ...team, strength: 0 })),
        gamesPlayed: data.gamesPlayed.map((game) => ({
            ...game,
            players: game.players.map((player, vest) => ({ ...player, vest, skill: null })),
            otherGroups: [],
        })),
    };
}

const isTabletGroup = (value: unknown): value is TabletGroup => typeof value === 'object' && value !== null && 'persons' in value;

export class TabletApi extends GroupsApi {
    /**
     * @param onLost The token opens nothing any more: the group was taken back or replaced.
     */
    constructor(token: string, onLost: () => void, send: Send = request) {
        super(async <T>(url: string, options: RequestOptions = {}): Promise<T> => {
            try {
                const answer = await send<unknown>(url.replace(/^\/groups\/\d+/, '/public/tablet/group'), {
                    ...options,
                    headers: { 'X-Tablet-Token': token },
                    // A request made as the tablet falls asleep must not stand in the way of the next one.
                    signal: AbortSignal.timeout(15_000),
                });
                return (isTabletGroup(answer) ? toGroup(answer) : answer) as T;
            } catch (error) {
                if (error instanceof HttpError && error.status === 401) onLost();
                if (error instanceof HttpError && (error.body as { values?: { reason?: string } } | null)?.values?.reason === 'operator') {
                    throw new HttpError(error.status, langText('tablet.operator'), '', error.body);
                }
                throw error;
            }
        });
    }

    override rename(id: number, name: string, was = '') {
        return this.patch(`/groups/${id}`, { name, was });
    }

    override updatePerson(id: number, person: number, data: PersonPatch, was: PersonWas = {}) {
        return this.patch(`/groups/${id}/people/${person}`, { ...data, was });
    }

    /** `was`: the team the tablet showed each of the `people` in. */
    override addTeam(id: number, data: { name?: string; color?: TeamKey; people?: number[]; was?: { id: number; teamId: number | null }[] } = {}) {
        return this.post(`/groups/${id}/teams`, data);
    }

    override updateTeam(id: number, team: number, data: TeamPatch, was: TeamWas = {}) {
        return this.patch(`/groups/${id}/teams/${team}`, { ...data, was });
    }

    override removeTeam(id: number, team: number, people: number[] = []) {
        return this.remove(`/groups/${id}/teams/${team}`, { was: { people } });
    }

    /** `was`: all the teams as the tablet showed them; dividing moves everybody. */
    override divide(id: number, data: Divide, was: { id: number; people: number[] }[] = []): Promise<SessionGroup> {
        return this.post(`/groups/${id}/teams/divide`, { ...data, was });
    }

    /** LaserLiga's page of a played game and its QR code. */
    game(code: string) {
        return this.send<{ url: string; qr: string }>(`/groups/0/games/${encodeURIComponent(code)}`);
    }
}

export class DeviceApi {
    constructor(private readonly send: Send = request) {}

    register(name: string) {
        return this.send<{ id: number; name: string; key: string }>('/public/tablet/devices', { method: 'POST', body: { name } });
    }

    state(key: string) {
        return this.send<TabletState>('/public/tablet/device', { headers: { 'X-Tablet-Key': key }, signal: AbortSignal.timeout(10_000) });
    }
}
