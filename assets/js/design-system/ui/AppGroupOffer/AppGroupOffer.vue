<script setup lang="ts">
import { computed, ref, useId, useTemplateRef, watch } from 'vue';
import { langText } from '../../../copy';
import AppCheckbox from '../AppCheckbox/AppCheckbox.vue';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import type { Person } from '../sessionTypes';
import './AppGroupOffer.css';

/** Who of the game's group is not on a vest yet, under the group select: a click puts the person on the next free one. */
const props = defineProps<{ people: readonly Person[] }>();
const respect = defineModel<boolean>('respect', { required: true });
const emit = defineEmits<{ put: [person: Person] }>();

/** How many are offered before "everybody". */
const OFFERED = 10;
const id = useId();
const all = ref(false);
const shown = computed(() => (all.value ? props.people : props.people.slice(0, OFFERED)));

const root = useTemplateRef<HTMLElement>('root');
let used: { person: number; at: number } | null = null;
function put(person: Person, at: number, event: MouseEvent) {
    // A click of the keyboard carries no count.
    if (!event.detail) used = { person: person.id, at };
    emit('put', person);
}
// The button goes with the person it put on: left on the page, the next Enter would load the game.
watch(
    () => props.people,
    (people) => {
        if (!used || people.some((person) => person.id === used!.person)) return;
        const { at } = used;
        used = null;
        const focused = document.activeElement;
        if (focused && focused !== document.body && focused.isConnected) return;
        const buttons = root.value!.querySelectorAll<HTMLElement>('.app-group-offer__person');
        (buttons[Math.min(at, buttons.length - 1)] ?? root.value!.querySelector('input'))?.focus();
    },
    { flush: 'post' },
);
</script>

<template>
    <section ref="root" class="app-group-offer" :aria-labelledby="id">
        <h2 :id="id" class="app-group-offer__title">{{ langText('sessionGroups.offer.title') }}</h2>
        <ul v-if="people.length" class="app-group-offer__people">
            <li v-for="(person, at) in shown" :key="person.id">
                <button type="button" class="app-group-offer__person" :data-turn="person.onTurn || undefined" @click="put(person, at, $event)">
                    {{ person.displayName }}
                    <span v-if="person.playing" class="app-group-offer__meta">{{ langText('sessionGroups.person.playing') }}</span>
                </button>
            </li>
            <li v-if="people.length > OFFERED">
                <AppColorButton size="s" outline :aria-expanded="all" @click="all = !all">{{
                    all ? langText('sessionGroups.offer.less') : langText('sessionGroups.offer.all', { count: String(people.length) })
                }}</AppColorButton>
            </li>
        </ul>
        <p v-else class="app-group-offer__empty">{{ langText('sessionGroups.offer.empty') }}</p>
        <AppCheckbox v-model="respect" :label="langText('sessionGroups.offer.respect')" />
    </section>
</template>
