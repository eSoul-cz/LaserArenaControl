<script setup lang="ts">
import { computed, ref, useId } from 'vue';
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
</script>

<template>
    <section class="app-group-offer" :aria-labelledby="id">
        <h2 :id="id" class="app-group-offer__title">{{ langText('sessionGroups.offer.title') }}</h2>
        <ul v-if="people.length" class="app-group-offer__people">
            <li v-for="person in shown" :key="person.id">
                <button type="button" class="app-group-offer__person" :data-turn="person.onTurn || undefined" @click="emit('put', person)">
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
