<script setup lang="ts">
import { langText } from '@/copy';
import { activeTeams, AppTextField, type Person, type TeamDef } from '@/design-system';
import type { PersonPatch } from '@/new-game/groups-v2/api';
import { storedStars } from '@/new-game/groups-v2/people';
import PhoneCode from '@/new-game/groups-v2/PhoneCode.vue';
import { useGroupStore } from '@/new-game/groups-v2/useGroupStore';
import { useTeamKeys } from '@/new-game/groups-v2/useTeamKeys';
import { HttpError } from '@/utils/http';
import { computed, onBeforeUnmount, reactive, ref, shallowRef, useTemplateRef, watch } from 'vue';
import { TabletApi, type PersonWas, type TabletSent } from './api';
import PersonSheet, { type SheetValues } from './PersonSheet.vue';
import TabletPeople from './TabletPeople.vue';
import TabletPrepare from './TabletPrepare.vue';
import TabletResults from './TabletResults.vue';
import TabletTeams from './TabletTeams.vue';
import type { PersonActs } from './types';

/** The group sent to the tablet, in the customers' parts (G-54): one for each thing they do. */
const props = defineProps<{
    sent: TabletSent;
    teams: TeamDef[];
    vests: readonly number[];
    eventsUrl: string;
    /** Raised when the group should be read again. */
    wake: number;
}>();
const emit = defineEmits<{ lost: [] }>();

/** After a first read that failed: the same revision asks for no other. */
const RETRY_MS = 5_000;

const api = new TabletApi(props.sent.token, () => emit('lost'));
const store = useGroupStore(api, props.eventsUrl);
const id = props.sent.groupId;
const group = computed(() => store.get(id));
let retry: number | undefined;
let gone = false;
async function read() {
    window.clearTimeout(retry);
    // A read that failed gives the group it had: asked again until what was sent is here
    const shown = await store.load(id);
    if ((!shown || shown.revision < props.sent.revision) && !gone) retry = window.setTimeout(() => void read(), RETRY_MS);
}
onBeforeUnmount(() => {
    gone = true;
    window.clearTimeout(retry);
});
void read();
watch(
    () => props.sent.revision,
    (revision) => revision > (group.value?.revision ?? -1) && void read(),
);
watch(
    () => props.wake,
    () => void read(),
);

const keyOf = useTeamKeys();
const write = <T,>(task: () => Promise<T>) => store.write(id, task);
/** A tap says what was shown then, and at which revision: its write may wait behind another. */
function patch(person: Person, data: PersonPatch, was: PersonWas) {
    const shown = group.value!.revision;
    void write(() => api.updatePerson(id, person.id, data, was, shown));
}

/* The sheet of one person. It stays, with what is typed in it, until LAC has taken what it says. */
const editing = shallowRef<number | null>(null);
/** The revision the open sheet shows. */
let openedAt = 0;
const saving = shallowRef(false);
const problem = shallowRef('');
const sheet = useTemplateRef<InstanceType<typeof PersonSheet>>('sheet');
const edited = computed(() => group.value?.persons.find((person) => person.id === editing.value) ?? null);
const active = computed(() => (group.value ? activeTeams(group.value) : []));
const choices = computed(() =>
    active.value.map((team) => ({ id: keyOf(team), name: team.name, color: props.teams.find((def) => def.key === team.color)?.color ?? '' })),
);
const teamKey = computed(() => {
    const team = active.value.find((item) => item.id === edited.value?.teamId);
    return team ? keyOf(team) : null;
});

function edit(person: Person) {
    openedAt = group.value!.revision;
    problem.value = '';
    editing.value = person.id;
}
function close() {
    editing.value = null;
}

const acts: PersonActs = {
    edit,
    wish: (person, vest) => patch(person, { preferredVest: vest }, { preferredVest: person.preferredVest }),
    stars: (person, shown) => patch(person, { stars: storedStars(shown, 3) }, { stars: person.stars }),
    pause: (person) => patch(person, { paused: !person.paused }, { paused: person.paused }),
};

/** A write of the sheet: it closes once LAC took it, else it says why and shows what is there now. */
async function fromSheet(person: Person, task: (shown: number) => Promise<unknown>) {
    const shown = openedAt;
    saving.value = true;
    problem.value = '';
    const done = await write(async () => {
        try {
            return await task(shown);
        } catch (error) {
            // The sheet of another person may be open by now
            if (editing.value === person.id) {
                problem.value = error instanceof HttpError ? error.detail || error.title : langText('shell.error.title');
            }
            throw error;
        }
    });
    saving.value = false;
    if (editing.value !== person.id) return;
    if (done !== undefined) return close();
    openedAt = group.value!.revision;
    sheet.value?.refresh();
}

/** Only what was changed in the sheet is written, against what it showed when it opened. */
function save(values: SheetValues, was: SheetValues, person: Person) {
    const data: PersonPatch = {};
    const seen: PersonWas = {};
    if (values.name !== was.name) {
        data.name = values.name;
        seen.name = was.name;
    }
    if (values.preferredVest !== was.preferredVest) {
        data.preferredVest = values.preferredVest;
        seen.preferredVest = was.preferredVest;
    }
    if (values.team === was.team) {
        if (!Object.keys(data).length) return close();
        return void fromSheet(person, (shown) => api.updatePerson(id, person.id, data, seen, shown));
    }
    const choice = values.team;
    void fromSheet(person, async (shown) => {
        if (typeof choice === 'string') {
            const made = await api.addTeam(id, { name: choice, people: [person.id], was: [{ id: person.id, teamId: person.teamId }] }, shown);
            store.apply(made);
            return Object.keys(data).length ? api.updatePerson(id, person.id, data, seen, shown) : made;
        }
        const team = choice === null ? null : active.value.find((item) => keyOf(item) === choice)?.id;
        // The operator removed the chosen team meanwhile: nothing is written, the person stays where they are
        if (team === undefined) throw new HttpError(409, langText('tablet.operator'), '', { values: { reason: 'operator' } });
        return api.updatePerson(id, person.id, { ...data, teamId: team }, { ...seen, teamId: person.teamId }, shown);
    });
}
/** As the sheet showed them. */
function remove({ id: personId, displayName: name, stars, preferredVest, paused, teamId }: Person) {
    const person = edited.value!;
    void fromSheet(person, (shown) => api.removePerson(id, personId, { name, stars, preferredVest, paused, teamId }, shown));
}

/* The group's name: what was there when the typing began is what it is saved against. */
const title = ref('');
let titleWas: { name: string; revision: number } | null = null;
const showTitle = () => titleWas === null && (title.value = group.value?.name ?? '');
watch(() => group.value?.name, showTitle, { immediate: true });
function saveTitle() {
    const was = titleWas;
    titleWas = null;
    const name = title.value.trim();
    if (was === null || !name || name === was.name) return void showTitle();
    void write(() => api.rename(id, name, was.name, was.revision)).finally(showTitle);
}

type Part = 'people' | 'teams' | 'prepare' | 'results';
const part = shallowRef<Part>('people');
/** The parts opened so far; they stay, with what is typed in them. */
const seen = reactive(new Set<Part>(['people']));
function open(next: Part) {
    seen.add(next);
    part.value = next;
    window.scrollTo({ top: 0 });
}
const parts = computed<{ id: Part; icon: string; label: string }[]>(() => [
    { id: 'people', icon: 'user', label: langText('tablet.part.people') },
    { id: 'teams', icon: 'people-group', label: langText('tablet.part.teams') },
    { id: 'prepare', icon: 'circle-play', label: langText('tablet.part.prepare') },
    { id: 'results', icon: 'trophy', label: langText('tablet.part.results') },
]);
</script>

<template>
    <main v-if="group" class="app-tablet__body" data-picker-bounds>
        <h1 class="visually-hidden">{{ group.name }}</h1>
        <AppTextField
            v-model="title"
            :label="langText('sessionGroups.index.name')"
            maxlength="50"
            autocomplete="off"
            enterkeyhint="done"
            @focus="titleWas ??= { name: group.name, revision: group.revision }"
            @blur="saveTitle"
            @keydown.enter="($event.target as HTMLInputElement).blur()"
        />
        <PhoneCode v-if="group.phone" :group="group" :api="api" />
        <h2>{{ parts.find((item) => item.id === part)!.label }}</h2>
        <TabletPeople v-show="part === 'people'" :group="group" :store="store" :teams="teams" :vests="vests" :key-of="keyOf" :acts="acts" />
        <TabletTeams
            v-if="seen.has('teams')"
            v-show="part === 'teams'"
            :group="group"
            :store="store"
            :api="api"
            :teams="teams"
            :vests="vests"
            :key-of="keyOf"
            :acts="acts"
        />
        <TabletPrepare v-if="seen.has('prepare')" v-show="part === 'prepare'" :group="group" :store="store" :teams="teams" :vests="vests" />
        <TabletResults v-if="seen.has('results')" v-show="part === 'results'" :group="group" :api="api" :teams="teams" />
        <nav class="app-tablet__parts" :aria-label="langText('tablet.parts')">
            <button
                v-for="item in parts"
                :key="item.id"
                type="button"
                class="app-tablet__part"
                :aria-current="item.id === part ? 'page' : undefined"
                @click="open(item.id)"
            >
                <i class="fa-solid" :class="`fa-${item.icon}`" aria-hidden="true"></i>
                <span>{{ item.label }}</span>
            </button>
        </nav>
        <Teleport to="body">
            <PersonSheet
                ref="sheet"
                :person="edited"
                :team="teamKey"
                :teams="choices"
                :vests="vests"
                :saving="saving"
                :problem="problem"
                @close="close"
                @save="save"
                @remove="remove"
            />
        </Teleport>
    </main>
    <p v-else class="app-tablet__waiting" role="status">{{ langText('tablet.loading') }}</p>
</template>
