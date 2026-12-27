<script setup lang="ts">
import type { TeamDef, TeamKey } from '../gameTypes';
import './AppColourChoice.css';

/** One of the offered team colours, each as a button with the colour's name. */
defineProps<{ teams: readonly TeamDef[]; colours: readonly TeamKey[] }>();
const emit = defineEmits<{ pick: [colour: TeamKey] }>();
</script>

<template>
    <div class="app-colour-choice">
        <button
            v-for="team in teams.filter((item) => colours.includes(item.key))"
            :key="team.key"
            type="button"
            class="app-colour-choice__colour"
            :style="{ '--team-color': team.color, '--team-text': team.textColor }"
            @click="emit('pick', team.key)"
        >
            {{ team.defaultName }}
        </button>
    </div>
</template>
