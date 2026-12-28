<script setup lang="ts">
import { langText } from '@/copy';
import {
    activeTeams,
    AppCheckbox,
    AppColorButton,
    AppGameCard,
    AppRadioChips,
    AppTabs,
    AppTeamPicker,
    AppTeamSelect,
    AppTextField,
    type Person,
    type SessionGroup,
    type TeamDef,
    type TeamKey,
} from '@/design-system';
import { computed, reactive, ref, shallowReactive } from 'vue';
import type { GroupsApi } from './api';
import './PrepareGame.css';
import { pill, sideName, teamSides } from './sides';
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
async function write(task: (api: GroupsApi) => Promise<unknown>) {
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
/** Those whose turn it is first, then who has played least. */
const waiting = computed(() =>
    props.group.persons
        .filter((person) => !person.paused)
        .sort(
            (a, b) => Number(b.onTurn) - Number(a.onTurn) || a.played + a.queued - b.played - b.queued || a.displayName.localeCompare(b.displayName),
        ),
);
const meta = (person: Person) =>
    [
        person.onTurn && langText('sessionGroups.play.onTurn'),
        person.playing && langText('sessionGroups.person.playing'),
        langText('sessionGroups.play.count', { count: String(person.played + person.queued) }),
    ]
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
async function queuePeople() {
    if (!manual.value || !(await queueSides('people', manual.value, solo.value))) return;
    colours.clear();
    ticked.clear();
}

/* By turns. */
const rotation = reactive({ size: '', games: '1', fair: 'random' as 'random' | 'fair', solo: false });
const size = computed(() => Number(rotation.size) || Math.min(props.vests.length || 1, waiting.value.length, 10));
const generate = () =>
    write((api) =>
        api.generate(props.group.id, {
            size: size.value,
            games: Number(rotation.games) || 1,
            solo: rotation.solo,
            fair: rotation.fair === 'fair',
        }),
    );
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
                            >{{ langText('sessionGroups.person.toVest') }}</AppColorButton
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
                <AppColorButton class="app-prepare-game__queue" type="submit" icon="plus" :disabled="!manual || writing">{{
                    langText('sessionGroups.play.queue')
                }}</AppColorButton>
            </form>
            <form v-else class="app-prepare-game__panel" @submit.prevent="generate">
                <p class="app-prepare-game__note">
                    {{ langText('sessionGroups.play.rotationHint') }}
                    <template v-if="group.rotation.round">{{
                        langText('sessionGroups.play.round', { round: String(group.rotation.round) })
                    }}</template>
                </p>
                <div class="app-prepare-game__numbers">
                    <AppTextField
                        :model-value="rotation.size"
                        :placeholder="String(size)"
                        type="number"
                        min="1"
                        :label="langText('sessionGroups.play.size')"
                        @update:model-value="rotation.size = $event"
                    />
                    <AppTextField v-model="rotation.games" type="number" min="1" max="20" :label="langText('sessionGroups.play.howMany')" />
                </div>
                <AppCheckbox v-model="rotation.solo" :label="langText('sessionGroups.play.soloGame')" />
                <AppRadioChips
                    v-if="!rotation.solo"
                    v-model="rotation.fair"
                    :label="langText('sessionGroups.play.sides')"
                    :options="[
                        { value: 'random', label: langText('sessionGroups.divide.random') },
                        { value: 'fair', label: langText('sessionGroups.divide.fair') },
                    ]"
                />
                <AppColorButton type="submit" color="purple" icon="shuffle" :disabled="waiting.length < 2 || writing">{{
                    langText('sessionGroups.play.generate')
                }}</AppColorButton>
            </form>
        </AppTabs>
    </section>
</template>
