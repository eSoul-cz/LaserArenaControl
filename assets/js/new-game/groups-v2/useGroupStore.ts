/**
 * The session groups this page has read. A write answers with the whole group; another window's write arrives as the
 * `groups` event with the group's new revision, and the group is read again. What an operator is typing lives in the
 * components, so a read never takes it away.
 */
import { useBusy } from '@/composables/useBusy';
import { useLacEvents } from '@/composables/useLacEvents';
import { useNotifications } from '@/composables/useNotifications';
import type { SessionGroup } from '@/design-system';
import { HttpError } from '@/utils/http';
import { shallowReactive } from 'vue';
import { inTurn } from '../groups/inTurn';
import { GroupsApi } from './api';

export interface GroupStore {
    readonly api: GroupsApi;
    /** The group as last read, if it was. */
    get(id: number): SessionGroup | undefined;
    /** Keeps an answer unless a newer revision is known. */
    apply(group: SessionGroup): void;
    /** With `peek` a group that is no session group yet is not taken over, and nothing is read. */
    load(id: number, peek?: boolean): Promise<SessionGroup | undefined>;
    /**
     * A write of one group: one after another, in the order they were asked for. A group in the answer is kept; a failure
     * says why, reads the group again and gives undefined.
     */
    write<T>(id: number | null, task: (api: GroupsApi) => Promise<T>): Promise<T | undefined>;
    /** Read every group read so far again, and tell the listeners: something changed that LAC sends no event of. */
    refresh(): void;
    /** Something changed in some group: the list is out of date. */
    onChange(listener: () => void): void;
    /** A tablet was sent a group, given back, or came: read the tablets again. Returns the function that stops. */
    onTablets(listener: () => void): () => void;
}

const isGroup = (value: unknown): value is SessionGroup => typeof value === 'object' && value !== null && 'revision' in value && 'persons' in value;

export function useGroupStore(api: GroupsApi, eventsUrl: string): GroupStore {
    const groups = shallowReactive(new Map<number, SessionGroup>());
    const listeners: (() => void)[] = [];
    const queued = inTurn();
    const busy = useBusy();

    function apply(group: SessionGroup): void {
        if ((groups.get(group.id)?.revision ?? -1) <= group.revision) groups.set(group.id, group);
    }

    async function load(id: number, peek = false): Promise<SessionGroup | undefined> {
        try {
            const group = await api.get(id, peek);
            if (isGroup(group)) apply(group);
        } catch (error) {
            if (error instanceof HttpError && error.status === 404) groups.delete(id);
            useNotifications().notifyError(error);
        }
        return groups.get(id);
    }

    function write<T>(id: number | null, task: (api: GroupsApi) => Promise<T>): Promise<T | undefined> {
        return queued(() =>
            busy.run(async () => {
                try {
                    const answer = await task(api);
                    if (isGroup(answer)) apply(answer);
                    listeners.forEach((listener) => listener());
                    return answer;
                } catch (error) {
                    useNotifications().notifyError(error);
                    if (id !== null && groups.has(id)) await load(id);
                    return undefined;
                }
            }, 'small'),
        );
    }

    const events = useLacEvents(eventsUrl);
    const changed = () => listeners.forEach((listener) => listener());
    const refresh = () => {
        for (const id of groups.keys()) void load(id);
        changed();
    };
    events.on('groups', (event) => {
        const { id, revision } = event.data as { id: number; revision: number };
        if ((groups.get(id)?.revision ?? revision) < revision) void load(id);
        changed();
    });
    // Who plays changes without a write of the group.
    events.on(['game-loaded', 'game-started', 'game-imported'], refresh);
    events.onReconnect(refresh);

    function onTablets(listener: () => void) {
        const offs = [events.on('tablets', listener), events.onReconnect(listener)];
        return () => offs.forEach((off) => off());
    }

    return { api, get: (id) => groups.get(id), apply, load, write, refresh, onChange: (listener) => void listeners.push(listener), onTablets };
}
