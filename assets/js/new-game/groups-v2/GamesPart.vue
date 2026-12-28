<script setup lang="ts">
import { langText } from '@/copy';
import {
    AppColorButton,
    AppGameCard,
    AppModal,
    AppTextField,
    nameKey,
    type GamePlayer,
    type QueuedGame,
    type SessionGame,
    type SessionGroup,
    type TeamDef,
} from '@/design-system';
import { computed, shallowRef } from 'vue';
import type { GroupsApi } from './api';
import './GamesPart.css';
import PlayedGame from './PlayedGame.vue';
import PrepareGame from './PrepareGame.vue';
import RankingSection from './RankingSection.vue';
import { pill, sideName } from './sides';
import type { GroupStore } from './useGroupStore';
import type { VestPeople } from './useVestPeople';

/** "Hry": the ranking, what is on the console, preparing the next one, the line of prepared games and the played ones. */
const props = defineProps<{
    group: SessionGroup;
    store: GroupStore;
    people: VestPeople;
    teams: TeamDef[];
    vests: readonly number[];
}>();
const emit = defineEmits<{ loaded: [] }>();

const write = (task: (api: GroupsApi) => Promise<unknown>) => void props.store.write(props.group.id, task);
const persons = computed(() => new Map(props.group.persons.map((person) => [person.id, person])));
const current = computed(() => props.group.gamesPlayed.filter((game) => game.state !== 'finished'));
const played = computed(() => props.group.gamesPlayed.filter((game) => game.state === 'finished').sort((a, b) => b.number - a.number));
const queue = computed(() => [...props.group.queue].sort((a, b) => a.sort - b.sort));

const gamePills = (game: SessionGame) => game.players.map((player) => pill(props.teams, player.name, player.color));
const title = (game: QueuedGame) =>
    game.solo ? langText('sessionGroups.play.solo') : game.sides.map((side) => sideName(props.group, props.teams, side, game.solo)).join(' × ');

function kind(game: QueuedGame, index: number): string {
    const origin = {
        teams: langText('sessionGroups.play.fromTeams'),
        people: langText('sessionGroups.play.fromPeople'),
        rotation: langText('sessionGroups.play.rotation'),
    }[game.origin];
    const paused = game.sides.flatMap((side) => side.people.flatMap((id) => (persons.value.get(id)?.paused ? persons.value.get(id)! : [])));
    return [
        index === 0 ? langText('sessionGroups.play.next') : langText('sessionGroups.play.later', { place: String(index + 1) }),
        origin,
        game.addedBy === 'tablet' && langText('sessionGroups.play.fromTablet'),
        game.addedBy === 'phone' && langText('sessionGroups.play.fromPhone'),
        paused.length && langText('sessionGroups.play.paused', { names: paused.map((person) => person.displayName).join(', ') }),
    ]
        .filter(Boolean)
        .join(' · ');
}

const queuePills = (game: QueuedGame) =>
    game.sides.flatMap((side) =>
        side.people.flatMap((id) => {
            const person = persons.value.get(id);
            return person ? [pill(props.teams, person.displayName, game.solo ? null : side.color)] : [];
        }),
    );

function load(game: QueuedGame) {
    props.people.loadGame(props.group, { solo: game.solo, sides: game.sides, queueItem: game.id });
    emit('loaded');
}

/** In the line as it is when this click's turn comes: a second click right after the first moves the game on. */
function move(id: number, step: 1 | -1) {
    write(async (api) => {
        const line = (props.store.get(props.group.id) ?? props.group).queue;
        const order = [...line].sort((a, b) => a.sort - b.sort).map((game) => game.id);
        const at = order.indexOf(id);
        const to = at + step;
        if (at < 0 || to < 0 || to >= order.length) return undefined;
        [order[at], order[to]] = [order[to]!, id];
        return api.reorder(props.group.id, order);
    });
}

/* "Byl to někdo jiný": whose a result is. */
const who = shallowRef<{ game: SessionGame; player: GamePlayer } | null>(null);
const search = shallowRef('');
const candidates = computed(() => {
    const key = nameKey(search.value);
    // One person is on one vest of a game (LAC refuses the second); two of them change places with "swap"
    const inGame = new Set(who.value?.game.players.map((player) => player.personId));
    return props.group.persons
        .filter((person) => !inGame.has(person.id) && (!key || nameKey(person.displayName).includes(key)))
        .sort((a, b) => a.displayName.localeCompare(b.displayName));
});
function ask(game: SessionGame, player: GamePlayer) {
    search.value = '';
    who.value = { game, player };
}
function give(personId: number | null) {
    const { game, player } = who.value!;
    who.value = null;
    write((api) => api.setPersons(props.group.id, game.code, [{ vest: player.vest, personId }]));
}
const swap = (game: SessionGame, first: GamePlayer, second: GamePlayer) =>
    write((api) =>
        api.setPersons(props.group.id, game.code, [
            { vest: first.vest, personId: second.personId },
            { vest: second.vest, personId: first.personId },
        ]),
    );
</script>

<template>
    <div class="app-group-games">
        <RankingSection :group="group" :store="store" :people="people" :teams="teams" />

        <AppGameCard
            v-for="game in current"
            :key="game.code"
            :kind="game.state === 'playing' ? langText('sessionGroups.playing') : langText('sessionGroups.play.loaded')"
            :icon="game.state === 'playing' ? 'circle-play' : 'upload'"
            tone="loaded"
            :title="langText('sessionGroups.play.number', { number: String(game.number) })"
            :players="gamePills(game)"
        />

        <PrepareGame :group="group" :store="store" :people="people" :teams="teams" :vests="vests" @loaded="emit('loaded')" />

        <section class="app-group-games__section" aria-labelledby="app-group-games-queue">
            <h3 id="app-group-games-queue">{{ langText('sessionGroups.play.queued') }}</h3>
            <ol v-if="queue.length" class="app-group-games__list">
                <li v-for="(game, index) in queue" :key="game.id">
                    <AppGameCard :kind="kind(game, index)" icon="clipboard-list" :title="title(game)" :players="queuePills(game)">
                        <template #actions="{ titleId }">
                            <AppColorButton
                                color="success"
                                icon="upload"
                                :label="langText('sessionGroups.play.load')"
                                :aria-describedby="titleId"
                                @click="load(game)"
                            />
                            <AppColorButton
                                color="secondary"
                                icon="arrow-up"
                                :label="langText('sessionGroups.play.up')"
                                :aria-describedby="titleId"
                                :disabled="index === 0"
                                @click="move(game.id, -1)"
                            />
                            <AppColorButton
                                color="secondary"
                                icon="arrow-down"
                                :label="langText('sessionGroups.play.down')"
                                :aria-describedby="titleId"
                                :disabled="index === queue.length - 1"
                                @click="move(game.id, 1)"
                            />
                            <AppColorButton
                                color="danger"
                                icon="trash"
                                :label="langText('sessionGroups.play.remove')"
                                :aria-describedby="titleId"
                                @click="write((api) => api.unqueue(group.id, game.id))"
                            />
                        </template>
                    </AppGameCard>
                </li>
            </ol>
            <p v-else class="app-group-games__empty">{{ langText('sessionGroups.play.noQueue') }}</p>
        </section>

        <section class="app-group-games__section" aria-labelledby="app-group-games-played">
            <h3 id="app-group-games-played">{{ langText('sessionGroups.play.played') }}</h3>
            <ul v-if="played.length" class="app-group-games__list">
                <PlayedGame
                    v-for="game in played"
                    :key="game.code"
                    :game="game"
                    :teams="teams"
                    @who="(player) => ask(game, player)"
                    @swap="(first, second) => swap(game, first, second)"
                />
            </ul>
            <p v-else class="app-group-games__empty">{{ langText('sessionGroups.play.noPlayed') }}</p>
        </section>

        <Teleport to="body">
            <AppModal
                :open="who !== null"
                :title="who ? langText('sessionGroups.play.whoTitle', { number: String(who.game.number), name: who.player.name }) : ''"
                @update:open="!$event && (who = null)"
            >
                <AppTextField v-model="search" type="search" :label="langText('sessionGroups.play.search')" autocomplete="off" autofocus />
                <ul class="app-group-games__people">
                    <li v-for="person in candidates" :key="person.id">
                        <AppColorButton outline color="secondary" @click="give(person.id)">{{ person.displayName }}</AppColorButton>
                    </li>
                </ul>
                <template #footer>
                    <AppColorButton v-if="who?.player.personId" outline color="danger" @click="give(null)">{{
                        langText('sessionGroups.play.nobody')
                    }}</AppColorButton>
                    <AppColorButton color="secondary" @click="who = null">{{ langText('sessionGroups.cancel') }}</AppColorButton>
                </template>
            </AppModal>
        </Teleport>
    </div>
</template>
