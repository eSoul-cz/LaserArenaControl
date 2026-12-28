<script setup lang="ts">
import { langText, langTextPlural } from '@/copy';
import {
    AppBadge,
    AppCheckbox,
    AppColorButton,
    AppGameCard,
    AppPlayerPills,
    AppRadioChips,
    AppTextField,
    type Person,
    type SessionGroup,
    type TeamDef,
} from '@/design-system';
import { computed, useId } from 'vue';
import type { GroupsApi } from './api';
import './RotationPart.css';
import { pill } from './sides';
import { longestWaiting, personTurns, teamTurns, type Meeting } from './turns';
import type { VestPeople } from './useVestPeople';

export interface RotationSettings {
    /** Empty: as many as there are vests and people. */
    size: string;
    games: string;
    fair: 'random' | 'fair';
    solo: boolean;
}

/**
 * "Střídání": the next games by turns, the game that is next, and who has played how much, waits and played with whom.
 */
const props = defineProps<{
    group: SessionGroup;
    /** Puts the next game on the vests; without it (a customer's tablet) there is no such button. */
    people?: VestPeople;
    teams: TeamDef[];
    vests: readonly number[];
    /** A write runs: nothing else is prepared meanwhile. */
    busy: boolean;
    /** Answers the group after the write; undefined when it was refused or another one runs. */
    write: (task: (api: GroupsApi) => Promise<SessionGroup>) => Promise<SessionGroup | undefined>;
}>();
const settings = defineModel<RotationSettings>('settings', { required: true });
const emit = defineEmits<{ loaded: [] }>();
const id = useId();

const turns = computed(() => personTurns(props.group));
const teamRows = computed(() => teamTurns(props.group));
const present = computed(() => turns.value.filter((turn) => !turn.person.paused));
const size = computed(() => Number(settings.value.size) || Math.min(props.vests.length || 1, present.value.length, 10));
/** The next game: the first of those waiting. One person is no game. */
const next = computed(() => (present.value.length < 2 ? [] : present.value.slice(0, Math.max(2, size.value))));

const request = () => ({ solo: settings.value.solo, fair: settings.value.fair === 'fair' });
const generate = () =>
    void props.write((api) => api.generate(props.group.id, { size: size.value, games: Number(settings.value.games) || 1, ...request() }));

/**
 * The suggested people into the line, LAC making the sides; with `load` also onto the vests as that game, unless the
 * form has changed while LAC was at it: what came meanwhile stays.
 */
async function prepare(load: boolean) {
    const chosen = next.value.map((turn) => turn.person.id);
    const before = new Set(props.group.queue.map((game) => game.id));
    const untouched = load ? props.people?.formNow() : undefined;
    const answer = await props.write((api) => api.generate(props.group.id, { size: chosen.length, games: 1, ...request(), people: chosen }));
    if (!answer || !untouched?.()) return;
    // A tablet or a phone may have added a game of its own meanwhile: ours is the new one with these people
    const game = answer.queue.find(
        (item) =>
            !before.has(item.id) &&
            item.origin === 'rotation' &&
            item.sides.flatMap((side) => side.people).every((person) => chosen.includes(person)),
    );
    if (!game) return;
    props.people!.loadGame(answer, { solo: game.solo, sides: game.sides, queueItem: game.id, added: true });
    emit('loaded');
}

/** Not played the newest round yet: a prepared game does not count until it is played. */
const waits = (person: Person) => person.round === null || person.round < props.group.rotation.round;
const state = computed(() => {
    const here = present.value.length;
    const waiting = present.value.filter((turn) => waits(turn.person)).length;
    const round = String(props.group.rotation.round);
    if (!here) return langText('sessionGroups.turns.allPaused');
    if (!props.group.rotation.round) return langText('sessionGroups.turns.firstRound');
    if (waiting) return langText('sessionGroups.turns.waiting', { round, waiting: String(waiting), here: String(here) });
    return langText('sessionGroups.turns.done', { round });
});

/** The time of a start, with the day when it was not today. */
function when(start: string): string {
    const date = new Date(start);
    const locale = document.documentElement.lang || 'cs';
    const time = date.toLocaleTimeString(locale, { hour: '2-digit', minute: '2-digit' });
    return date.toDateString() === new Date().toDateString()
        ? time
        : `${date.toLocaleDateString(locale, { day: 'numeric', month: 'numeric' })} ${time}`;
}

/** Names given at most; a big group before its first game would otherwise be listed whole. */
const NAMED = 3;
const longest = computed(() => {
    const { people, since } = longestWaiting(turns.value);
    if (!people.length) return '';
    let names = people
        .slice(0, NAMED)
        .map((person) => person.displayName)
        .join(', ');
    if (people.length > NAMED) names = langText('sessionGroups.turns.andMore', { names, count: String(people.length - NAMED) });
    return since === null
        ? langText('sessionGroups.turns.longestNever', { names })
        : langText('sessionGroups.turns.longestSince', { names, time: when(since) });
});

const list = (met: Meeting[]) => met.map((item) => langText('sessionGroups.turns.met', { name: item.name, games: String(item.games) })).join(', ');
</script>

<template>
    <div class="app-rotation">
        <form class="app-rotation__form" @submit.prevent="generate">
            <p class="app-rotation__note">{{ langText('sessionGroups.play.rotationHint') }}</p>
            <div class="app-rotation__numbers">
                <AppTextField
                    :model-value="settings.size"
                    :placeholder="String(size)"
                    type="number"
                    min="1"
                    :label="langText('sessionGroups.play.size')"
                    @update:model-value="settings.size = $event"
                />
                <AppTextField v-model="settings.games" type="number" min="1" max="20" :label="langText('sessionGroups.play.howMany')" />
            </div>
            <AppCheckbox v-model="settings.solo" :label="langText('sessionGroups.play.soloGame')" />
            <AppRadioChips
                v-if="!settings.solo"
                v-model="settings.fair"
                :label="langText('sessionGroups.play.sides')"
                :options="[
                    { value: 'random', label: langText('sessionGroups.divide.random') },
                    { value: 'fair', label: langText('sessionGroups.divide.fair') },
                ]"
            />
            <AppColorButton type="submit" color="purple" icon="shuffle" :disabled="present.length < 2 || busy">{{
                langText('sessionGroups.play.generate')
            }}</AppColorButton>
        </form>

        <p class="app-rotation__state" role="status">{{ state }}</p>

        <AppGameCard
            v-if="next.length"
            :kind="langText('sessionGroups.turns.suggestion')"
            icon="shuffle"
            :title="langText('sessionGroups.turns.next')"
            :players="next.map((turn) => pill(teams, turn.person.displayName, null))"
        >
            <template #actions="{ titleId }">
                <AppColorButton size="s" icon="plus" :aria-describedby="titleId" :disabled="busy" @click="prepare(false)">{{
                    langText('sessionGroups.play.queue')
                }}</AppColorButton>
                <AppColorButton
                    v-if="people"
                    size="s"
                    color="warning"
                    icon="circle-chevron-up"
                    :aria-describedby="titleId"
                    :disabled="busy"
                    @click="prepare(true)"
                    >{{ langText('sessionGroups.play.load') }}</AppColorButton
                >
            </template>
        </AppGameCard>

        <p v-if="longest" class="app-rotation__note">{{ longest }}</p>

        <div v-if="teamRows.length" class="app-rotation__scroll" role="region" tabindex="0" :aria-labelledby="`${id}-teams`">
            <table>
                <caption :id="`${id}-teams`">
                    {{
                        langText('sessionGroups.turns.teams')
                    }}
                </caption>
                <thead>
                    <tr>
                        <th scope="col">{{ langText('sessionGroups.turns.team') }}</th>
                        <th scope="col" class="app-rotation__number">{{ langText('sessionGroups.turns.played') }}</th>
                        <th scope="col" class="app-rotation__number">{{ langText('sessionGroups.turns.prepared') }}</th>
                        <th scope="col" class="app-rotation__number app-rotation__detail">{{ langText('sessionGroups.turns.last') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in teamRows" :key="row.team.id" :data-paused="row.team.paused || undefined">
                        <th scope="row">
                            <details v-if="row.against.length">
                                <summary><AppPlayerPills :players="[pill(teams, row.team.name, row.team.color)]" /></summary>
                                <p>{{ langText('sessionGroups.turns.against', { list: list(row.against) }) }}</p>
                            </details>
                            <AppPlayerPills v-else :players="[pill(teams, row.team.name, row.team.color)]" />
                        </th>
                        <td class="app-rotation__number">{{ row.played }}</td>
                        <td class="app-rotation__number">{{ row.prepared }}</td>
                        <td class="app-rotation__number app-rotation__detail">{{ row.team.last === null ? '–' : when(row.team.last) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="turns.length" class="app-rotation__scroll" role="region" tabindex="0" :aria-labelledby="`${id}-people`">
            <table>
                <caption :id="`${id}-people`">
                    {{
                        langText('sessionGroups.turns.people')
                    }}
                </caption>
                <thead>
                    <tr>
                        <th scope="col">{{ langText('sessionGroups.turns.name') }}</th>
                        <th scope="col" class="app-rotation__number">{{ langText('sessionGroups.turns.played') }}</th>
                        <th scope="col" class="app-rotation__number">{{ langText('sessionGroups.turns.prepared') }}</th>
                        <th scope="col" class="app-rotation__number app-rotation__detail">{{ langText('sessionGroups.turns.last') }}</th>
                        <th scope="col" class="app-rotation__number app-rotation__detail">{{ langText('sessionGroups.turns.round') }}</th>
                        <th scope="col">{{ langText('sessionGroups.turns.state') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="turn in turns" :key="turn.person.id" :data-paused="turn.person.paused || undefined">
                        <th scope="row">
                            <details v-if="turn.with.length || turn.against.length">
                                <summary>{{ turn.person.displayName }}</summary>
                                <p v-if="turn.with.length">{{ langText('sessionGroups.turns.with', { list: list(turn.with) }) }}</p>
                                <p v-if="turn.against.length">{{ langText('sessionGroups.turns.against', { list: list(turn.against) }) }}</p>
                            </details>
                            <template v-else>{{ turn.person.displayName }}</template>
                        </th>
                        <td class="app-rotation__number">{{ turn.played }}</td>
                        <td class="app-rotation__number">{{ turn.prepared }}</td>
                        <td class="app-rotation__number app-rotation__detail">{{ turn.person.last === null ? '–' : when(turn.person.last) }}</td>
                        <td class="app-rotation__number app-rotation__detail">{{ turn.person.round ?? '–' }}</td>
                        <td>
                            <AppBadge v-if="turn.person.paused" tone="check">{{ langText('sessionGroups.turns.paused') }}</AppBadge>
                            <AppBadge v-else-if="turn.person.playing" tone="playable">{{ langText('sessionGroups.person.playing') }}</AppBadge>
                            <AppBadge v-else-if="turn.prepared" tone="out">{{
                                langTextPlural('sessionGroups.turns.coming.one', 'sessionGroups.turns.coming.plural', turn.prepared, {
                                    count: turn.prepared,
                                })
                            }}</AppBadge>
                            <AppBadge v-else-if="waits(turn.person)">{{ langText('sessionGroups.turns.onTurn') }}</AppBadge>
                            <span v-else class="app-rotation__muted">{{ langText('sessionGroups.turns.had') }}</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
