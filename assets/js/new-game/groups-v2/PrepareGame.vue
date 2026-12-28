<script setup lang="ts">
import { langText, langTextPlural } from '@/copy';
import {
    activeTeams,
    AppCheckbox,
    AppColorButton,
    AppGameCard,
    AppTabs,
    AppTeamPicker,
    AppTeamSelect,
    type Person,
    type SessionGroup,
    type TeamDef,
    type TeamKey,
} from '@/design-system';
import { computed, reactive, ref, shallowReactive } from 'vue';
import type { GroupsApi } from './api';
import './PrepareGame.css';
import RotationPart, { type RotationSettings } from './RotationPart.vue';
import { pill, sideName, teamSides } from './sides';
import { personTurns } from './turns';
import type { GroupStore } from './useGroupStore';
import type { VestPeople } from './useVestPeople';

/** Preparing the next game: from teams (with LAC's suggestion), from people picked by hand, or by turns ("Střídání"). */
const props = defineProps<{
    group: SessionGroup;
    store: GroupStore;
    /** Without it (the tablet) a game only goes into the line: nothing is put on a vest. */
    people?: VestPeople;
    teams: TeamDef[];
    vests: readonly number[];
}>();
const emit = defineEmits<{ loaded: [] }>();

/** A second click while the first write runs would put the games into the line twice: LAC does not tell them apart. */
const writing = ref(false);
async function write<T>(task: (api: GroupsApi) => Promise<T>) {
    if (writing.value) return undefined;
    writing.value = true;
    const answer = await props.store.write(props.group.id, task);
    writing.value = false;
    return answer;
}

type Way = 'teams' | 'people' | 'rotation';
const way = ref<Way>('teams');
const persons = computed(() => new Map(props.group.persons.map((person) => [person.id, person])));
const playing = computed(() => activeTeams(props.group).filter((team) => team.people.length > 0));

/* From teams. */
const suggestion = computed(() => {
    const found = props.group.suggestion;
    if (!found) return null;
    const [first, second] = found.teamIds.map((id) => playing.value.find((team) => team.id === id));
    if (!first || !second) return null;
    const sides = teamSides(first, second, props.teams);
    const { waitingMinutes, met } = found.reason;
    return {
        sides,
        title: sides.map((side) => sideName(props.group, props.teams, side, false)).join(' × '),
        reason: [
            langText('sessionGroups.play.waiting', { first: String(waitingMinutes[0]), second: String(waitingMinutes[1]) }),
            met ? langText('sessionGroups.play.met', { count: String(met) }) : langText('sessionGroups.play.notMet'),
        ].join(' · '),
        players: sides.flatMap((side) =>
            side.people.flatMap((id) => {
                const person = persons.value.get(id);
                return person && !person.paused ? [pill(props.teams, person.displayName, side.color)] : [];
            }),
        ),
    };
});
/** Those on a pause stay out of a game put together here. */
const present = (ids: readonly number[]) => ids.filter((id) => !persons.value.get(id)?.paused);
const queueSides = (origin: Way, sides: { color: TeamKey; teamId: number | null; people: number[] }[], solo = false) =>
    write((api) => api.queue(props.group.id, { origin, solo, sides: sides.map((side) => ({ ...side, people: present(side.people) })) }));
/** The suggested teams straight onto the vests; the form says who was left out. */
function toVests(people: VestPeople, sides: { color: TeamKey; teamId: number | null; people: number[] }[]) {
    people.loadGame(props.group, { solo: false, sides });
    emit('loaded');
}

const chosen = reactive<{ first: number | string | null; second: number | string | null }>({ first: null, second: null });
const options = computed(() =>
    playing.value.map((team) => ({ id: team.id, name: team.name, color: props.teams.find((item) => item.key === team.color)?.color ?? '' })),
);
const picked = computed(() => {
    const first = playing.value.find((team) => team.id === chosen.first);
    const second = playing.value.find((team) => team.id === chosen.second);
    return first && second && first !== second ? teamSides(first, second, props.teams) : null;
});
async function queueTeams() {
    if (!picked.value) return;
    if (await queueSides('teams', picked.value)) Object.assign(chosen, { first: null, second: null });
}

/* From people: a colour beside each name; in a solo game a tick. */
const solo = ref(false);
/** By person id. */
const colours = shallowReactive(new Map<number, TeamKey | null>());
const ticked = shallowReactive(new Set<number>());
/** By person id: the games not played yet, those in the line and the one on the vests, as "Střídání" counts them. */
const prepared = computed(() => new Map(personTurns(props.group).map((turn) => [turn.person.id, turn.prepared])));
const games = (person: Person) => person.played + prepared.value.get(person.id)!;
/** Those whose turn it is first, then who has had the fewest games. */
const waiting = computed(() =>
    props.group.persons
        .filter((person) => !person.paused)
        .sort((a, b) => Number(b.onTurn) - Number(a.onTurn) || games(a) - games(b) || a.displayName.localeCompare(b.displayName)),
);
function count(person: Person): string {
    const played = langText('sessionGroups.play.count', { count: String(person.played) });
    const coming = prepared.value.get(person.id)!;
    if (!coming) return played;
    return `${played} ${langTextPlural('sessionGroups.play.prepared.one', 'sessionGroups.play.prepared.plural', coming, { count: coming })}`;
}
const meta = (person: Person) =>
    [person.onTurn && langText('sessionGroups.play.onTurn'), person.playing && langText('sessionGroups.person.playing'), count(person)]
        .filter(Boolean)
        .join(' · ');
const manual = computed(() => {
    if (solo.value) {
        const people = waiting.value.filter((person) => ticked.has(person.id)).map((person) => person.id);
        return people.length > 1 ? [{ color: props.teams[0]!.key, teamId: null, people }] : null;
    }
    const sides = props.teams.flatMap((team) => {
        const people = waiting.value.filter((person) => colours.get(person.id) === team.key).map((person) => person.id);
        return people.length ? [{ color: team.key, teamId: null, people }] : [];
    });
    return sides.length > 1 ? sides : null;
});
function clearPicks() {
    colours.clear();
    ticked.clear();
}
async function queuePeople() {
    if (manual.value && (await queueSides('people', manual.value, solo.value))) clearPicks();
}
/** The people picked here straight onto the vests, as the next game: nothing goes into the line. */
function loadPeople(people: VestPeople) {
    if (!manual.value) return;
    people.loadGame(props.group, { solo: solo.value, sides: manual.value });
    clearPicks();
    emit('loaded');
}

/* By turns: what was typed stays while the other ways are looked at. */
const rotation = ref<RotationSettings>({ size: '', games: '1', fair: 'random', solo: false });
</script>

<template>
    <section class="app-prepare-game" :aria-label="langText('sessionGroups.play.prepare')">
        <h3>{{ langText('sessionGroups.play.prepare') }}</h3>
        <AppTabs
            v-model="way"
            :label="langText('sessionGroups.play.from')"
            :tabs="[
                { id: 'teams', label: langText('sessionGroups.play.fromTeams') },
                { id: 'people', label: langText('sessionGroups.play.fromPeople') },
                { id: 'rotation', label: langText('sessionGroups.play.rotation') },
            ]"
        >
            <div v-if="way === 'teams'" class="app-prepare-game__panel">
                <AppGameCard
                    v-if="suggestion"
                    :kind="`${langText('sessionGroups.play.suggestion')} · ${suggestion.reason}`"
                    icon="shuffle"
                    :title="suggestion.title"
                    :players="suggestion.players"
                >
                    <template #actions="{ titleId }">
                        <AppColorButton
                            size="s"
                            icon="plus"
                            :aria-describedby="titleId"
                            :disabled="writing"
                            @click="queueSides('teams', suggestion!.sides)"
                            >{{ langText('sessionGroups.play.queue') }}</AppColorButton
                        >
                        <AppColorButton
                            v-if="people"
                            size="s"
                            color="warning"
                            icon="circle-chevron-up"
                            :aria-describedby="titleId"
                            @click="toVests(people, suggestion!.sides)"
                            >{{ langText('sessionGroups.play.load') }}</AppColorButton
                        >
                    </template>
                </AppGameCard>
                <form v-if="playing.length > 1" class="app-prepare-game__teams" @submit.prevent="queueTeams">
                    <div class="app-prepare-game__team">
                        <span aria-hidden="true">{{ langText('sessionGroups.play.firstTeam') }}</span>
                        <AppTeamSelect v-model="chosen.first" existing :teams="options" :label="langText('sessionGroups.play.firstTeam')" />
                    </div>
                    <div class="app-prepare-game__team">
                        <span aria-hidden="true">{{ langText('sessionGroups.play.secondTeam') }}</span>
                        <AppTeamSelect v-model="chosen.second" existing :teams="options" :label="langText('sessionGroups.play.secondTeam')" />
                    </div>
                    <AppColorButton type="submit" icon="plus" :disabled="!picked || writing">{{
                        langText('sessionGroups.play.queue')
                    }}</AppColorButton>
                </form>
                <p v-else class="app-prepare-game__note">{{ langText('sessionGroups.play.needTeams') }}</p>
            </div>
            <form v-else-if="way === 'people'" class="app-prepare-game__panel" @submit.prevent="queuePeople">
                <AppCheckbox v-model="solo" :label="langText('sessionGroups.play.soloGame')" />
                <ul class="app-prepare-game__people">
                    <li v-for="person in waiting" :key="person.id" :data-turn="person.onTurn || undefined">
                        <AppCheckbox
                            v-if="solo"
                            :model-value="ticked.has(person.id)"
                            @update:model-value="$event ? ticked.add(person.id) : ticked.delete(person.id)"
                        >
                            <template #label
                                >{{ person.displayName }} <small>{{ meta(person) }}</small></template
                            >
                        </AppCheckbox>
                        <template v-else>
                            <span class="app-prepare-game__name"
                                >{{ person.displayName }} <small>{{ meta(person) }}</small></span
                            >
                            <AppTeamPicker
                                :teams="teams"
                                :model-value="colours.get(person.id) ?? null"
                                :label="langText('sessionGroups.play.sideOf', { name: person.displayName })"
                                @update:model-value="colours.set(person.id, $event)"
                            />
                        </template>
                    </li>
                </ul>
                <div class="app-prepare-game__queue">
                    <AppColorButton type="submit" icon="plus" :disabled="!manual || writing">{{
                        langText('sessionGroups.play.queue')
                    }}</AppColorButton>
                    <AppColorButton
                        v-if="people"
                        color="warning"
                        icon="circle-chevron-up"
                        :disabled="!manual || writing"
                        @click="loadPeople(people)"
                        >{{ langText('sessionGroups.play.loadNow') }}</AppColorButton
                    >
                </div>
            </form>
            <RotationPart
                v-else
                v-model:settings="rotation"
                :group="group"
                :people="people"
                :teams="teams"
                :vests="vests"
                :busy="writing"
                :write="write"
                @loaded="emit('loaded')"
            />
        </AppTabs>
    </section>
</template>
