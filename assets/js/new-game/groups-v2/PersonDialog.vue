<script setup lang="ts">
import { langText } from '@/copy';
import { AppCheckbox, AppColorButton, AppModal, AppSelect, AppTextField, NAME_MAX, type Person } from '@/design-system';
import { reactive, ref, watch } from 'vue';
import type { PersonPatch } from './api';
import './PersonDialog.css';

/** What is edited about a person: name, distinction, account, free play; removing and merging them. */
const props = defineProps<{ person: Person | null; others: readonly Person[] }>();
const emit = defineEmits<{ close: []; save: [patch: PersonPatch]; remove: []; merge: [into: number] }>();

const draft = reactive({ name: '', label: '', code: '', free: false });
const into = ref<string | number | null>(null);
// Filled when the dialog opens for somebody; a later read of the group must not take away what is typed.
let opened: Person | null = null;
watch(
    () => props.person?.id,
    () => {
        const person = props.person;
        if (!person) return;
        opened = person;
        Object.assign(draft, { name: person.name, label: person.label ?? '', code: person.code ?? '', free: person.free });
        into.value = null;
    },
);

function save() {
    // Only what was changed here: what another window changed meanwhile stays.
    const person = opened!;
    const patch: PersonPatch = {};
    const name = draft.name.trim();
    if (name && name !== person.name) patch.name = name;
    if (draft.label.trim() !== (person.label ?? '')) patch.label = draft.label.trim() || null;
    if (draft.code.trim() !== (person.code ?? '')) patch.code = draft.code.trim() || null;
    if (draft.free !== person.free) patch.free = draft.free;
    emit('save', patch);
}
</script>

<template>
    <Teleport to="body">
        <AppModal :open="person !== null" :title="person?.displayName ?? ''" @update:open="!$event && emit('close')">
            <form v-if="person" id="app-person-dialog" class="app-person-dialog" @submit.prevent="save">
                <AppTextField
                    v-model="draft.name"
                    :label="langText('sessionGroups.add.name')"
                    :hint="draft.name.length >= NAME_MAX ? langText('setup.name.limit', { max: String(NAME_MAX) }) : undefined"
                    :maxlength="NAME_MAX"
                    autofocus
                />
                <AppTextField
                    v-model="draft.label"
                    :label="langText('sessionGroups.dialog.label')"
                    :hint="langText('sessionGroups.dialog.labelHint')"
                    :maxlength="NAME_MAX"
                />
                <AppTextField v-model="draft.code" :label="langText('sessionGroups.dialog.code')" autocomplete="off" />
                <AppCheckbox v-model="draft.free" :label="langText('sessionGroups.dialog.free')" />
                <div v-if="others.length" class="app-person-dialog__merge">
                    <AppSelect
                        v-model="into"
                        :label="langText('sessionGroups.dialog.mergeInto')"
                        :options="[{ value: '', label: '–' }, ...others.map((other) => ({ value: other.id, label: other.displayName }))]"
                    />
                    <AppColorButton color="warning" :disabled="!into" @click="emit('merge', Number(into))">{{
                        langText('sessionGroups.dialog.merge')
                    }}</AppColorButton>
                </div>
                <p v-if="person.played" class="app-person-dialog__note">{{ langText('sessionGroups.dialog.hasGames') }}</p>
            </form>
            <template #footer>
                <AppColorButton color="danger" outline icon="trash" :disabled="!!person?.played" @click="emit('remove')">{{
                    langText('sessionGroups.dialog.remove')
                }}</AppColorButton>
                <AppColorButton type="submit" form="app-person-dialog" color="success" icon="check">{{
                    langText('sessionGroups.dialog.save')
                }}</AppColorButton>
            </template>
        </AppModal>
    </Teleport>
</template>
