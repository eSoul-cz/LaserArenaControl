/** The strips of the new game page for groups that hide their results (G-37): the chosen one and those playing. */
import type { GameForm } from '@/game-form/useGameForm';
import { serverWait } from '@/utils/serverWait';
import { computed, getCurrentScope, onScopeDispose, shallowRef } from 'vue';
import type { HiddenGroups } from './api';
import type { GroupStore } from './useGroupStore';

/** A game still on the gate after its group's hiding ended leaves it without an event; also how soon a failure is tried again. */
const CHECK_MS = 30_000;

export function useHiddenGroups(store: GroupStore, form: GameForm) {
    const hidden = shallowRef<HiddenGroups>({ groups: [], lingering: [], now: 0 });
    let reads = 0;
    let timer: number | undefined;
    let gone = false;

    const any = () => hidden.value.groups.length + hidden.value.lingering.length > 0;

    function after(wait: number, task: () => void) {
        window.clearTimeout(timer);
        if (!gone && any()) timer = window.setTimeout(task, wait);
    }

    async function read() {
        const number = ++reads;
        try {
            const answer = await store.api.hidden();
            if (number !== reads) return;
            hidden.value = answer;
            // A hiding ends by itself at a time and LAC sends nothing then: everything of the groups is read again.
            const end = serverWait(Math.min(...answer.groups.map((group) => group.until)), answer.now);
            if (answer.lingering.length && end > CHECK_MS) after(CHECK_MS, () => void read());
            else after(end, () => store.refresh());
        } catch (error) {
            console.warn('The groups with hidden results cannot be read', error);
            if (number === reads) after(CHECK_MS, () => store.refresh());
        }
    }
    // Every write of a group, here or elsewhere, and every game loaded, started or imported.
    store.onChange(() => void read());
    void read();
    // A computer that slept over the end has its timer late.
    const visible = () => document.visibilityState === 'visible' && any() && store.refresh();
    document.addEventListener('visibilitychange', visible);
    if (getCurrentScope()) {
        onScopeDispose(() => {
            gone = true;
            window.clearTimeout(timer);
            document.removeEventListener('visibilitychange', visible);
        });
    }

    /** `until` null: the hiding has ended and only the last game stays hidden. */
    const groups = computed(() => [
        ...hidden.value.lingering.map((group) => ({ ...group, until: null })),
        ...hidden.value.groups.filter((group) => group.playing || group.id === form.group.value),
    ]);
    const show = (id: number) => void store.write(id, (api) => api.hideResults(id, false));
    return { groups, show };
}
