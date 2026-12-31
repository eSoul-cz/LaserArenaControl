/**
 * The `/groups` endpoints in memory, for tests and Storybook: the routes and answers of LAC's server, with its rules only as
 * far as the drawer can see them.
 */
import type { Payment, Person, QueuedGame, Ranking, SessionGroup, SessionGroupSummary, SessionTeam, TeamKey } from '@/design-system';
import { nameKey, similarNames } from '@/design-system';
import { HttpError, type RequestOptions } from '@/utils/http';
import type { CustomerTablet, NewGroup, NewPerson, PaymentRequest, PersonPatch, PhoneCodeAnswer, SameName, Send, TeamPatch } from './api';

export function fakePerson(id: number, name: string, extra: Partial<Person> = {}): Person {
    return {
        id,
        name,
        label: null,
        displayName: name,
        code: null,
        stars: null,
        preferredVest: null,
        paused: false,
        free: false,
        teamId: null,
        addedBy: 'staff',
        played: 0,
        queued: 0,
        playing: false,
        averageSkill: null,
        strength: 100,
        onTurn: false,
        round: null,
        last: null,
        owed: 0,
        prepaid: 0,
        similarTo: [],
        ...extra,
    };
}

export function fakeTeam(id: number, name: string, color: TeamKey, extra: Partial<SessionTeam> = {}): SessionTeam {
    return {
        id,
        name,
        color,
        people: [],
        paused: false,
        fixed: false,
        retired: false,
        continues: null,
        games: 0,
        strength: 0,
        rated: true,
        sort: id,
        last: null,
        ...extra,
    };
}

export function fakeGroup(id: number, name: string, extra: Partial<SessionGroup> = {}): SessionGroup {
    return {
        id,
        name,
        state: 'active',
        people: 0,
        games: 0,
        unpaidPeople: 0,
        playing: false,
        lastActivity: '2026-12-27T10:00:00+01:00',
        resultsHidden: false,
        revision: 1,
        persons: [],
        teams: [],
        gamesPlayed: [],
        queue: [],
        payments: [],
        suggestion: null,
        rotation: { round: 0 },
        ranking: { people: [], teams: [] },
        phone: false,
        ...extra,
    };
}

/** LaserLiga's ranking, as far as the drawer can see it: the mean skill of a person's games; teams 3/1/0, then score. */
function rank(group: SessionGroup): Ranking {
    const finished = group.gamesPlayed.filter((game) => game.state === 'finished');
    const people = group.persons
        .flatMap((person) => {
            const skills = finished.flatMap((game) => game.players.filter((p) => p.personId === person.id).map((p) => p.skill ?? 0));
            const skill = Math.round(skills.reduce((sum, value) => sum + value, 0) / skills.length);
            return skills.length ? [{ personId: person.id, name: person.displayName, skill, games: skills.length }] : [];
        })
        .sort((a, b) => b.skill - a.skill)
        .map((person, at) => ({ place: at + 1, ...person }));
    const teams = group.teams
        .flatMap((team) => {
            const line = { teamId: team.id, name: team.name, color: team.color, points: 0, wins: 0, draws: 0, losses: 0, score: 0, games: 0 };
            for (const game of finished) {
                const side = game.sides.find((item) => item.teamId === team.id);
                if (!side) continue;
                const scores = game.sides.map((item) => item.score ?? 0);
                const drawn = new Set(scores).size === 1;
                line[drawn ? 'draws' : side.score === Math.max(...scores) ? 'wins' : 'losses']++;
                line.score += side.score ?? 0;
                line.games++;
            }
            line.points = 3 * line.wins + line.draws;
            const names = team.people.flatMap((id) => group.persons.find((person) => person.id === id)?.displayName ?? []);
            return line.games ? [{ ...line, people: names }] : [];
        })
        .sort((a, b) => b.points - a.points || b.score - a.score)
        .map((team, at) => ({ place: at + 1, ...team }));
    return { people, teams };
}

/** The start of the last played or running game `who` was in. */
const lastStart = (games: SessionGroup['gamesPlayed'], who: (game: SessionGroup['gamesPlayed'][number]) => boolean) =>
    games
        .filter((game) => game.state !== 'loaded' && who(game))
        .flatMap((game) => game.start ?? [])
        .sort((a, b) => Date.parse(a) - Date.parse(b))
        .at(-1) ?? null;

/** What the server derives from the people, teams and games. */
export function derive(group: SessionGroup): SessionGroup {
    for (const person of group.persons) {
        person.displayName = person.label ? `${person.name} ${person.label}` : person.name;
        person.last = lastStart(group.gamesPlayed, (game) => game.players.some((player) => player.personId === person.id)) ?? person.last;
    }
    for (const team of group.teams) {
        if (!team.retired) {
            team.people = group.persons.filter((person) => person.teamId === team.id).map((person) => person.id);
            team.strength = team.people.reduce((sum, id) => sum + group.persons.find((person) => person.id === id)!.strength, 0);
            team.last = lastStart(group.gamesPlayed, (game) => game.sides.some((side) => side.teamId === team.id)) ?? team.last;
        }
    }
    group.people = group.persons.length;
    group.unpaidPeople = group.persons.filter((person) => person.owed > 0 && !person.free).length;
    group.ranking = rank(group);
    return group;
}

const error = (status: number, body: Record<string, unknown> = {}) => new HttpError(status, `Error ${status}`, '', body);

export class FakeGroups {
    readonly groups = new Map<number, SessionGroup>();
    tablets: CustomerTablet[] = [];
    /** The code for phones LAC answers with. */
    code: Omit<PhoneCodeAnswer, 'name'> = { url: 'https://liga.test/join/abc', qr: '<svg></svg>', working: true };
    /** The gate's own switch to hide results. */
    gateHides = false;
    /** Unix time when the hiding of the hidden groups ends; null: an hour from LAC's now. */
    hiddenUntil: number | null = null;
    /** Seconds the computer's clock is ahead of LAC's. */
    computerAhead = 0;
    /** Groups whose hiding ended with their game still on the gate. */
    lingering: { id: number; name: string }[] = [];
    /** Every request: method, URL and body. */
    readonly log: { method: string; url: string; body?: Record<string, unknown> }[] = [];
    private next = 1000;
    /** The payments before each click, by the id LAC takes it back with; null once taken back. */
    private readonly clicks = new Map<string, Payment[] | null>();

    constructor(groups: SessionGroup[] = []) {
        for (const group of groups) this.groups.set(group.id, derive(structuredClone(group)));
    }

    send: Send = <T>(url: string, options: RequestOptions = {}) => {
        const method = options.method ?? 'GET';
        this.log.push({ method, url, body: options.body });
        try {
            return Promise.resolve(structuredClone(this.handle(method, url, options.body ?? {})) as T);
        } catch (failure) {
            return Promise.reject(failure);
        }
    };

    /** A write of another window: the group changes and its revision rises. */
    change(id: number, edit: (group: SessionGroup) => void): SessionGroup {
        const group = this.group(id);
        edit(group);
        group.revision++;
        return derive(group);
    }

    group(id: number): SessionGroup {
        const group = this.groups.get(id);
        if (!group) throw error(404);
        return group;
    }

    private summary(group: SessionGroup): SessionGroupSummary {
        const { id, name, state, people, games, unpaidPeople, playing, lastActivity, resultsHidden } = group;
        return { id, name, state, people, games, unpaidPeople, playing, lastActivity, resultsHidden };
    }

    /** Sending a group to a tablet, taking it back and forgetting the tablet. */
    private tablet(method: string, id: number, group: SessionGroup | null): { tablets: CustomerTablet[] } {
        const tablet = this.tablets.find((item) => item.id === id);
        if (id && !tablet) throw error(404);
        if (tablet && method === 'POST') Object.assign(tablet, { groupId: group!.id, groupName: group!.name });
        if (tablet && method === 'DELETE') {
            // Without a group: forgotten; a `…/group` address takes the group back.
            if (this.log.at(-1)!.url.endsWith('/group')) Object.assign(tablet, { groupId: null, groupName: null });
            else this.tablets = this.tablets.filter((item) => item !== tablet);
        }
        return { tablets: this.tablets };
    }

    private handle(method: string, url: string, body: Record<string, unknown>): unknown {
        const [path, query] = url.split('?') as [string, string?];
        if (path === '/players/find') return [];
        if (path === '/api/results-hiding') return { hidden: this.gateHides, lingering: false, mode: null, until: null, remaining: 0 };
        if (path === '/groups/running') return { code: null, group: null, names: [] };
        if (path === '/groups/hidden') {
            const now = Math.floor(Date.now() / 1000) - this.computerAhead;
            const until = this.hiddenUntil ?? now + 3600;
            return {
                groups: [...this.groups.values()]
                    .filter((group) => group.resultsHidden && group.state === 'active')
                    .map(({ id, name, playing }) => ({ id, name, playing, until })),
                lingering: this.lingering,
                now,
            };
        }
        if (path.startsWith('/tablets')) return this.tablet(method, Number(path.split('/')[2] ?? 0), null);
        const parts = path.split('/').slice(2);
        if (!parts.length) {
            if (method === 'POST') return this.create(body as NewGroup);
            const params = new URLSearchParams(query);
            const search = nameKey(params.get('search') ?? '');
            const all = [...this.groups.values()].filter(
                (group) =>
                    group.state === params.get('state') &&
                    (!search || nameKey(group.name).includes(search) || group.persons.some((person) => nameKey(person.displayName).includes(search))),
            );
            const from = Number(params.get('page')) * 30;
            return { groups: all.slice(from, from + 30).map((group) => this.summary(group)), more: all.length > from + 30 };
        }
        const id = Number(parts[0]);
        const group = this.group(id);
        if (method === 'GET') return group;
        const [, resource, item, action] = parts;
        if (resource === 'queue' && !item && method === 'PATCH') {
            return this.change(id, (g) => {
                for (const game of g.queue) game.sort = (body.order as number[]).indexOf(game.id);
            });
        }
        if (!resource) return this.change(id, (g) => Object.assign(g, body));
        if (resource === 'tablet') return this.tablet(method, Number(body.tabletId), group);
        if (resource === 'join') return { name: group!.name, ...this.code };
        if (resource === 'archive') return this.change(id, (g) => (g.state = 'archived'));
        if (resource === 'restore') return this.change(id, (g) => (g.state = 'active'));
        if (resource === 'announce') return this.change(id, (g) => (g.resultsHidden = false));
        if (resource === 'people') {
            if (!item) return this.addPeople(group, body.people as NewPerson[], body.sameName as SameName);
            const person = Number(item);
            if (method === 'DELETE') {
                if (group.persons.find((p) => p.id === person)?.played) throw error(409, { reason: 'has-games' });
                return this.change(id, (g) => (g.persons = g.persons.filter((p) => p.id !== person)));
            }
            if (action === 'merge') {
                const played = (game: SessionGroup['gamesPlayed'][number], who: unknown) => game.players.some((player) => player.personId === who);
                if (group.gamesPlayed.some((game) => played(game, person) && played(game, body.into))) {
                    throw error(409, { values: { reason: 'same-game' } });
                }
                const undo = JSON.stringify(group.persons);
                const merged = this.change(id, (g) => {
                    g.persons = g.persons.filter((p) => p.id !== person);
                    for (const p of g.persons) p.similarTo = p.similarTo.filter((other) => other !== person);
                });
                return { ...merged, undo };
            }
            if (action === 'distinct') {
                return this.change(id, (g) => {
                    for (const p of g.persons) {
                        if (p.id === person) p.similarTo = p.similarTo.filter((other) => other !== body.from);
                        if (p.id === body.from) p.similarTo = p.similarTo.filter((other) => other !== person);
                    }
                });
            }
            return this.change(id, (g) => {
                const target = g.persons.find((p) => p.id === person)!;
                const patch = body as PersonPatch;
                if (patch.teamId !== undefined && patch.teamId !== null) patch.teamId = this.successor(g, patch.teamId);
                Object.assign(target, patch);
            });
        }
        if (resource === 'teams') {
            if (item === 'divide') {
                if (action === 'undo') return this.undoDivide(group, body.undo as string);
                const plan = this.dividePlan(group, body);
                return body.dryRun ? { plan } : { plan, ...this.divide(group, plan) };
            }
            if (!item) {
                return this.change(id, (g) => {
                    const used = new Set(g.teams.filter((team) => !team.retired).map((team) => team.color));
                    const color = (body.color ?? [0, 1, 2, 3, 4, 5].find((key) => !used.has(key as TeamKey)) ?? 0) as TeamKey;
                    const taken = (body.people as number[] | undefined) ?? [];
                    // Teams that have played and lose somebody are replaced, as LAC does it.
                    const from = g.teams.filter((t) => !t.retired && g.persons.some((p) => p.teamId === t.id && taken.includes(p.id)));
                    for (const old of from) this.successor(g, old.id);
                    const team = fakeTeam(this.next++, (body.name as string) ?? `Tým ${g.teams.length + 1}`, color);
                    g.teams.push(team);
                    for (const person of g.persons) if (taken.includes(person.id)) person.teamId = team.id;
                });
            }
            const team = Number(item);
            return this.change(id, (g) => {
                if (method === 'DELETE') g.teams = g.teams.filter((t) => t.id !== team);
                else
                    Object.assign(
                        g.teams.find((t) => t.id === team)!,
                        body as TeamPatch,
                    );
            });
        }
        if (resource === 'queue') {
            if (!item) return this.change(id, (g) => g.queue.push(this.queued(g, body as unknown as QueuedGame)));
            if (item === 'generate') {
                return this.change(id, (g) => {
                    const only = (body.people as number[] | undefined) ?? [];
                    const people = g.persons
                        .filter((person) => !person.paused && (!only.length || only.includes(person.id)))
                        .map((person) => person.id);
                    const size = Math.min(Number(body.size), people.length);
                    for (let game = 0; game < Number(body.games); game++) {
                        const chosen = people.slice((game * size) % people.length, ((game * size) % people.length) + size);
                        const sides = [0, 1].map((side) => ({
                            color: side as TeamKey,
                            teamId: null,
                            people: chosen.filter((_, at) => at % 2 === side),
                        }));
                        g.queue.push(this.queued(g, { origin: 'rotation', solo: false, sides } as unknown as QueuedGame));
                    }
                });
            }
            return this.change(id, (g) => {
                if (method === 'DELETE') g.queue = g.queue.filter((game) => game.id !== Number(item));
                else
                    Object.assign(
                        g.queue.find((game) => game.id === Number(item))!,
                        body,
                    );
            });
        }
        if (resource === 'merge') return this.change(id, (g) => (g.persons = JSON.parse(String(body.undo)) as Person[]));
        if (resource === 'payments') {
            if (item === 'undo') {
                const before = this.clicks.get(String(body.undo));
                if (before === undefined) throw error(422, { values: { reason: 'invalid' } });
                // The same click again changes nothing
                this.clicks.set(String(body.undo), null);
                if (before === null) return group;
                return this.change(id, (g) => {
                    g.payments = before;
                    this.owe(g);
                });
            }
            const undo = String(this.next++);
            this.clicks.set(undo, structuredClone(group.payments));
            return { ...this.change(id, (g) => this.pay(g, body as unknown as PaymentRequest)), undo };
        }
        if (resource === 'games' && action === 'persons') {
            return this.change(id, (g) => {
                const game = g.gamesPlayed.find((played) => played.code === item)!;
                const assignments = body.assignments as { vest: number; personId: number | null }[];
                for (const { vest, personId } of assignments) {
                    const player = game.players.find((played) => played.vest === vest)!;
                    player.personId = personId;
                    player.name = g.persons.find((person) => person.id === personId)?.displayName ?? player.name;
                }
                const ids = game.players.flatMap((player) => player.personId ?? []);
                if (new Set(ids).size !== ids.length) throw error(409, { values: { reason: 'same-game' } });
            });
        }
        throw error(404);
    }

    private queued(group: SessionGroup, game: QueuedGame): QueuedGame {
        const sides = game.sides.map((side) => ({
            ...side,
            people: side.people.length ? side.people : (group.teams.find((team) => team.id === side.teamId)?.people ?? []),
        }));
        const sort = Math.max(0, ...group.queue.map((item) => item.sort)) + 1;
        return { id: this.next++, sort, origin: game.origin, addedBy: 'staff', solo: game.solo, sides };
    }

    private pay(group: SessionGroup, request: PaymentRequest): void {
        const played = (person: number) => this.played(group, person);
        const set = (person: number, code: string, value: boolean) => {
            group.payments = group.payments.filter((payment) => payment.personId !== person || payment.code !== code);
            if (value) group.payments.push({ personId: person, code });
        };
        if ('cells' in request) for (const cell of request.cells) set(cell.personId, cell.code, cell.paid);
        else if ('person' in request) for (const game of played(request.person)) set(request.person, game.code, true);
        else if ('game' in request) {
            for (const person of group.persons) {
                if (!person.free && played(person.id).some((game) => game.code === request.game)) set(person.id, request.game, true);
            }
        } else {
            for (const person of group.persons.filter((item) => !item.free)) {
                const games = played(person.id);
                for (const game of games.slice(0, request.everybody)) set(person.id, game.code, true);
                group.payments = group.payments.filter((payment) => payment.personId !== person.id || payment.code !== null);
                for (let left = games.length; left < request.everybody; left++) group.payments.push({ personId: person.id, code: null });
            }
        }
        this.owe(group);
    }

    private played(group: SessionGroup, person: number) {
        return group.gamesPlayed.filter((game) => game.state === 'finished' && game.players.some((player) => player.personId === person));
    }

    /** What each person owes and has ahead, after the payments changed. */
    private owe(group: SessionGroup): void {
        for (const person of group.persons) {
            const unpaid = this.played(group, person.id).filter(
                (game) => !group.payments.some((payment) => payment.personId === person.id && payment.code === game.code),
            );
            person.owed = person.free ? 0 : unpaid.length;
            person.prepaid = group.payments.filter((payment) => payment.personId === person.id && payment.code === null).length;
        }
    }

    /** A team that has played is not changed: another takes its place. */
    private successor(group: SessionGroup, id: number): number {
        const team = group.teams.find((item) => item.id === id)!;
        if (!team.fixed) return id;
        team.retired = true;
        const next = { ...team, id: this.next++, fixed: false, retired: false, continues: team.id, games: 0 };
        group.teams.push(next);
        for (const person of group.persons) if (person.teamId === id) person.teamId = next.id;
        return next.id;
    }

    private create(data: NewGroup): SessionGroup {
        const id = this.next++;
        const players = 'fromPlayers' in data ? data.fromPlayers : [];
        const group = fakeGroup(id, data.name || `Skupina ${id}`, {
            persons: players.map((player) => fakePerson(this.next++, player.name, { code: player.code ?? null })),
        });
        this.groups.set(id, derive(group));
        return group;
    }

    private addPeople(group: SessionGroup, people: NewPerson[], sameName: SameName = 'ask'): SessionGroup {
        if (sameName === 'ask') {
            for (const person of people) {
                const existing = group.persons.filter((p) => nameKey(p.displayName) === nameKey(person.name));
                if (existing.length) {
                    throw error(409, {
                        values: { reason: 'same-name', existing: existing.map((p) => p.id), suggestion: `${person.name} 2` },
                    });
                }
            }
        }
        return this.change(group.id, (g) => {
            for (const { teamId, ...data } of people) {
                const team = teamId === undefined ? null : this.successor(g, teamId);
                const same = g.persons.find((p) => nameKey(p.displayName) === nameKey(data.name));
                if (sameName === 'same' && same) {
                    same.teamId = team ?? same.teamId;
                    continue;
                }
                const person = fakePerson(this.next++, data.name, { ...data, teamId: team });
                if (sameName === 'new' && same) person.label = '2';
                person.similarTo = g.persons.filter((p) => similarNames(p.name, person.name)).map((p) => p.id);
                for (const other of person.similarTo) g.persons.find((p) => p.id === other)!.similarTo.push(person.id);
                g.persons.push(person);
            }
        });
    }

    /** As LAC plans it, without the draw: people go in the order of the group. */
    private dividePlan(group: SessionGroup, body: Record<string, unknown>) {
        const size = Number(body.size);
        const active = group.teams.filter((team) => !team.retired && !team.paused);
        const pool = group.persons.filter((person) => !person.paused && (body.who === 'all' || person.teamId === null)).map((person) => person.id);
        const places = active.map((team) => ({ teamId: team.id as number | null, people: body.who === 'all' ? [] : [...team.people] }));
        if (body.fill) {
            while (pool.length) {
                const free = places.filter((place) => place.people.length < size).sort((a, b) => a.people.length - b.people.length);
                if (!free.length) break;
                free[0]!.people.push(pool.shift()!);
            }
        }
        while (body.create && pool.length) places.push({ teamId: null, people: pool.splice(0, size) });
        return { teams: places, left: pool };
    }

    private divided = new Map<number, { undo: string; teams: SessionTeam[]; of: Map<number, number | null> }>();

    private divide(group: SessionGroup, plan: { teams: { teamId: number | null; people: number[] }[] }) {
        const teams = structuredClone(group.teams);
        const of = new Map(group.persons.map((person) => [person.id, person.teamId]));
        const undo = String(this.next++);
        this.divided.set(group.id, { undo, teams, of });
        const changed = this.change(group.id, (g) => {
            for (const { teamId, people } of plan.teams) {
                let to = teamId;
                if (to === null) {
                    const team = fakeTeam(this.next++, `Tým ${g.teams.length + 1}`, (g.teams.length % 6) as TeamKey);
                    g.teams.push(team);
                    to = team.id;
                } else {
                    const team = g.teams.find((item) => item.id === to)!;
                    if (people.length === team.people.length && people.every((id) => team.people.includes(id))) continue;
                    to = this.successor(g, to);
                }
                for (const person of g.persons) {
                    if (people.includes(person.id)) person.teamId = to;
                    else if (person.teamId === to) person.teamId = null;
                }
            }
        });
        return { group: changed, undo };
    }

    private undoDivide(group: SessionGroup, undo: string): SessionGroup {
        const kept = this.divided.get(group.id);
        if (kept?.undo !== undo) throw error(409, { values: { reason: 'nothing-to-undo' } });
        this.divided.delete(group.id);
        return this.change(group.id, (g) => {
            g.teams = kept.teams;
            for (const person of g.persons) person.teamId = kept.of.get(person.id) ?? null;
        });
    }
}
