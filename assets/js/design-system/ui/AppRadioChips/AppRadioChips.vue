<script setup lang="ts" generic="T extends string">
import { useId } from 'vue';
import '../AppToggleChips/AppToggleChips.css';
import './AppRadioChips.css';

/** One of several choices as buttons (`AppToggleChips` with radios): native radios in a named group. */
defineProps<{ label: string; options: readonly { value: T; label: string }[] }>();
const model = defineModel<T>({ required: true });
const name = useId();
</script>

<template>
    <fieldset class="app-toggle-chips app-radio-chips">
        <legend class="app-radio-chips__legend">{{ label }}</legend>
        <label v-for="option in options" :key="option.value" class="app-toggle-chips__chip">
            <input v-model="model" type="radio" class="visually-hidden" :name="name" :value="option.value" />
            {{ option.label }}
        </label>
    </fieldset>
</template>
