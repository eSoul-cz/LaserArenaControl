/** Session groups on the new game page (the prop `sessionGroups`): what the drawer, the group select and the vests share. */
import type { Vest } from '@/design-system';
import type { GameMode } from '@/game-form/types';
import type { GameForm } from '@/game-form/useGameForm';
import { computed, shallowRef, type MaybeRefOrGetter } from 'vue';
import { GroupsApi } from './api';
import { useGroupStore } from './useGroupStore';
import { useVestPeople } from './useVestPeople';

export interface SessionGroupsOptions {
    form: GameForm;
    eventsUrl: string;
    vests: MaybeRefOrGetter<readonly Pick<Vest, 'num' | 'status'>[]>;
    modes?: MaybeRefOrGetter<readonly Pick<GameMode, 'id' | 'type'>[]>;
    api?: GroupsApi;
}

export function useSessionGroups({ form, eventsUrl, vests, modes, api = new GroupsApi() }: SessionGroupsOptions) {
    const store = useGroupStore(api, eventsUrl);
    const people = useVestPeople({ form, store, vests, modes });
    /** The group the drawer shows; null is the list. */
    const shown = shallowRef<number | null>(null);
    const vestExtras = computed(() => ({
        dropTarget: people.dropTarget.value,
        notes: people.notes.value,
        people: people.options.value,
        // Enter keeps what was typed only while a group is chosen; without one the field is today's.
        keepTyped: form.group.value !== null,
    }));
    return { store, people, shown, vestExtras };
}
