<script setup lang="ts">
import { langText } from '@/copy';
import { AppColorButton, AppTextField, NAME_MAX } from '@/design-system';
import { shallowRef } from 'vue';

/** A new tablet is named once: the name by which the operator sends it a group (G-34). */
const emit = defineEmits<{ name: [name: string] }>();
const name = shallowRef('');
const submit = () => name.value.trim() && emit('name', name.value.trim());
</script>

<template>
    <main class="app-tablet__name">
        <h1>{{ langText('tablet.name.title') }}</h1>
        <form @submit.prevent="submit">
            <AppTextField
                v-model="name"
                :label="langText('tablet.name.label')"
                :hint="langText('tablet.name.hint')"
                :maxlength="NAME_MAX"
                autocomplete="off"
                enterkeyhint="done"
                required
            />
            <AppColorButton type="submit" color="success" icon="check" :disabled="!name.trim()">{{ langText('tablet.name.save') }}</AppColorButton>
        </form>
    </main>
</template>
