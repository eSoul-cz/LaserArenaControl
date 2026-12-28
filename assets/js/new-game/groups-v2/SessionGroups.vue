<script setup lang="ts">
import { AppGroupIndex, nameKey, type SessionGroup, type TeamDef, type Vest } from '@/design-system';
import { isActive } from '@/game-form/players';
import type { GameForm } from '@/game-form/useGameForm';
import { request } from '@/utils/http';
import { computed, nextTick, shallowRef, useTemplateRef, watch } from 'vue';
import type { NewGroup } from './api';
import GroupView from './GroupView.vue';
import { useGroupIndex } from './useGroupIndex';
import type { GroupStore } from './useGroupStore';
import type { VestPeople } from './useVestPeople';

/** The drawer "Skupiny" with session groups: the list, and one group. */
const props = defineProps<{
    /** The drawer is open: what it shows is read then. */
    open: boolean;
    system: number;
    store: GroupStore;
    people: VestPeople;
    form: GameForm;
    teams: TeamDef[];
    vests: readonly Pick<Vest, 'num'>[];
}>();
/** The group shown; null is the list. */
const shown = defineModel<number | null>('group', { required: true });
const emit = defineEmits<{
    /** A group was made, renamed or archived: the group select lists them. */
    changed: [];
    close: [];
}>();

const index = useGroupIndex(props.store);
const vestNumbers = computed(() => props.vests.map((vest) => vest.num));
const name = shallowRef('');
const group = computed(() => (shown.value === null ? undefined : props.store.get(shown.value)));
/** The code of the game on the console, when one is loaded or running. */
const running = shallowRef<string | null>(null);

async function readRunning() {
    try {
        const loaded = await request<{ finished?: boolean; ended?: boolean; game?: { code?: string } }>(`/api/game/loaded?system=${props.system}`);
        running.value = loaded.finished || loaded.ended ? null : (loaded.game?.code ?? null);
    } catch {
        // None loaded is a 404.
        running.value = null;
    }
}

watch(
    () => [props.open, shown.value] as const,
    ([open, id]) => {
        index.show(open && id === null);
        if (!open) return;
        if (id === null) void readRunning();
        else void read(id);
    },
    { immediate: true },
);

/** Gone, or LAC could not take the group over while a game was being saved: the list, to open it again. */
async function read(id: number) {
    if (!(await props.store.load(id)) && shown.value === id) shown.value = null;
}

const root = useTemplateRef<HTMLDivElement>('root');
async function toList() {
    const left = shown.value;
    shown.value = null;
    await nextTick();
    root.value?.querySelector<HTMLElement>(`[data-group="${left}"]`)?.focus();
}

async function create(data: NewGroup): Promise<SessionGroup | undefined> {
    const made = await props.store.write(null, (api) => api.create(data));
    if (!made) return undefined;
    name.value = '';
    emit('changed');
    shown.value = made.id;
    return made;
}

const named = () => props.form.activeVests.value;

async function createFromForm(typed: string) {
    const rows = named().map((vest) => {
        const player = props.form.players[vest]!;
        return {
            vest,
            name: player.name,
            ...(player.code && { code: player.code }),
            // A mode without teams has only the vests' colours: no teams of them.
            ...(props.form.showTeams.value && player.team !== null && { color: player.team }),
        };
    });
    const made = await create({ ...(typed && { name: typed }), fromPlayers: rows });
    if (!made) return;
    // The game in the form is this group's: its rows are its people.
    props.form.groupCreated(made.id, made.name);
    const used = new Set<number>();
    for (const row of rows) {
        const player = props.form.players[row.vest]!;
        if (!isActive(player) || player.name !== row.name) continue;
        const person = made.persons.find((item) => !used.has(item.id) && nameKey(item.name) === nameKey(row.name));
        if (!person) continue;
        used.add(person.id);
        props.form.setPerson(row.vest, { id: person.id, name: person.displayName, code: person.code ?? player.code });
    }
}

async function createFromRunning(typed: string) {
    if (running.value !== null) await create({ ...(typed && { name: typed }), fromGame: running.value });
}

async function restore(id: number) {
    await props.store.write(id, (api) => api.restore(id));
    emit('changed');
}
</script>

<template>
    <div ref="root" class="app-session-groups">
        <AppGroupIndex
            v-if="shown === null"
            v-model:search="index.search.value"
            v-model:archive="index.archive.value"
            v-model:name="name"
            :groups="index.groups.value"
            :more="index.more.value"
            :archived="index.archived.value"
            :more-archived="index.moreArchived.value"
            :from-form="named().length > 0"
            :from-running="running !== null"
            @create="(typed) => create({ name: typed })"
            @create-from-form="createFromForm"
            @create-from-running="createFromRunning"
            @open="shown = $event"
            @restore="restore"
            @more="index.loadMore"
        />
        <GroupView
            v-else-if="group"
            :key="group.id"
            :group="group"
            :store="store"
            :people="people"
            :teams="teams"
            :vests="vestNumbers"
            :max-skill="form.maxSkill.value"
            @back="toList"
            @show-vests="emit('close')"
            @changed="emit('changed')"
        />
    </div>
</template>
