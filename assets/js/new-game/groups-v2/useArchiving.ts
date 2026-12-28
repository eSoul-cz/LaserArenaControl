/**
 * "Do archivu" of a group with people who have not paid: it goes through without a question, with the count of them and
 * "Zpět" for a few seconds. LAC is told only then, so the group stays on the form until it is really archived.
 */
import { useNotifications } from '@/composables/useNotifications';
import { langText, langTextPlural } from '@/copy';
import { getCurrentScope, onScopeDispose, shallowReactive } from 'vue';
import type { GroupStore } from './useGroupStore';

export const UNDO_MS = 8_000;

export function useArchiving(store: Pick<GroupStore, 'api' | 'write'>, archived: () => void = () => {}) {
    const notifications = useNotifications();
    const waiting = shallowReactive(new Map<number, { timer: number; notice: number }>());

    /** True when an archiving was waiting, and is now called off. */
    function undo(id: number): boolean {
        const entry = waiting.get(id);
        if (!entry) return false;
        window.clearTimeout(entry.timer);
        notifications.dismiss(entry.notice);
        waiting.delete(id);
        return true;
    }

    async function commit(id: number) {
        const entry = waiting.get(id);
        if (!entry) return;
        notifications.dismiss(entry.notice);
        // Kept until the request goes out: a page left while an earlier write runs sends it itself
        await store.write(id, async (api) => {
            if (waiting.get(id) !== entry) return undefined;
            waiting.delete(id);
            return api.archive(id);
        });
        archived();
    }

    function archive(group: { id: number; name: string }, unpaid: number) {
        undo(group.id);
        const notice = notifications.notify({
            type: 'warning',
            autohide: false,
            title: langText('sessionGroups.archiving.title', { name: group.name }),
            content: langTextPlural('sessionGroups.archiving.unpaid.one', 'sessionGroups.archiving.unpaid.plural', unpaid, { count: unpaid }),
            action: { label: langText('sessionGroups.archiving.undo'), run: () => void undo(group.id) },
        });
        waiting.set(group.id, { notice, timer: window.setTimeout(() => void commit(group.id), UNDO_MS) });
    }

    // The page is left before the time is up: what was asked for is done now, in a request that outlives the page.
    function flush() {
        for (const id of [...waiting.keys()]) if (undo(id)) void store.api.archive(id, true);
    }
    window.addEventListener('pagehide', flush);
    if (getCurrentScope()) {
        onScopeDispose(() => {
            window.removeEventListener('pagehide', flush);
            flush();
        });
    }

    return { pending: (id: number) => waiting.has(id), archive, undo };
}

export type Archiving = ReturnType<typeof useArchiving>;
