<script setup lang="ts">
import { langText } from '@/copy';
import { AppColorButton, AppModal, AppTeamSelect, AppTextField, NAME_MAX, type Person } from '@/design-system';
import { reactive, shallowRef, useId, watch } from 'vue';

export interface SheetValues {
    name: string;
    /** A team's lasting key, the name of a new one, or none. */
    team: number | string | null;
    preferredVest: number | null;
}

/** One person on the tablet (G-72): the team by a tap, the name and the wished vest; what was shown goes back with them. */
const props = defineProps<{
    person: Person | null;
    /** The team the person is in now, by its lasting key. */
    team: number | null;
    teams: readonly { id: number; name: string; color: string }[];
    vests: readonly number[];
    /** A write of the sheet is on its way. */
    saving?: boolean;
    /** Why the last one was not taken. */
    problem?: string;
}>();
const emit = defineEmits<{ close: []; save: [values: SheetValues, was: SheetValues, person: Person]; remove: [person: Person] }>();

const form = useId();
const draft = reactive<SheetValues>({ name: '', team: null, preferredVest: null });
/** The person as the sheet was opened: what is saved against, whatever arrives meanwhile. */
const opened = shallowRef<{ person: Person; values: SheetValues } | null>(null);
const valuesOf = (person: Person): SheetValues => ({ name: person.displayName, team: props.team, preferredVest: person.preferredVest });
watch(
    () => props.person?.id,
    () => {
        const person = props.person;
        if (!person) return void (opened.value = null);
        const values = valuesOf(person);
        opened.value = { person, values };
        Object.assign(draft, values);
    },
    { immediate: true },
);

function save() {
    if (props.saving) return;
    const { person, values } = opened.value!;
    emit('save', { ...draft, name: draft.name.trim() || values.name }, values, person);
}

defineExpose({
    /** A write was refused: what somebody else changed shows now, what was typed beside it stays. */
    refresh() {
        const person = props.person;
        if (!person || !opened.value) return;
        const before = opened.value.values;
        const now = valuesOf(person);
        const changed = Object.entries(now).filter(([field, value]) => value !== before[field as keyof SheetValues]);
        Object.assign(draft, Object.fromEntries(changed));
        opened.value = { person, values: now };
    },
});
</script>

<template>
    <AppModal :open="person !== null" :title="person?.displayName ?? ''" @update:open="!$event && emit('close')">
        <form :id="form" class="app-person-sheet" @submit.prevent="save">
            <p v-if="problem" class="app-person-sheet__problem" role="alert">{{ problem }}</p>
            <div class="app-person-sheet__team">
                <span aria-hidden="true">{{ langText('tablet.person.team') }}</span>
                <AppTeamSelect v-model="draft.team" :teams="teams" :label="langText('tablet.person.team')" />
            </div>
            <AppTextField
                v-model="draft.name"
                :label="langText('tablet.person.name')"
                :hint="draft.name.length >= NAME_MAX ? langText('setup.name.limit', { max: String(NAME_MAX) }) : undefined"
                :maxlength="NAME_MAX"
                autocomplete="off"
            />
            <label class="app-person-sheet__vest">
                <span>{{ langText('tablet.person.vest') }}</span>
                <select v-model="draft.preferredVest">
                    <option :value="null">{{ langText('sessionGroups.person.noWish') }}</option>
                    <option v-for="num in vests" :key="num" :value="num">{{ num }}</option>
                </select>
            </label>
        </form>
        <template #footer>
            <AppColorButton
                v-if="person && !person.played && !person.playing"
                class="app-person-sheet__remove"
                outline
                color="danger"
                icon="trash"
                :disabled="saving"
                @click="emit('remove', opened!.person)"
                >{{ langText('tablet.person.remove') }}</AppColorButton
            >
            <AppColorButton type="submit" color="success" icon="check" :form="form" :disabled="saving">{{
                langText('sessionGroups.dialog.save')
            }}</AppColorButton>
        </template>
    </AppModal>
</template>
