<script setup lang="ts">
import { langText } from '@/copy';
import { activeTeams, AppTextField, type Person, type TeamDef } from '@/design-system';
import type { PersonPatch } from '@/new-game/groups-v2/api';
import { storedStars } from '@/new-game/groups-v2/people';
import { useGroupStore } from '@/new-game/groups-v2/useGroupStore';
import { useTeamKeys } from '@/new-game/groups-v2/useTeamKeys';
import { computed, reactive, ref, shallowRef, watch } from 'vue';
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

const api = new TabletApi(props.sent.token, () => emit('lost'));
const store = useGroupStore(api, props.eventsUrl);
const id = props.sent.groupId;
const group = computed(() => store.get(id));
const read = () => void store.load(id);
read();
watch(
    () => props.sent.revision,
    (revision) => revision > (group.value?.revision ?? -1) && read(),
);
watch(() => props.wake, read);

const keyOf = useTeamKeys();
const write = (task: () => Promise<unknown>) => store.write(id, task);
const patch = (person: Person, data: PersonPatch, was: PersonWas) => void write(() => api.updatePerson(id, person.id, data, was));

const editing = shallowRef<number | null>(null);
const edited = computed(() => group.value?.persons.find((person) => person.id === editing.value) ?? null);
const active = computed(() => (group.value ? activeTeams(group.value) : []));
const choices = computed(() =>
    active.value.map((team) => ({ id: keyOf(team), name: team.name, color: props.teams.find((def) => def.key === team.color)?.color ?? '' })),
);
const teamKey = computed(() => {
    const team = active.value.find((item) => item.id === edited.value?.teamId);
    return team ? keyOf(team) : null;
});

const acts: PersonActs = {
    edit: (person) => (editing.value = person.id),
    wish: (person, vest) => patch(person, { preferredVest: vest }, { preferredVest: person.preferredVest }),
    stars: (person, shown) => patch(person, { stars: storedStars(shown, 3) }, { stars: person.stars }),
    pause: (person) => patch(person, { paused: !person.paused }, { paused: person.paused }),
};

/** Only what was changed in the sheet is written, against what it showed when it opened. */
function save(values: SheetValues, was: SheetValues, person: Person) {
    editing.value = null;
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
        if (Object.keys(data).length) patch(person, data, seen);
        return;
    }
    const choice = values.team;
    void write(async () => {
        if (typeof choice === 'string') {
            const made = await api.addTeam(id, { name: choice, people: [person.id], was: [{ id: person.id, teamId: person.teamId }] });
            store.apply(made);
            return Object.keys(data).length ? api.updatePerson(id, person.id, data, seen) : made;
        }
        const team = choice === null ? null : (active.value.find((item) => keyOf(item) === choice)?.id ?? null);
        return api.updatePerson(id, person.id, { ...data, teamId: team }, { ...seen, teamId: person.teamId });
    });
}
function remove(person: Person) {
    editing.value = null;
    void write(() => api.removePerson(id, person.id));
}

/* The group's name: what was there when the typing began is what it is saved against. */
const title = ref('');
let titleWas: string | null = null;
const showTitle = () => titleWas === null && (title.value = group.value?.name ?? '');
watch(() => group.value?.name, showTitle, { immediate: true });
function saveTitle() {
    const was = titleWas;
    titleWas = null;
    const name = title.value.trim();
    if (was === null || !name || name === was) return void showTitle();
    void write(() => api.rename(id, name, was)).finally(showTitle);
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
            @focus="titleWas ??= group.name"
            @blur="saveTitle"
            @keydown.enter="($event.target as HTMLInputElement).blur()"
        />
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
            <PersonSheet :person="edited" :team="teamKey" :teams="choices" :vests="vests" @close="editing = null" @save="save" @remove="remove" />
        </Teleport>
    </main>
    <p v-else class="app-tablet__waiting" role="status">{{ langText('tablet.loading') }}</p>
</template>
