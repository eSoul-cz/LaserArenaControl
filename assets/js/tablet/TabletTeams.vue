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
} from '@/design-system';
import type { TeamPatch } from '@/new-game/groups-v2/api';
import DividePanel from '@/new-game/groups-v2/DividePanel.vue';
import { shownStars } from '@/new-game/groups-v2/people';
import '@/new-game/groups-v2/PeoplePart.css';
import SameNameLine from '@/new-game/groups-v2/SameNameLine.vue';
import { useAddPeople } from '@/new-game/groups-v2/useAddPeople';
import type { GroupStore } from '@/new-game/groups-v2/useGroupStore';
import { usePersonDrag, type DropTarget } from '@/new-game/groups-v2/usePersonDrag';
import type { TeamKeyOf } from '@/new-game/groups-v2/useTeamKeys';
import { computed, nextTick, shallowRef, useTemplateRef, watchEffect } from 'vue';
import type { TabletApi, TeamWas } from './api';
import { TAKEN_MS, type PersonActs } from './types';

/** "Týmy": the teams with their people, dragged between them; a new team; dividing. */
const props = defineProps<{
    group: SessionGroup;
    store: GroupStore;
    api: TabletApi;
    teams: TeamDef[];
    vests: readonly number[];
    keyOf: TeamKeyOf;
    acts: PersonActs;
}>();

const persons = computed(() => new Map(props.group.persons.map((person) => [person.id, person])));
const active = computed(() => activeTeams(props.group));
const colourOf = (key: number) => props.teams.find((team) => team.key === key)?.color ?? '';
const members = (team: SessionTeam) => team.people.flatMap((id) => persons.value.get(id) ?? []);
const pool = computed(() =>
    props.group.persons
        .filter((person) => !active.value.some((team) => team.people.includes(person.id)))
        .sort((a, b) => a.displayName.localeCompare(b.displayName)),
);
const teamsFor = (person: Person) =>
    active.value.filter((team) => team.id !== person.teamId).map((team) => ({ ...team, color: colourOf(team.color) }));

const write = (task: () => Promise<unknown>) => props.store.write(props.group.id, task);

const adder = useAddPeople({
    group: () => props.group,
    store: props.store,
    keyOf: (team) => props.keyOf(team),
    maxSkill: () => 3,
    takenMs: TAKEN_MS,
});
const { suggestions, suggest, add, addLines } = adder;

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
/** The card whose line is open, by its lasting key. */
const adding = shallowRef<number | null>(null);
async function toggleAdd(key: number) {
    adding.value = adding.value === key ? null : key;
    await nextTick();
    if (adding.value === key) lines.get(key)?.focus();
}

async function newTeam(people: Person[] = []) {
    // By the lasting key: a team its people leave may be continued by another, which is not the new one.
    const before = new Set(active.value.map((team) => props.keyOf(team)));
    const data = people.length ? { people: people.map((person) => person.id), was: people.map(({ id, teamId }) => ({ id, teamId })) } : {};
    const shown = props.group.revision;
    const answer = await props.store.write(props.group.id, () => props.api.addTeam(props.group.id, data, shown));
    const made = answer && activeTeams(answer).find((team) => !before.has(props.keyOf(team)));
    if (!made) return;
    const key = props.keyOf(made);
    if (!people.length) adding.value = key;
    await nextTick();
    cards.get(key)?.focusName();
}

function move(person: Person, team: number | 'none' | 'new') {
    if (team === 'new') return void newTeam([person]);
    const to = team === 'none' ? null : team;
    if (person.teamId !== to) {
        const shown = props.group.revision;
        void write(() => props.api.updatePerson(props.group.id, person.id, { teamId: to }, { teamId: person.teamId }, shown));
    }
}
const { drag, press } = usePersonDrag((id: number, target: DropTarget) => {
    const person = persons.value.get(id);
    if (person && 'team' in target) move(person, target.team);
});

const root = useTemplateRef<HTMLDivElement>('root');
// What the finger is over shows it.
watchEffect(() => {
    const target = drag.value?.target;
    const over = target && 'team' in target ? (typeof target.team === 'number' ? `team:${target.team}` : target.team) : null;
    for (const node of root.value?.querySelectorAll<HTMLElement>('[data-drop]') ?? []) {
        node.toggleAttribute('data-over', node.dataset.drop === over);
    }
});

function divide(data: Parameters<TabletApi['divide']>[1]) {
    const shown = props.group.revision;
    const was = active.value.map((team) => ({ id: team.id, people: [...team.people] }));
    void write(() => props.api.divide(props.group.id, data, was, shown));
}

/* Each write says what was shown when it was asked for: it may wait behind another. */
function changeTeam(team: SessionTeam, data: TeamPatch, was: TeamWas) {
    const shown = props.group.revision;
    return write(() => props.api.updateTeam(props.group.id, team.id, data, was, shown));
}
function removeTeam({ id, name, people }: SessionTeam) {
    const shown = props.group.revision;
    const was = { name, people: [...people] };
    void write(() => props.api.removeTeam(props.group.id, id, was, shown));
}

const rowHandlers = (person: Person) => ({
    press: (event: PointerEvent) => press(person.id, person.displayName, event),
    move: (team: number | 'none' | 'new') => move(person, team),
    edit: () => props.acts.edit(person),
    wish: (vest: number | null) => props.acts.wish(person, vest),
    stars: (stars: number | null) => props.acts.stars(person, stars),
    pause: () => props.acts.pause(person),
});
</script>

<template>
    <div ref="root" class="app-group-people" :data-dragging="drag ? true : undefined">
        <DividePanel v-if="group.persons.length > 1" :group="group" @divide="divide" />
        <p class="app-tablet__note">{{ langText('tablet.teams.hint') }}</p>
        <SameNameLine :adding="adder" :persons="group.persons" :at="null" :open="adding" />
        <ul class="app-group-people__teams">
            <AppTeamCard
                v-for="team in active"
                :key="keyOf(team)"
                :ref="(card) => setCard(keyOf(team), card)"
                :team="team"
                :teams="teams"
                no-vests
                :playing="team.people.length > 0 && members(team).every((person) => person.playing)"
                :adding="adding === keyOf(team)"
                @rename="(name, done, from) => changeTeam(team, { name }, { name: from }).finally(done)"
                @colour="(color) => changeTeam(team, { color }, { color: team.color })"
                @pause="changeTeam(team, { paused: !team.paused }, { paused: team.paused })"
                @toggle-add="toggleAdd(keyOf(team))"
                @remove="removeTeam(team)"
            >
                <AppPersonRow
                    v-for="person in members(team)"
                    :key="person.id"
                    customer
                    :person="person"
                    :stars="shownStars(person.stars, 3)"
                    :teams="teamsFor(person)"
                    :vests="vests"
                    :max-skill="3"
                    v-on="rowHandlers(person)"
                />
                <template #add>
                    <AppPersonAdd
                        v-if="adding === keyOf(team)"
                        :ref="(line) => setLine(keyOf(team), line)"
                        card
                        :suggestions="suggestions"
                        :vests="vests"
                        :max-skill="3"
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
                    customer
                    :person="person"
                    :stars="shownStars(person.stars, 3)"
                    :teams="teamsFor(person)"
                    :vests="vests"
                    :max-skill="3"
                    v-on="rowHandlers(person)"
                />
            </ul>
            <p v-else class="app-group-people__count">
                {{ group.persons.length ? langText('sessionGroups.team.allIn') : langText('sessionGroups.team.noPeople') }}
            </p>
        </section>
        <Teleport to="body">
            <AppDragGhost v-if="drag" :name="drag.name" :x="drag.x" :y="drag.y" />
        </Teleport>
    </div>
</template>
