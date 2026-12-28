<script setup lang="ts">
import './AppDragGhost.css';

/** The name of what is being dragged, at the pointer. */
defineProps<{ name: string; x: number; y: number }>();
</script>

<template>
    <p class="app-drag-ghost" :style="{ left: `${x}px`, top: `${y}px` }" aria-hidden="true">{{ name }}</p>
</template>
