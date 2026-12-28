<script setup lang="ts">
import { langText, langTextPlural } from '@/copy';
import {
    activeTeams,
    AppColorButton,
    AppDragGhost,
    AppPersonAdd,
    AppPersonRow,
    AppTeamCard,
    type Person,
    type SessionGroup,
    type SessionTeam,
    type TeamDef,
    type TeamKey,
} from '@/design-system';
import { computed, nextTick, shallowRef, useTemplateRef, watch, watchEffect } from 'vue';
import type { GroupsApi, PersonPatch } from './api';
import DividePanel from './DividePanel.vue';
import { mergeable, shownStars, storedStars } from './people';
import './PeoplePart.css';
import PersonDialog from './PersonDialog.vue';
import SameNameLine from './SameNameLine.vue';
import { useAddPeople } from './useAddPeople';
import type { GroupStore } from './useGroupStore';
import { usePersonDrag, type DropTarget } from './usePersonDrag';
import { madeTeam, useTeamKeys } from './useTeamKeys';
import type { VestPeople } from './useVestPeople';

/** "Hráči a týmy": the line that adds people, and the teams. */
const props = defineProps<{
    group: SessionGroup;
    store: GroupStore;
    people: VestPeople;
    teams: TeamDef[];
    /** The vest numbers of the system. */
    vests: readonly number[];
    maxSkill: 3 | 6;
}>();

const keyOf = useTeamKeys();
const persons = computed(() => new Map(props.group.persons.map((person) => [person.id, person])));
const active = computed(() => activeTeams(props.group));
const colourOf = (key: TeamKey) => props.teams.find((team) => team.key === key)?.color ?? '';
/** The teams by their lasting key, as the lines choose them. */
const choices = computed(() => active.value.map((team) => ({ id: keyOf(team), name: team.name, color: colourOf(team.color) })));
const retired = computed(() => props.group.teams.filter((team) => team.retired && team.games > 0));
const pool = computed(() =>
    props.group.persons
        .filter((person) => !active.value.some((team) => team.people.includes(person.id)))
        .sort((a, b) => a.displayName.localeCompare(b.displayName)),
);
const members = (team: SessionTeam) => team.people.flatMap((id) => persons.value.get(id) ?? []);

/** How each team's strength compares, once two teams have people; nothing while a team's strength is a guess. */
const balance = computed(() => {
    const filled = active.value.filter((team) => team.people.length > 0);
    const result = new Map<number, 'stronger' | 'even' | 'weaker'>();
    if (filled.length < 2 || filled.some((team) => !team.rated)) return result;
    const mean = filled.reduce((sum, team) => sum + team.strength, 0) / filled.length;
    // Within 8 % of each other the teams count as even.
    for (const team of filled) result.set(team.id, team.strength > mean * 1.04 ? 'stronger' : team.strength < mean * 0.96 ? 'weaker' : 'even');
    return result;
});

/** The earlier of the two names that look alike: only the later one carries the sign. */
function similarTo(person: Person) {
    const other = person.similarTo.find((id) => id < person.id);
    const found = other === undefined ? undefined : persons.value.get(other);
    return found ? { id: found.id, name: found.displayName } : null;
}

const adder = useAddPeople({ group: () => props.group, store: props.store, keyOf, maxSkill: () => props.maxSkill });
const { suggestions, suggest, add, addLines } = adder;

const write = (task: (api: GroupsApi) => Promise<unknown>) => void props.store.write(props.group.id, task);
const patch = (person: number, data: PersonPatch) => write((api) => api.updatePerson(props.group.id, person, data));
/** The id of the team as it is when a write's turn comes: an earlier write may have replaced a team that has played. */
const currentTeam = (key: number) => activeTeams(props.store.get(props.group.id)!).find((team) => keyOf(team) === key)?.id ?? key;
const writeTeam = (team: SessionTeam, task: (api: GroupsApi, id: number) => Promise<unknown>) => {
    const key = keyOf(team);
    return props.store.write(props.group.id, (api) => task(api, currentTeam(key)));
};

const cards = new Map<number, InstanceType<typeof AppTeamCard>>();
function setCard(key: number, card: unknown) {
    if (card) cards.set(key, card as InstanceType<typeof AppTeamCard>);
    else cards.delete(key);
}
const lines = new Map<number, InstanceType<typeof AppPersonAdd>>();
function setLine(key: number, line: unknown) {
    if (line) lines.set(key, line as InstanceType<typeof AppPersonAdd>);
    else lines.delete(key);
}
const mainLine = useTemplateRef<InstanceType<typeof AppPersonAdd>>('mainLine');

/** The card whose line is open, by its lasting key. */
const adding = shallowRef<number | null>(null);
async function toggleAdd(key: number) {
    adding.value = adding.value === key ? null : key;
    await nextTick();
    if (adding.value === key) lines.get(key)?.focus();
}

/** A new team: its name first, then its people into the line in its card. */
async function newTeam(people: number[] = []) {
    const known = new Set<number>();
    const answer = await props.store.write(props.group.id, (api) => {
        // Read at the write's turn: an earlier one may have added or replaced a team.
        for (const team of activeTeams(props.store.get(props.group.id)!)) known.add(team.id);
        return api.addTeam(props.group.id, people.length ? { people } : {});
    });
    const made = answer && madeTeam(answer, known);
    if (!made) return;
    const key = keyOf(made);
    if (!people.length) adding.value = key;
    await nextTick();
    cards.get(key)?.focusName();
}

async function move(person: number, team: number | 'none' | 'new') {
    if (team === 'new') return newTeam([person]);
    const to = team === 'none' ? null : team;
    if ((persons.value.get(person)?.teamId ?? null) === to) return;
    const key = to === null ? null : keyOf({ id: to, continues: null });
    await props.store.write(props.group.id, (api) => api.updatePerson(props.group.id, person, { teamId: key === null ? null : currentTeam(key) }));
}

function dropped(person: number, target: DropTarget) {
    // Another window may have removed them while they were dragged.
    const dragged = persons.value.get(person);
    if (!dragged) return;
    if ('vest' in target) props.people.put(props.group, dragged, target.vest);
    else void move(person, target.team);
}
const { drag, press } = usePersonDrag(dropped);
watch(drag, (value) => props.people.aim(value?.target && 'vest' in value.target ? value.target.vest : null));

const root = useTemplateRef<HTMLDivElement>('root');
const panel = computed(() => (drag.value ? (root.value?.closest('dialog') ?? null) : null));
// What the pointer is over shows it.
watchEffect(() => {
    const target = drag.value?.target;
    const over = target && 'team' in target ? (typeof target.team === 'number' ? `team:${target.team}` : target.team) : null;
    for (const node of root.value?.querySelectorAll<HTMLElement>('[data-drop]') ?? []) {
        node.toggleAttribute('data-over', node.dataset.drop === over);
    }
});

const editing = shallowRef<number | null>(null);
const edited = computed(() => (editing.value === null ? null : (persons.value.get(editing.value) ?? null)));
/** A merge asks nothing: the line above takes the last one back. */
const merge = (person: number, into: number) => void props.people.merge(props.group.id, person, into);
const distinct = (person: number, from: number) => write((api) => api.distinct(props.group.id, person, from));
const merged = computed(() => props.people.merged(props.group.id));
function mergeInto(into: number) {
    const person = editing.value!;
    editing.value = null;
    merge(person, into);
}
function save(data: PersonPatch) {
    const person = editing.value!;
    editing.value = null;
    if (Object.keys(data).length) patch(person, data);
}
function remove() {
    const person = editing.value!;
    editing.value = null;
    write((api) => api.removePerson(props.group.id, person));
}

const teamsFor = (person: Person) =>
    active.value.filter((team) => team.id !== person.teamId).map((team) => ({ ...team, color: colourOf(team.color) }));

/** The row moves to another card and its handle with it: the keyboard stays with the person. */
async function moveByMenu(person: number, team: number | 'none' | 'new') {
    await move(person, team);
    // A new team takes the cursor to its name instead.
    if (team === 'new') return;
    await nextTick();
    if (document.activeElement && document.activeElement !== document.body && document.activeElement.isConnected) return;
    root.value?.querySelector<HTMLElement>(`[data-person="${person}"] .app-person-row__handle`)?.focus();
}

const rowHandlers = (person: Person) => ({
    toggle: () => props.people.toggle(props.group, person),
    press: (event: PointerEvent) => press(person.id, person.displayName, event),
    move: (team: number | 'none' | 'new') => moveByMenu(person.id, team),
    edit: () => (editing.value = person.id),
    wish: (vest: number | null) => patch(person.id, { preferredVest: vest }),
    stars: (stars: number | null) => patch(person.id, { stars: storedStars(stars, props.maxSkill) }),
    pause: () => patch(person.id, { paused: !person.paused }),
    merge: (into: number) => merge(person.id, into),
    distinct: (from: number) => distinct(person.id, from),
});

defineExpose({ focus: () => mainLine.value?.focus() });
</script>

<template>
    <div ref="root" class="app-group-people" :data-dragging="drag ? true : undefined">
        <div v-if="merged" class="app-group-people__merged" role="status">
            <span>{{ langText('sessionGroups.merge.done', { name: merged.from, into: merged.into }) }}</span>
            <AppColorButton outline color="secondary" size="s" icon="rotate-left" @click="people.unmerge(group.id)">{{
                langText('sessionGroups.merge.undo')
            }}</AppColorButton>
        </div>
        <AppPersonAdd
            ref="mainLine"
            :teams="choices"
            :colours="teams"
            :suggestions="suggestions"
            :vests="vests"
            :max-skill="maxSkill"
            @add="(draft) => add(draft, mainLine)"
            @lines="(names, team) => addLines(names, team)"
            @query="suggest"
        />
        <SameNameLine
            :adding="adder"
            :persons="group.persons"
            :at="null"
            :open="adding"
            merging
            @merge="merge"
            @distinct="distinct"
            @answered="mainLine?.focus()"
        />
        <DividePanel v-if="group.persons.length > 1" :group="group" :store="store" />

        <ul class="app-group-people__teams">
            <AppTeamCard
                v-for="team in active"
                :key="keyOf(team)"
                :ref="(card) => setCard(keyOf(team), card)"
                :team="team"
                :teams="teams"
                :balance="balance.get(team.id) ?? null"
                :all-on-vests="people.teamOnVests(group, team)"
                :playing="team.people.length > 0 && members(team).every((person) => person.playing)"
                :adding="adding === keyOf(team)"
                @rename="(name, done) => writeTeam(team, (api, id) => api.updateTeam(group.id, id, { name })).finally(done)"
                @colour="(color) => writeTeam(team, (api, id) => api.updateTeam(group.id, id, { color }))"
                @pause="writeTeam(team, (api, id) => api.updateTeam(group.id, id, { paused: !team.paused }))"
                @vests="people.toggleTeam(group, team)"
                @toggle-add="toggleAdd(keyOf(team))"
                @remove="writeTeam(team, (api, id) => api.removeTeam(group.id, id))"
            >
                <AppPersonRow
                    v-for="person in members(team)"
                    :key="person.id"
                    :person="person"
                    :stars="shownStars(person.stars, maxSkill)"
                    :vest="people.onVests.value.get(person.id) ?? null"
                    :teams="teamsFor(person)"
                    :similar="similarTo(person)"
                    :vests="vests"
                    :max-skill="maxSkill"
                    v-on="rowHandlers(person)"
                />
                <template #add>
                    <AppPersonAdd
                        v-if="adding === keyOf(team)"
                        :ref="(line) => setLine(keyOf(team), line)"
                        card
                        :suggestions="suggestions"
                        :vests="vests"
                        :max-skill="maxSkill"
                        @add="(draft) => add({ ...draft, team: keyOf(team) }, lines.get(keyOf(team)) ?? null, keyOf(team))"
                        @lines="(names) => addLines(names, keyOf(team), keyOf(team))"
                        @query="suggest"
                    />
                    <SameNameLine
                        v-if="adding === keyOf(team)"
                        :adding="adder"
                        :persons="group.persons"
                        :at="keyOf(team)"
                        :open="adding"
                        merging
                        @merge="merge"
                        @distinct="distinct"
                        @answered="lines.get(keyOf(team))?.focus()"
                    />
                </template>
            </AppTeamCard>
            <li class="app-group-people__new" data-drop="new">
                <AppColorButton color="success" icon="plus" @click="newTeam()">{{ langText('sessionGroups.team.new') }}</AppColorButton>
                <p>{{ langText('sessionGroups.team.dropHere') }}</p>
            </li>
        </ul>

        <section class="app-group-people__pool" data-drop="none">
            <h3>
                {{ langText('sessionGroups.team.none') }}
                <span class="app-group-people__count">{{
                    langTextPlural('sessionGroups.people.one', 'sessionGroups.people.plural', pool.length, { count: pool.length })
                }}</span>
            </h3>
            <ul v-if="pool.length">
                <AppPersonRow
                    v-for="person in pool"
                    :key="person.id"
                    :person="person"
                    :stars="shownStars(person.stars, maxSkill)"
                    :vest="people.onVests.value.get(person.id) ?? null"
                    :teams="teamsFor(person)"
                    :similar="similarTo(person)"
                    :vests="vests"
                    :max-skill="maxSkill"
                    v-on="rowHandlers(person)"
                />
            </ul>
            <p v-else class="app-group-people__count">
                {{ group.persons.length ? langText('sessionGroups.team.allIn') : langText('sessionGroups.team.noPeople') }}
            </p>
        </section>

        <details v-if="retired.length" class="app-group-people__retired">
            <summary>{{ langText('sessionGroups.team.retired') }}</summary>
            <ul>
                <li v-for="team in retired" :key="team.id">
                    <s>{{ team.name }}</s>
                    <span class="app-group-people__count">{{ team.people.flatMap((id) => persons.get(id)?.displayName ?? []).join(', ') }}</span>
                </li>
            </ul>
        </details>

        <Teleport v-if="drag" :to="panel ?? 'body'">
            <AppDragGhost :name="drag.name" :x="drag.x" :y="drag.y" />
        </Teleport>

        <PersonDialog
            :person="edited"
            :others="editing === null ? [] : mergeable(group, editing)"
            @close="editing = null"
            @save="save"
            @remove="remove"
            @merge="mergeInto"
        />
    </div>
</template>
