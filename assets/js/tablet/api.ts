/**
 * The tablet's side of LAC (routes/sessionGroups.php, `/public/tablet`). The group's endpoints are those of the drawer
 * under another address: they take the token of the sent group instead of its id, give only what a tablet shows, and a
 * change says what the tablet showed, so that what the operator changed meanwhile holds.
 */
import { langText } from '@/copy';
import {
    nameKey,
    type Person,
    type PlayerRecord,
    type QueuedGame,
    type SessionGame,
    type SessionGroup,
    type SessionTeam,
    type TeamKey,
} from '@/design-system';
import { GroupsApi, type Divide, type NewPerson, type PersonPatch, type SameName, type Send, type TeamPatch } from '@/new-game/groups-v2/api';
import { HttpError, request, type RequestOptions } from '@/utils/http';
import { OwnWrites, type Named } from './own';

export interface TabletSent {
    groupId: number;
    revision: number;
    token: string;
}

export interface TabletState {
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

/** A group as LAC gives it to a tablet (App\Groups\Application\Tablet\TabletGroup): every field of it. */
export interface TabletGroup extends Pick<SessionGroup, 'id' | 'name' | 'revision' | 'suggestion' | 'rotation' | 'phone'> {
    persons: (Pick<
        Person,
        'id' | 'displayName' | 'stars' | 'preferredVest' | 'paused' | 'teamId' | 'played' | 'queued' | 'playing' | 'onTurn' | 'round' | 'last'
    > & {
        registered: boolean;
    })[];
    teams: Pick<SessionTeam, 'id' | 'name' | 'color' | 'people' | 'paused' | 'retired' | 'continues' | 'games' | 'sort' | 'last'>[];
    gamesPlayed: (Pick<SessionGame, 'code' | 'number' | 'start' | 'state' | 'mode' | 'solo'> & {
        sides: Pick<SessionGame['sides'][number], 'name' | 'score'>[];
        players: Pick<SessionGame['players'][number], 'name' | 'color' | 'score' | 'position'>[];
    })[];
    queue: Pick<QueuedGame, 'id' | 'sort' | 'addedBy' | 'solo' | 'sides'>[];
}

/** A registered player as the tablet's search answers (App\Groups\Application\Tablet\TabletFound). */
export interface TabletFound {
    nickname: string;
    /** An opaque reference to the account. */
    account: string;
    /** A part of the e-mail, only when another offered account has the same name. */
    email: string | null;
}

/** The shape the drawer's components work with; what a tablet is not given is empty. */
export function toGroup(data: TabletGroup): SessionGroup {
    return {
        ...data,
        state: 'active',
        people: data.persons.length,
        games: data.gamesPlayed.length,
        unpaidPeople: 0,
        playing: data.gamesPlayed.some((game) => game.state === 'playing'),
        lastActivity: null,
        resultsHidden: false,
        payments: [],
        persons: data.persons.map(({ registered, ...person }) => ({
            ...person,
            name: person.displayName,
            label: null,
            // Only that there is an account, never which
            code: registered ? '' : null,
            addedBy: 'staff',
            free: false,
            averageSkill: null,
            strength: 0,
            owed: 0,
            prepaid: 0,
            similarTo: [],
        })),
        ranking: { people: [], teams: [] },
        teams: data.teams.map((team) => ({ ...team, fixed: team.games > 0, strength: 0, rated: false })),
        gamesPlayed: data.gamesPlayed.map((game) => ({
            ...game,
            sides: game.sides.map((side) => ({ ...side, color: 0, teamId: null, position: null })),
            players: game.players.map((player, vest) => ({ ...player, vest, personId: null, skill: null })),
            otherGroups: [],
        })),
        queue: data.queue.map((game) => ({ ...game, origin: 'teams' })),
    };
}

const isTabletGroup = (value: unknown): value is TabletGroup => typeof value === 'object' && value !== null && 'persons' in value;

/** The fields that say who is in which team: of these teams and the moved people, and of the teams the write made. */
const membership =
    (teams: (number | null)[]): Named =>
    (field, after, before, moved) => {
        const [, kind, id, of] = /^([pt])(\d+)\.(\w+)$/.exec(field) ?? [];
        if (kind === 'p') return of === 'team' && moved.has(Number(id));
        return kind === 't' && (teams.includes(Number(id)) ? of === 'people' : !before.has(`t${id}.name`) && after.has(`t${id}.name`));
    };

export class TabletApi extends GroupsApi {
    private readonly own: OwnWrites;

    /**
     * @param onLost The token opens nothing any more: the group was taken back or replaced.
     */
    constructor(token: string, onLost: () => void, send: Send = request) {
        const own = new OwnWrites();
        super(async <T>(url: string, options: RequestOptions = {}): Promise<T> => {
            try {
                const answer = await send<unknown>(url.replace(/^\/groups\/\d+/, '/public/tablet/group'), {
                    ...options,
                    headers: { 'X-Tablet-Token': token },
                    // A request made as the tablet falls asleep must not stand in the way of the next one.
                    signal: AbortSignal.timeout(15_000),
                });
                if (!isTabletGroup(answer)) return answer as T;
                const group = toGroup(answer);
                own.see(group);
                return group as T;
            } catch (error) {
                if (error instanceof HttpError && error.status === 401) onLost();
                if (error instanceof HttpError && (error.body as { values?: { reason?: string } } | null)?.values?.reason === 'operator') {
                    throw new HttpError(error.status, langText('tablet.operator'), '', error.body);
                }
                throw error;
            }
        });
        this.own = own;
    }

    /** A write, keeping what it changed of what it names. `moved`: whom it put into or out of a team. */
    private async write(named: Named, send: () => Promise<SessionGroup>, moved?: (after: SessionGroup) => readonly number[]): Promise<SessionGroup> {
        const before = this.own.latest;
        const after = await send();
        if (before) this.own.record(before, after, named, moved && new Set(moved(after)));
        return after;
    }

    /** The id a team has now, when another composition continued it since it was shown. */
    private live(teamId: number): number;
    private live(teamId: number | null): number | null;
    private live(teamId: number | null): number | null {
        return teamId === null ? null : this.own.team(this.own.key(teamId));
    }

    private keyOrNull(teamId: number | null): number | null {
        return teamId === null ? null : this.own.key(teamId);
    }

    /** The team a person was shown in, as it is as the write reaches LAC. */
    private teamWas(person: number, teamId: number | null, shown: number): number | null {
        const key = this.own.now(`p${person}.team`, this.keyOrNull(teamId), shown);
        return key === null ? null : this.own.team(key);
    }

    private personWas(person: number, was: PersonWas, shown: number): PersonWas {
        return Object.fromEntries(
            Object.entries(was).map(([field, value]) => [
                field,
                field === 'teamId' ? this.teamWas(person, value as number | null, shown) : this.own.now(`p${person}.${field}`, value, shown),
            ]),
        );
    }

    override async findPlayers(search: string): Promise<PlayerRecord[]> {
        const found = await this.send<TabletFound[]>(`/groups/0/players?search=${encodeURIComponent(search)}`);
        // The reference stands for the account where the drawer has its code.
        return found.map(({ nickname, account, email }) => ({ nickname, code: account, rank: 0, noCode: true, hint: email ?? undefined }));
    }

    override rename(id: number, name: string, was = '', shown = this.own.latest?.revision ?? 0) {
        return this.write(
            (field) => field === 'name',
            () => this.patch(`/groups/${id}`, { name, was: this.own.now('name', was, shown) }),
        );
    }

    override addPeople(id: number, people: NewPerson[], sameName: SameName = 'ask') {
        const teams = people.flatMap((person) => (person.teamId === undefined ? [] : [this.own.key(person.teamId)]));
        // By the names: who else the answer brought is somebody else's; a second one of a name carries a number
        const sent = new Set(people.map((person) => nameKey(person.name)));
        return this.write(
            membership(teams),
            () =>
                this.post(`/groups/${id}/people`, {
                    people: people.map(({ code, teamId, ...person }) => ({
                        ...person,
                        ...(code !== undefined && { account: code }),
                        ...(teamId !== undefined && { teamId: this.live(teamId) }),
                    })),
                    sameName,
                }),
            (after) =>
                after.persons
                    .filter(({ displayName }) => sent.has(nameKey(displayName)) || sent.has(nameKey(displayName.replace(/ \d+$/, ''))))
                    .map((person) => person.id),
        );
    }

    /** @param shown The revision `was` was shown at. */
    override updatePerson(id: number, person: number, data: PersonPatch, was: PersonWas = {}, shown = this.own.latest?.revision ?? 0) {
        const moves =
            data.teamId === undefined
                ? undefined
                : membership([this.keyOrNull(data.teamId), this.own.now(`p${person}.team`, this.keyOrNull(was.teamId ?? null), shown)]);
        return this.write(
            (field, after, before, moved) =>
                (field.startsWith(`p${person}.`) && field.slice(field.indexOf('.') + 1) in data) || !!moves?.(field, after, before, moved),
            () =>
                this.patch(`/groups/${id}/people/${person}`, {
                    ...data,
                    ...(data.teamId !== undefined && { teamId: this.live(data.teamId) }),
                    was: this.personWas(person, was, shown),
                }),
            moves && (() => [person]),
        );
    }

    /** Without `was`: the person as the tablet shows them now. */
    override removePerson(id: number, person: number, was?: PersonWas, shown = this.own.latest?.revision ?? 0) {
        const found = this.own.latest?.persons.find((item) => item.id === person);
        const seen: PersonWas = was ?? {
            name: found?.displayName,
            stars: found?.stars,
            preferredVest: found?.preferredVest,
            paused: found?.paused,
            teamId: found?.teamId,
        };
        const now = this.personWas(person, seen, shown);
        return this.write(
            membership([this.keyOrNull(now.teamId ?? null)]),
            () => this.remove(`/groups/${id}/people/${person}`, { was: now }),
            () => [person],
        );
    }

    /** `was`: the team the tablet showed each of the `people` in. */
    override addTeam(
        id: number,
        data: { name?: string; color?: TeamKey; people?: number[]; was?: { id: number; teamId: number | null }[] } = {},
        shown = this.own.latest?.revision ?? 0,
    ) {
        const was = data.was?.map((person) => ({ id: person.id, teamId: this.teamWas(person.id, person.teamId, shown) }));
        const teams = (was ?? []).map((person) => this.keyOrNull(person.teamId));
        return this.write(
            membership(teams),
            () => this.post(`/groups/${id}/teams`, { ...data, ...(was && { was }) }),
            () => data.people ?? [],
        );
    }

    override updateTeam(id: number, team: number, data: TeamPatch, was: TeamWas = {}, shown = this.own.latest?.revision ?? 0) {
        const key = this.own.key(team);
        return this.write(
            (field) => field.startsWith(`t${key}.`) && field.slice(field.indexOf('.') + 1) in data,
            () =>
                this.patch(`/groups/${id}/teams/${this.own.team(key)}`, {
                    ...data,
                    was: Object.fromEntries(Object.entries(was).map(([field, value]) => [field, this.own.now(`t${key}.${field}`, value, shown)])),
                }),
        );
    }

    /** `was`: the team's name and people as the tablet showed them. */
    override removeTeam(
        id: number,
        team: number,
        was: { name: string; people: number[] } = { name: '', people: [] },
        shown = this.own.latest?.revision ?? 0,
    ) {
        const key = this.own.key(team);
        const name = this.own.now(`t${key}.name`, was.name, shown);
        const people = this.own.now(`t${key}.people`, was.people, shown);
        const moves = membership([key]);
        return this.write(
            (field, after, before, moved) => field.startsWith(`t${key}.`) || moves(field, after, before, moved),
            () => this.remove(`/groups/${id}/teams/${this.own.team(key)}`, { was: { name, people } }),
            () => people,
        );
    }

    /** `was`: all the teams as the tablet showed them; dividing moves everybody. */
    override divide(
        id: number,
        data: Divide,
        was: { id: number; people: number[] }[] = [],
        shown = this.own.latest?.revision ?? 0,
    ): Promise<SessionGroup> {
        const seen = new Map(was.map((team) => [this.own.key(team.id), team.people]));
        const teams = this.own
            .teams([...seen.keys()], shown)
            .map((key) => ({ id: this.own.team(key), people: this.own.now(`t${key}.people`, seen.get(key) ?? [], shown) }));
        return this.write(
            (field) => field.endsWith('.team') || field.startsWith('t'),
            () => this.post(`/groups/${id}/teams/divide`, { ...data, was: teams }),
        );
    }

    /** LaserLiga's page of a played game and its QR code. */
    game(code: string) {
        return this.send<{ url: string; qr: string }>(`/groups/0/games/${encodeURIComponent(code)}`);
    }
}

export class DeviceApi {
    constructor(private readonly send: Send = request) {}

    register(name: string) {
        return this.send<{ name: string; key: string }>('/public/tablet/devices', { method: 'POST', body: { name } });
    }

    state(key: string) {
        return this.send<TabletState>('/public/tablet/device', { headers: { 'X-Tablet-Key': key }, signal: AbortSignal.timeout(10_000) });
    }
}
