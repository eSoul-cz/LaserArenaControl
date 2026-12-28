<script setup lang="ts">
import { langText, langTextPlural } from '@/copy';
import { activeTeams, AppPersonAdd, AppPersonRow, type Person, type SessionGroup, type TeamDef } from '@/design-system';
import { shownStars } from '@/new-game/groups-v2/people';
import SameNameLine from '@/new-game/groups-v2/SameNameLine.vue';
import { useAddPeople } from '@/new-game/groups-v2/useAddPeople';
import type { GroupStore } from '@/new-game/groups-v2/useGroupStore';
import type { TeamKeyOf } from '@/new-game/groups-v2/useTeamKeys';
import { computed, useTemplateRef } from 'vue';
import NickHint from './NickHint.vue';
import { TAKEN_MS, type PersonActs } from './types';

/** "Lidé": the line that adds, and everybody by name. A tap on a person changes their team; nothing is dragged (G-72). */
const props = defineProps<{
    group: SessionGroup;
    store: GroupStore;
    teams: TeamDef[];
    vests: readonly number[];
    keyOf: TeamKeyOf;
    acts: PersonActs;
}>();

const active = computed(() => activeTeams(props.group));
const choices = computed(() =>
    active.value.map((team) => ({ id: props.keyOf(team), name: team.name, color: props.teams.find((def) => def.key === team.color)?.color ?? '' })),
);
const persons = computed(() => [...props.group.persons].sort((a, b) => a.displayName.localeCompare(b.displayName)));
const teamName = (person: Person) => active.value.find((team) => team.id === person.teamId)?.name ?? langText('sessionGroups.team.none');

const adder = useAddPeople({
    group: () => props.group,
    store: props.store,
    keyOf: (team) => props.keyOf(team),
    maxSkill: () => 3,
    takenMs: TAKEN_MS,
});
const { suggestions, suggest, add, addLines } = adder;
const line = useTemplateRef<InstanceType<typeof AppPersonAdd>>('line');
</script>

<template>
    <div class="app-group-people">
        <AppPersonAdd
            ref="line"
            :teams="choices"
            :colours="teams"
            :suggestions="suggestions"
            :vests="vests"
            :max-skill="3"
            @add="(draft) => add(draft, line)"
            @lines="(names, team) => addLines(names, team)"
            @query="suggest"
        >
            <template #hint><NickHint /></template>
        </AppPersonAdd>
        <SameNameLine :adding="adder" :persons="group.persons" :at="null" :open="null" @answered="line?.focus()" />
        <p class="app-tablet__note">{{ langText('tablet.people.hint') }}</p>
        <h3 class="app-tablet__count">
            {{ langTextPlural('sessionGroups.people.one', 'sessionGroups.people.plural', persons.length, { count: persons.length }) }}
        </h3>
        <ul v-if="persons.length" class="app-tablet__people">
            <AppPersonRow
                v-for="person in persons"
                :key="person.id"
                customer
                no-drag
                :note="teamName(person)"
                :person="person"
                :stars="shownStars(person.stars, 3)"
                :vests="vests"
                :max-skill="3"
                @edit="acts.edit(person)"
                @wish="(vest) => acts.wish(person, vest)"
                @stars="(stars) => acts.stars(person, stars)"
                @pause="acts.pause(person)"
            />
        </ul>
        <p v-else class="app-tablet__note">{{ langText('sessionGroups.team.noPeople') }}</p>
    </div>
</template>
