<script setup lang="ts">
import { langText } from '@/copy';
import { AppColorButton } from '@/design-system';
import { computed } from 'vue';
import './SameNameLine.css';
import type { AddPeople } from './useAddPeople';

/**
 * Under a line that adds people: the question about a name that is there already, the second one taken without an
 * answer, and names LAC did not take. Nothing here takes the keyboard from the line.
 */
const props = defineProps<{
    adding: AddPeople;
    /** The persons of the group: a second one who is gone cannot be taken back. */
    persons: readonly { id: number; played: number }[];
    /** The line this stands under, null for the part's own. */
    at: number | null;
    /** The team whose card shows a line of its own now: what belongs to another card shows under the part's line. */
    open: number | null;
}>();
const emit = defineEmits<{ answered: [] }>();

const here = (at: number | null) => (at !== null && at === props.open ? at : null) === props.at;
const ask = computed(() => {
    const value = props.adding.same.ask;
    return value && here(value.at) ? value : null;
});
const taken = computed(() => {
    const value = props.adding.same.taken;
    return value && here(value.at) && props.persons.some((person) => person.id === value.id && !person.played) ? value : null;
});
const lost = computed(() => props.adding.lost.value.filter((entry) => here(entry.at)));

function answer(task: () => unknown) {
    void task();
    emit('answered');
}
</script>

<template>
    <div class="app-same-name" role="status">
        <div v-if="ask" class="app-same-name__row">
            <span>{{ langText('sessionGroups.same.text', { name: ask.draft.name }) }}</span>
            <AppColorButton size="s" outline color="secondary" @click="answer(adding.isSame)">{{
                langText('sessionGroups.same.same')
            }}</AppColorButton>
            <AppColorButton size="s" @click="answer(adding.isAnother)">{{
                langText('sessionGroups.same.second', { name: ask.conflict.suggestion })
            }}</AppColorButton>
        </div>
        <div v-if="taken" class="app-same-name__row">
            <span>{{ langText('sessionGroups.same.added', { name: taken.name }) }}</span>
            <AppColorButton size="s" outline color="secondary" icon="rotate-left" @click="answer(adding.takeBack)">{{
                langText('sessionGroups.same.same')
            }}</AppColorButton>
        </div>
        <div v-for="(entry, index) in lost" :key="index" class="app-same-name__row">
            <span>{{ langText('sessionGroups.same.notAdded', { name: entry.draft.name }) }}</span>
            <AppColorButton size="s" outline color="secondary" @click="answer(() => adding.retry(entry))">{{
                langText('sessionGroups.same.retry')
            }}</AppColorButton>
        </div>
    </div>
</template>
