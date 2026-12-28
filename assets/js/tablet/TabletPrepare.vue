<script setup lang="ts">
import { langText } from '@/copy';
import { AppColorButton, AppGameCard, type QueuedGame, type SessionGroup, type TeamDef } from '@/design-system';
import '@/new-game/groups-v2/GamesPart.css';
import PrepareGame from '@/new-game/groups-v2/PrepareGame.vue';
import { pill, sideName } from '@/new-game/groups-v2/sides';
import type { GroupStore } from '@/new-game/groups-v2/useGroupStore';
import { computed } from 'vue';

/** "Připravit hru": what plays now, the three ways to the next game, and the line it goes into. Only the operator loads. */
const props = defineProps<{
    group: SessionGroup;
    store: GroupStore;
    teams: TeamDef[];
    vests: readonly number[];
}>();

const persons = computed(() => new Map(props.group.persons.map((person) => [person.id, person])));
const current = computed(() => props.group.gamesPlayed.filter((game) => game.state !== 'finished'));
const queue = computed(() => [...props.group.queue].sort((a, b) => a.sort - b.sort));

const title = (game: QueuedGame) =>
    game.solo ? langText('sessionGroups.play.solo') : game.sides.map((side) => sideName(props.group, props.teams, side, false)).join(' × ');
const players = (game: QueuedGame) =>
    game.sides.flatMap((side) =>
        side.people.flatMap((id) => {
            const person = persons.value.get(id);
            return person ? [pill(props.teams, person.displayName, game.solo ? null : side.color)] : [];
        }),
    );
const kind = (game: QueuedGame, index: number) =>
    [
        index === 0 ? langText('sessionGroups.play.next') : langText('sessionGroups.play.later', { place: String(index + 1) }),
        game.addedBy === 'tablet' && langText('sessionGroups.play.fromTablet'),
    ]
        .filter(Boolean)
        .join(' · ');
const remove = (game: QueuedGame) => void props.store.write(props.group.id, (api) => api.unqueue(props.group.id, game.id));
</script>

<template>
    <div class="app-group-games">
        <p class="app-tablet__note">{{ langText('tablet.prepare.hint') }}</p>
        <AppGameCard
            v-for="game in current"
            :key="game.code"
            :kind="game.state === 'playing' ? langText('sessionGroups.playing') : langText('sessionGroups.play.loaded')"
            :icon="game.state === 'playing' ? 'circle-play' : 'upload'"
            tone="loaded"
            :title="langText('sessionGroups.play.number', { number: String(game.number) })"
            :players="game.players.map((player) => pill(teams, player.name, game.solo ? null : player.color))"
        />
        <PrepareGame :group="group" :store="store" :teams="teams" :vests="vests" />
        <section class="app-group-games__section" aria-labelledby="app-tablet-queue">
            <h3 id="app-tablet-queue">{{ langText('sessionGroups.play.queued') }}</h3>
            <ol v-if="queue.length" class="app-group-games__list">
                <li v-for="(game, index) in queue" :key="game.id">
                    <AppGameCard :kind="kind(game, index)" icon="clipboard-list" :title="title(game)" :players="players(game)">
                        <template v-if="game.addedBy === 'tablet'" #actions="{ titleId }">
                            <AppColorButton
                                color="danger"
                                icon="trash"
                                :label="langText('sessionGroups.play.remove')"
                                :aria-describedby="titleId"
                                @click="remove(game)"
                            />
                        </template>
                    </AppGameCard>
                </li>
            </ol>
            <p v-else class="app-group-games__empty">{{ langText('sessionGroups.play.noQueue') }}</p>
        </section>
    </div>
</template>
