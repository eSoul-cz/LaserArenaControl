/** LAC's `/groups` endpoints (routes/sessionGroups.php). Every write of one group answers with the whole group. */
import type { HidingStatus, PlayerRecord, QueueOrigin, QueuedSide, SessionGroup, SessionGroupSummary, TeamKey } from '@/design-system';
import { HttpError, request, type RequestOptions } from '@/utils/http';

export type Send = <T>(url: string, options?: RequestOptions) => Promise<T>;

export interface NewPerson {
    name: string;
    code?: string;
    stars?: number;
    preferredVest?: number;
    teamId?: number;
    label?: string;
}

export type SameName = 'ask' | 'same' | 'new';

export interface PersonPatch {
    name?: string;
    label?: string | null;
    code?: string | null;
    stars?: number | null;
    preferredVest?: number | null;
    paused?: boolean;
    free?: boolean;
    teamId?: number | null;
}

export interface TeamPatch {
    name?: string;
    color?: TeamKey;
    paused?: boolean;
    people?: number[];
}

export type NewGroup =
    | { name: string }
    | { name?: string; fromGame: string }
    | { name?: string; fromPlayers: { name: string; code?: string; vest?: number; color?: number }[] };

export interface Divide {
    who: 'all' | 'free';
    size: number;
    fill: boolean;
    create: boolean;
    fair: boolean;
}

/** Who a division would put where; a new team has no id yet. */
export interface DividePlan {
    teams: { teamId: number | null; people: number[] }[];
    /** People for whom there is no free place. */
    left: number[];
}

export type PaymentRequest =
    { cells: { personId: number; code: string; paid: boolean }[] } | { person: number } | { game: string } | { everybody: number };

/** A customers' tablet as the staff see it. */
export interface CustomerTablet {
    id: number;
    name: string;
    /** The group it shows; null: the public page. */
    groupId: number | null;
    groupName: string | null;
    lastSeen: string;
    online: boolean;
}

/** A group that hides its results. */
export interface HiddenGroup {
    id: number;
    name: string;
    playing: boolean;
    /** Unix time when the hiding ends by itself. */
    until: number;
}

/** What of the groups the gate hides. */
export interface HiddenGroups {
    groups: HiddenGroup[];
    /** Groups whose hiding has ended while the gate still hides the game it shows. */
    lingering: { id: number; name: string }[];
    /** LAC's unix time, which `until` is compared with: the computer's clock may differ. */
    now: number;
}

export interface GroupsPage {
    groups: SessionGroupSummary[];
    more: boolean;
}

/** An equal name is in the group already: who has it, and the name a second one would get. */
export interface SameNameConflict {
    existing: number[];
    suggestion: string;
}

/** Why LAC refused (`values.reason` of its answer); null when it was not a refusal. */
export function refusal(error: unknown): string | null {
    if (!(error instanceof HttpError)) return null;
    const body = (error.body ?? {}) as { values?: Record<string, unknown> } & Record<string, unknown>;
    return ((body.values ?? body).reason as string | undefined) ?? null;
}

export function sameNameConflict(error: unknown): SameNameConflict | null {
    if (!(error instanceof HttpError) || error.status !== 409) return null;
    const body = (error.body ?? {}) as { values?: Record<string, unknown> } & Record<string, unknown>;
    const data = body.values ?? body;
    if (data.reason !== 'same-name') return null;
    return { existing: (data.existing as number[]) ?? [], suggestion: String(data.suggestion ?? '') };
}

/** A group's code for phones; `url` and `qr` are null while LaserLiga cannot be reached. */
export interface PhoneCodeAnswer {
    name: string;
    url: string | null;
    qr: string | null;
    working: boolean;
}

export class GroupsApi {
    constructor(protected readonly send: Send = request) {}

    protected post(url: string, body: object = {}) {
        return this.send<SessionGroup>(url, { method: 'POST', body: body as Record<string, unknown> });
    }

    protected patch(url: string, body: object) {
        return this.send<SessionGroup>(url, { method: 'PATCH', body: body as Record<string, unknown> });
    }

    protected remove(url: string, body?: object) {
        return this.send<SessionGroup>(url, { method: 'DELETE', ...(body && { body: body as Record<string, unknown> }) });
    }

    list(state: 'active' | 'archived', search: string, page: number) {
        return this.send<GroupsPage>(`/groups?${new URLSearchParams({ state, search, page: String(page) })}`);
    }

    /** Reading takes the group over, unless `peek`: LAC then answers without content where there is no session group. */
    get(id: number, peek = false) {
        return this.send<SessionGroup>(`/groups/${id}${peek ? '?peek=1' : ''}`);
    }

    /** The game on a console of the system, as a group can be made from it, and the group that has it. */
    running(system: number) {
        return this.send<{ code: string | null; group: number | null; names: string[] }>(`/groups/running?system=${system}`);
    }

    /** The groups that hide their results, and whether a game of theirs is on a console. */
    hidden() {
        return this.send<HiddenGroups>('/groups/hidden');
    }

    create(data: NewGroup) {
        return this.post('/groups', data);
    }

    rename(id: number, name: string) {
        return this.patch(`/groups/${id}`, { name });
    }

    /** The gate's own switch to hide results, which announcing a group's ranking leaves as it is. */
    gateHiding() {
        return this.send<HidingStatus>('/api/results-hiding');
    }

    /** "Skrýt výsledky této skupiny". */
    hideResults(id: number, resultsHidden: boolean) {
        return this.patch(`/groups/${id}`, { resultsHidden });
    }

    /** "Vyhlásit pořadí skupiny": the ranking on the gate, and the group's results hidden no more. */
    announce(id: number) {
        return this.post(`/groups/${id}/announce`);
    }

    /** `keepalive`: sent while the page is being left. */
    archive(id: number, keepalive?: boolean) {
        return this.send<SessionGroup>(`/groups/${id}/archive`, { method: 'POST', body: {}, keepalive });
    }

    restore(id: number) {
        return this.post(`/groups/${id}/restore`);
    }

    /** Registered players offered while a name is typed. */
    findPlayers(search: string) {
        return this.send<PlayerRecord[]>(`/players/find?search=${encodeURIComponent(search)}`);
    }

    addPeople(id: number, people: NewPerson[], sameName: SameName = 'ask') {
        return this.post(`/groups/${id}/people`, { people, sameName });
    }

    updatePerson(id: number, person: number, data: PersonPatch) {
        return this.patch(`/groups/${id}/people/${person}`, data);
    }

    removePerson(id: number, person: number) {
        return this.remove(`/groups/${id}/people/${person}`);
    }

    merge(id: number, person: number, into: number) {
        return this.send<SessionGroup & { undo: string }>(`/groups/${id}/people/${person}/merge`, { method: 'POST', body: { into } });
    }

    unmerge(id: number, undo: string) {
        return this.post(`/groups/${id}/merge/undo`, { undo });
    }

    distinct(id: number, person: number, from: number) {
        return this.post(`/groups/${id}/people/${person}/distinct`, { from });
    }

    addTeam(id: number, data: { name?: string; color?: TeamKey; people?: number[] } = {}) {
        return this.post(`/groups/${id}/teams`, data);
    }

    updateTeam(id: number, team: number, data: TeamPatch) {
        return this.patch(`/groups/${id}/teams/${team}`, data);
    }

    removeTeam(id: number, team: number) {
        return this.remove(`/groups/${id}/teams/${team}`);
    }

    private division<T>(id: number, body: object) {
        return this.send<T>(`/groups/${id}/teams/divide`, { method: 'POST', body: body as Record<string, unknown> });
    }

    /** What the division would do; nothing changes. */
    async dividePlan(id: number, data: Divide) {
        return (await this.division<{ plan: DividePlan }>(id, { ...data, dryRun: true })).plan;
    }

    /** The group with what takes the division back; the tablet has no way back. */
    async divide(id: number, data: Divide): Promise<SessionGroup & { undo?: string }> {
        const { group, undo } = await this.division<{ group: SessionGroup; undo: string }>(id, data);
        return { ...group, undo };
    }

    undoDivide(id: number, undo: string) {
        return this.post(`/groups/${id}/teams/divide/undo`, { undo });
    }

    queue(id: number, data: { origin: QueueOrigin; solo: boolean; sides: QueuedSide[] }) {
        return this.post(`/groups/${id}/queue`, data);
    }

    /** `people`: draw from these alone. */
    generate(id: number, data: { size: number; games: number; solo: boolean; fair: boolean; people?: number[] }) {
        return this.post(`/groups/${id}/queue/generate`, data);
    }

    reorder(id: number, order: number[]) {
        return this.patch(`/groups/${id}/queue`, { order });
    }

    unqueue(id: number, item: number) {
        return this.remove(`/groups/${id}/queue/${item}`);
    }

    pay(id: number, data: PaymentRequest) {
        return this.send<SessionGroup & { undo: string }>(`/groups/${id}/payments`, { method: 'POST', body: { ...data } });
    }

    undoPayment(id: number, undo: string) {
        return this.post(`/groups/${id}/payments/undo`, { undo });
    }

    /* The customers' tablets (G-34): each answers with all of them. */
    /** Opens the group's code when it has none. */
    phoneCode(id: number) {
        return this.send<PhoneCodeAnswer>(`/groups/${id}/join`, { method: 'POST' });
    }

    tablets() {
        return this.send<{ tablets: CustomerTablet[] }>('/tablets');
    }

    sendToTablet(id: number, tabletId: number) {
        return this.send<{ tablets: CustomerTablet[] }>(`/groups/${id}/tablet`, { method: 'POST', body: { tabletId } });
    }

    takeBackTablet(tablet: number) {
        return this.send<{ tablets: CustomerTablet[] }>(`/tablets/${tablet}/group`, { method: 'DELETE' });
    }

    forgetTablet(tablet: number) {
        return this.send<{ tablets: CustomerTablet[] }>(`/tablets/${tablet}`, { method: 'DELETE' });
    }

    setPersons(id: number, code: string, assignments: { vest: number; personId: number | null }[]) {
        return this.post(`/groups/${id}/games/${encodeURIComponent(code)}/persons`, { assignments });
    }
}
