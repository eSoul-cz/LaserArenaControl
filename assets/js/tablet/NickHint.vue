<script setup lang="ts">
import { langText } from '@/copy';
import { AppPopover } from '@/design-system';
import { shallowRef, useTemplateRef } from 'vue';

/** "Jak poznat dobrou přezdívku?" beside the name's label, as LaserLiga's registration has it (G-60). */
const open = shallowRef(false);
const button = useTemplateRef<HTMLButtonElement>('button');
</script>

<template>
    <button ref="button" type="button" class="app-nick-hint" aria-haspopup="dialog" :aria-expanded="open" @click="open = !open">
        <i class="fa-solid fa-circle-question" aria-hidden="true"></i>
        <span class="visually-hidden">{{ langText('tablet.nick.title') }}</span>
    </button>
    <AppPopover v-model:open="open" :anchor="button" :label="langText('tablet.nick.title')" :title="langText('tablet.nick.title')">
        <p>{{ langText('tablet.nick.intro') }}</p>
        <ol class="app-nick-hint__points">
            <li>{{ langText('tablet.nick.unique') }}</li>
            <li>{{ langText('tablet.nick.sayable') }}</li>
            <li>{{ langText('tablet.nick.personal') }}</li>
        </ol>
    </AppPopover>
</template>
