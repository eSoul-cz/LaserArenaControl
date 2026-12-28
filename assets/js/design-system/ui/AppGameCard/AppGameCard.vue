<script setup lang="ts">
import { useId } from 'vue';
import AppPlayerPills from '../AppPlayerPills/AppPlayerPills.vue';
import './AppGameCard.css';

/**
 * A game of a group as a card: what it is (word and sign), who against whom, its players as pills. `actions` get the id of
 * the heading to describe their buttons with.
 */
defineProps<{
    kind: string;
    icon: string;
    title: string;
    tone?: 'prepared' | 'loaded';
    players: readonly { name: string; color?: string; textColor?: string }[];
}>();
defineSlots<{ actions?: (scope: { titleId: string }) => unknown; default?: () => unknown }>();
const id = useId();
</script>

<template>
    <article class="app-game-card" :data-tone="tone ?? 'prepared'" :aria-labelledby="id">
        <p class="app-game-card__kind"><i class="fa-solid" :class="`fa-${icon}`" aria-hidden="true"></i> {{ kind }}</p>
        <h4 :id="id" class="app-game-card__title">{{ title }}</h4>
        <div v-if="$slots.actions" class="app-game-card__actions"><slot name="actions" :title-id="id" /></div>
        <AppPlayerPills class="app-game-card__players" :players="players" />
        <div v-if="$slots.default" class="app-game-card__more"><slot /></div>
    </article>
</template>
