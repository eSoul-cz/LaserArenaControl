/** The strips of the new game page for groups that hide their results (G-37): the chosen one and those playing. */
import type { GameForm } from '@/game-form/useGameForm';
import { computed, getCurrentScope, onScopeDispose, shallowRef } from 'vue';
import type { HiddenGroup } from './api';
import type { GroupStore } from './useGroupStore';

export function useHiddenGroups(store: GroupStore, form: GameForm) {
    const hidden = shallowRef<HiddenGroup[]>([]);
    let reads = 0;
    let timer: number | undefined;
    let gone = false;

    /** A hiding ends by itself at a time and LAC sends nothing then: everything of the groups is read again. */
    function readAgain(wait: number) {
        window.clearTimeout(timer);
        if (!gone && hidden.value.length) timer = window.setTimeout(() => store.refresh(), wait);
    }

    async function read() {
        const number = ++reads;
        try {
            const answer = await store.api.hidden();
            if (number !== reads) return;
            hidden.value = answer.groups;
            readAgain(Math.max(1000, Math.min(...answer.groups.map((group) => group.until)) * 1000 - Date.now() + 1000));
        } catch (error) {
            console.warn('The groups with hidden results cannot be read', error);
            if (number === reads) readAgain(30_000);
        }
    }
    // Every write of a group, here or elsewhere, and every game loaded, started or imported.
    store.onChange(() => void read());
    void read();
    // A computer that slept over the end has its timer late.
    const visible = () => document.visibilityState === 'visible' && hidden.value.length && store.refresh();
    document.addEventListener('visibilitychange', visible);
    if (getCurrentScope()) {
        onScopeDispose(() => {
            gone = true;
            window.clearTimeout(timer);
            document.removeEventListener('visibilitychange', visible);
        });
    }

    const groups = computed(() => hidden.value.filter((group) => group.playing || group.id === form.group.value));
    const show = (id: number) => void store.write(id, (api) => api.hideResults(id, false));
    return { groups, show };
}
