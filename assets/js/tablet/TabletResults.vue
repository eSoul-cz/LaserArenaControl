<script setup lang="ts">
import { useNotifications } from '@/composables/useNotifications';
import { langText } from '@/copy';
import { AppColorButton, AppGameCard, type SessionGame, type SessionGroup, type TeamDef } from '@/design-system';
import '@/new-game/groups-v2/GamesPart.css';
import { pill } from '@/new-game/groups-v2/sides';
import { computed, shallowRef } from 'vue';
import type { TabletApi } from './api';

/** "Výsledky": the played games with their players' pills; one opens LaserLiga's page of it in a frame, with its QR code. */
const props = defineProps<{ group: SessionGroup; api: TabletApi; teams: TeamDef[] }>();

const played = computed(() => props.group.gamesPlayed.filter((game) => game.state === 'finished').sort((a, b) => b.number - a.number));
const time = (game: SessionGame) =>
    game.start === null ? '' : new Date(game.start).toLocaleTimeString(document.documentElement.lang || 'cs', { hour: '2-digit', minute: '2-digit' });
const kind = (game: SessionGame) =>
    [langText('sessionGroups.play.number', { number: String(game.number) }), time(game), game.mode].filter(Boolean).join(' · ');
const title = (game: SessionGame) =>
    game.solo
        ? langText('sessionGroups.play.solo')
        : game.sides.map((side) => [side.name, side.score].filter((part) => part !== null).join(' ')).join(' × ');
/** By place, numbered by it, with the score. */
const players = (game: SessionGame) =>
    [...game.players]
        .sort((a, b) => (a.position ?? 0) - (b.position ?? 0))
        .map((player) =>
            pill(
                props.teams,
                [player.position ? `${player.position}.` : '', player.name, player.score ?? ''].filter((part) => part !== '').join(' '),
                game.solo ? null : player.color,
            ),
        );

const shown = shallowRef<{ game: SessionGame; url: string; qr: string } | null>(null);
async function open(game: SessionGame) {
    try {
        shown.value = { game, ...(await props.api.game(game.code)) };
        window.scrollTo({ top: 0 });
    } catch (error) {
        useNotifications().notifyError(error);
    }
}
</script>

<template>
    <div class="app-group-games">
        <template v-if="shown">
            <p>
                <AppColorButton color="secondary" icon="angle-left" @click="shown = null">{{ langText('tablet.results.back') }}</AppColorButton>
            </p>
            <div class="app-tablet__result">
                <div>
                    <h3>{{ kind(shown.game) }}</h3>
                    <p>{{ title(shown.game) }}</p>
                </div>
                <figure class="app-tablet__qr">
                    <!-- The server's own SVG of the address -->
                    <!-- eslint-disable-next-line vue/no-v-html -->
                    <div role="img" :aria-label="langText('tablet.results.qr')" v-html="shown.qr"></div>
                    <figcaption>{{ shown.url }}</figcaption>
                </figure>
            </div>
            <iframe :src="`${shown.url}?iframe=1`" class="app-tablet__liga" :title="langText('tablet.results.liga')"></iframe>
        </template>
        <ul v-else-if="played.length" class="app-group-games__list">
            <li v-for="game in played" :key="game.code">
                <AppGameCard :kind="kind(game)" icon="trophy" :title="title(game)" :players="players(game)">
                    <template #actions="{ titleId }">
                        <AppColorButton icon="angle-right" :aria-describedby="titleId" @click="open(game)">{{
                            langText('tablet.results.open')
                        }}</AppColorButton>
                    </template>
                </AppGameCard>
            </li>
        </ul>
        <p v-else class="app-group-games__empty">{{ langText('sessionGroups.play.noPlayed') }}</p>
    </div>
</template>
