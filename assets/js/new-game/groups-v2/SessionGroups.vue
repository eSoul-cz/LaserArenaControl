<script setup lang="ts">
import { useNotifications } from '@/composables/useNotifications';
import { langText } from '@/copy';
import { AppGroupIndex, NAME_MAX, nameKey, type SessionGroup, type TeamDef, type Vest } from '@/design-system';
import { isActive } from '@/game-form/players';
import type { GameForm } from '@/game-form/useGameForm';
import { computed, nextTick, shallowRef, useTemplateRef, watch } from 'vue';
import type { NewGroup } from './api';
import GroupView from './GroupView.vue';
import type { Archiving } from './useArchiving';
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
    archiving: Archiving;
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
    /** The vest whose name is too long to be a person of a group. */
    longName: [vest: number];
}>();

const index = useGroupIndex(props.store);
const vestNumbers = computed(() => props.vests.map((vest) => vest.num));
const name = shallowRef('');
const group = computed(() => (shown.value === null ? undefined : props.store.get(shown.value)));
/** The game on the console that is loaded or running and no group has: its code and the names in it. */
const running = shallowRef<{ code: string; names: string[] } | null>(null);
const named = () => props.form.activeVests.value;

/** A game of a group already is nothing to make one from. */
async function readRunning() {
    try {
        const { code, group, names } = await props.store.api.running(props.system);
        running.value = group === null && code !== null ? { code, names } : null;
    } catch (error) {
        console.warn('The game on the console cannot be read', error);
    }
}
// A game loaded or started while the list is on screen.
props.store.onChange(() => {
    if (props.open && shown.value === null) void readRunning();
});

/**
 * The form holds that game, and not the next one typed ahead: at least half of its names play there. Both buttons then
 * mean the same, and the form's own would make a group without the game.
 */
const formIsRunning = computed(() => {
    if (!running.value) return false;
    const playing = new Set(running.value.names.map(nameKey));
    const rows = named();
    return rows.length > 0 && rows.filter((vest) => playing.has(nameKey(props.form.players[vest]!.name))).length * 2 >= rows.length;
});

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

const formRows = () =>
    named().map((vest) => {
        const player = props.form.players[vest]!;
        return {
            vest,
            name: player.name,
            ...(player.code && { code: player.code }),
            // A mode without teams has only the vests' colours: no teams of them.
            ...(props.form.showTeams.value && player.team !== null && { color: player.team }),
        };
    });

/** LAC refuses the whole group for one name past the limit: its row is shown instead. */
function tooLong(rows: ReturnType<typeof formRows>): boolean {
    const row = rows.find((item) => !item.code && item.name.trim().length > NAME_MAX);
    if (!row) return false;
    useNotifications().notify({
        type: 'danger',
        content: langText('sessionGroups.vests.tooLong', {
            vest: String(row.vest),
            count: String(row.name.trim().length),
            max: String(NAME_MAX),
        }),
    });
    emit('longName', row.vest);
    return true;
}

/**
 * The game in the form is this group's: its rows are its people.
 *
 * @returns The rows nobody of the group was found for. `used` are those given to a row already.
 */
function link(made: SessionGroup, rows: ReturnType<typeof formRows>, used = new Set<number>()) {
    props.form.groupCreated(made.id, made.name);
    return rows.filter((row) => {
        const player = props.form.players[row.vest]!;
        if (!isActive(player) || player.name !== row.name) return false;
        const person = made.persons.find((item) => !used.has(item.id) && nameKey(item.name) === nameKey(row.name));
        if (!person) return true;
        used.add(person.id);
        props.form.setPerson(row.vest, { id: person.id, name: person.displayName, code: person.code ?? player.code });
        return false;
    });
}

async function createFromForm(typed: string) {
    // The game may have been loaded or started since the list was shown.
    await readRunning();
    if (formIsRunning.value) return createFromRunning(typed);
    const rows = formRows();
    if (tooLong(rows)) return;
    const made = await create({ ...(typed && { name: typed }), fromPlayers: rows });
    if (made) link(made, rows);
}

async function createFromRunning(typed: string) {
    if (running.value === null) return;
    const rows = formIsRunning.value && typeof props.form.group.value !== 'number' ? formRows() : null;
    if (rows && tooLong(rows)) return;
    const made = await create({ ...(typed && { name: typed }), fromGame: running.value.code });
    if (!made || !rows) return;
    // Who stands in the form and does not play the game is the group's too
    const used = new Set<number>();
    const rest = link(made, rows, used);
    if (!rest.length) return;
    const added = await props.store.write(made.id, (api) =>
        api.addPeople(
            made.id,
            rest.map(({ name, code }) => ({ name, ...(code && { code }) })),
            'new',
        ),
    );
    if (added) link(added, rest, used);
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
            :from-form="named().length > 0 && typeof form.group.value !== 'number' && !formIsRunning"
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
            :archiving="archiving"
            :teams="teams"
            :vests="vestNumbers"
            :max-skill="form.maxSkill.value"
            :open="open"
            @back="toList"
            @show-vests="emit('close')"
            @changed="emit('changed')"
        />
    </div>
</template>
