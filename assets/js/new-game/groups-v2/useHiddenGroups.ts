/** The strips of the new game page for groups that hide their results (G-37): the chosen one and those playing. */
import type { GameForm } from '@/game-form/useGameForm';
import { computed, shallowRef } from 'vue';
import type { GroupStore } from './useGroupStore';

export function useHiddenGroups(store: GroupStore, form: GameForm) {
    const hidden = shallowRef<{ id: number; name: string; playing: boolean }[]>([]);
    let reads = 0;
    async function read() {
        const number = ++reads;
        try {
            const answer = await store.api.hidden();
            if (number === reads) hidden.value = answer.groups;
        } catch (error) {
            console.warn('The groups with hidden results cannot be read', error);
        }
    }
    // Every write of a group, here or elsewhere, and every game loaded, started or imported.
    store.onChange(() => void read());
    void read();

    const groups = computed(() => hidden.value.filter((group) => group.playing || group.id === form.group.value));
    const show = (id: number) => void store.write(id, (api) => api.hideResults(id, false));
    return { groups, show };
}
