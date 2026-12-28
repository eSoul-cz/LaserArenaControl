<script setup lang="ts">
import { langText } from '../../../copy';
import '../AppPlayerRow/AppPlayerRow.css';
import './AppPersonStars.css';

/** A person's stars as the vest row's button: a click gives one more, and after the maximum "not set" again. */
const props = defineProps<{ name?: string; max: number }>();
const stars = defineModel<number | null>({ required: true });

const next = () => (stars.value = stars.value === null ? 1 : stars.value >= props.max ? null : stars.value + 1);
const label = () => {
    const level = stars.value === null ? langText('sessionGroups.person.starsUnset') : String(stars.value);
    return props.name === undefined ? langText('game.row.skill', { level }) : langText('sessionGroups.person.stars', { name: props.name, level });
};
</script>

<template>
    <button
        type="button"
        class="app-player-row__skill app-person-stars"
        :data-skill="stars ?? undefined"
        :data-unset="stars === null || undefined"
        :aria-label="label()"
        :data-tooltip="langText('game.row.skillHint')"
        @click="next"
    >
        <span v-if="stars === null" aria-hidden="true">–</span>
        <span v-else class="app-player-row__stars" aria-hidden="true"></span>
    </button>
</template>
