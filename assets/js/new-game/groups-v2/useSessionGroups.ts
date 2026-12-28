/** Session groups on the new game page (the prop `sessionGroups`): what the drawer, the group select and the vests share. */
import type { Vest } from '@/design-system';
import type { GameMode } from '@/game-form/types';
import type { GameForm } from '@/game-form/useGameForm';
import { computed, shallowRef, watch, type MaybeRefOrGetter } from 'vue';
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

const SHOWN_KEY = 'lac-groups-shown';

export function useSessionGroups({ form, eventsUrl, vests, modes, api = new GroupsApi() }: SessionGroupsOptions) {
    const store = useGroupStore(api, eventsUrl);
    const people = useVestPeople({ form, store, vests, modes });
    /** The group the drawer shows; null is the list. A reload of the page comes back to it. */
    const shown = shallowRef<number | null>(Number(sessionStorage.getItem(SHOWN_KEY)) || null);
    watch(shown, (id) => (id === null ? sessionStorage.removeItem(SHOWN_KEY) : sessionStorage.setItem(SHOWN_KEY, String(id))));
    const vestExtras = computed(() => ({ dropTarget: people.dropTarget.value, notes: people.notes.value, people: people.options.value }));
    return { store, people, shown, vestExtras };
}
