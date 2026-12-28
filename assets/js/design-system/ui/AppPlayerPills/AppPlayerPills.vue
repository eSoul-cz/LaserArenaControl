<script setup lang="ts">
import './AppPlayerPills.css';

/** Players of a game as pills in their team's colour, as LAC's list of games shows them; without a colour grey. */
defineProps<{ players: readonly { name: string; color?: string; textColor?: string }[] }>();
</script>

<template>
    <ul class="app-player-pills">
        <li
            v-for="(player, at) in players"
            :key="at"
            class="app-player-pills__pill"
            :style="player.color ? { '--team-color': player.color, '--team-text': player.textColor } : undefined"
        >
            {{ player.name }}
        </li>
    </ul>
</template>
