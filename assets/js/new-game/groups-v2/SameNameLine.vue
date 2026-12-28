<script setup lang="ts">
import { langText } from '@/copy';
import { AppColorButton, AppTextField, NAME_MAX } from '@/design-system';
import { computed, reactive } from 'vue';
import './SameNameLine.css';
import type { AddPeople } from './useAddPeople';

/**
 * Under a line that adds people: the question about a name that is there already, the second one taken without an
 * answer, names LAC did not take, pasted names that are too long, and the sign that a name just added looks like
 * somebody's. Nothing here takes the keyboard from the line.
 */
const props = defineProps<{
    adding: AddPeople;
    /** The persons of the group: a second one who is gone cannot be taken back. */
    persons: readonly { id: number; played: number; displayName: string; similarTo: readonly number[] }[];
    /** Offer to merge a similar name (the staff's console, not the tablet). */
    merging?: boolean;
    /** The line this stands under, null for the part's own. */
    at: number | null;
    /** The team whose card shows a line of its own now: what belongs to another card shows under the part's line. */
    open: number | null;
}>();
const emit = defineEmits<{ answered: []; merge: [person: number, into: number]; distinct: [person: number, from: number] }>();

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
/** The names typed into the fields of the long ones, by their entry. */
const shorter = reactive(new Map<object, string>());
const long = computed(() => props.adding.long.value.filter((entry) => here(entry.at)));
/** While the earlier one is there and the two were not said to be two, or merged. */
const alike = computed(() =>
    props.merging
        ? props.adding.alike.value.flatMap(({ id, at }) => {
              if (!here(at)) return [];
              const person = props.persons.find((item) => item.id === id);
              const other = props.persons.find((item) => item.id < id && person?.similarTo.includes(item.id));
              return person && other ? [{ person, other }] : [];
          })
        : [],
);
const typed = (entry: { name: string }) => shorter.get(entry) ?? entry.name;
function addShorter(entry: (typeof long.value)[number]) {
    const name = typed(entry).trim();
    if (name && name.length <= NAME_MAX) answer(() => props.adding.shortened(entry, name));
}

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
        <div v-for="{ person, other } in alike" :key="person.id" class="app-same-name__row">
            <span>{{ langText('sessionGroups.person.similar', { name: other.displayName }) }}</span>
            <AppColorButton size="s" outline color="secondary" @click="answer(() => emit('merge', person.id, other.id))">{{
                langText('sessionGroups.person.merge', { name: person.displayName, into: other.displayName })
            }}</AppColorButton>
            <AppColorButton size="s" outline color="secondary" @click="answer(() => emit('distinct', person.id, other.id))">{{
                langText('sessionGroups.person.two')
            }}</AppColorButton>
        </div>
        <template v-if="long.length">
            <p class="app-same-name__row">{{ langText('sessionGroups.add.tooLong', { max: String(NAME_MAX) }) }}</p>
            <form v-for="entry in long" :key="entry.name" class="app-same-name__row" novalidate @submit.prevent="addShorter(entry)">
                <AppTextField
                    class="app-same-name__long"
                    :model-value="typed(entry)"
                    :label="langText('sessionGroups.add.name')"
                    :error="
                        typed(entry).length > NAME_MAX
                            ? langText('setup.name.tooLong', { count: String(typed(entry).length), max: String(NAME_MAX) })
                            : undefined
                    "
                    autocomplete="off"
                    @update:model-value="shorter.set(entry, String($event))"
                />
                <AppColorButton size="s" type="submit" color="success" :disabled="!typed(entry).trim() || typed(entry).length > NAME_MAX">{{
                    langText('sessionGroups.add.submit')
                }}</AppColorButton>
                <AppColorButton size="s" outline color="secondary" @click="answer(() => adding.shortened(entry, null))">{{
                    langText('sessionGroups.cancel')
                }}</AppColorButton>
            </form>
        </template>
        <div v-for="(entry, index) in lost" :key="index" class="app-same-name__row">
            <span>{{ langText('sessionGroups.same.notAdded', { name: entry.draft.name }) }}</span>
            <AppColorButton size="s" outline color="secondary" @click="answer(() => adding.retry(entry))">{{
                langText('sessionGroups.same.retry')
            }}</AppColorButton>
        </div>
    </div>
</template>
