<script setup lang="ts">
import { langText } from '../../../copy';
import AppSelect from '../AppSelect/AppSelect.vue';
import type { GroupChoice } from '../gameTypes';

/** The players' group (feature groups): none, a new one made at the result's import, a new one a game brought, or a group. */
const props = withDefaults(defineProps<{ groups: readonly { id: number; name: string }[]; customName?: string }>(), { customName: '' });
const model = defineModel<GroupChoice>({ default: null });
/** `after`: a button joined to the select (show the group). */
defineSlots<{ after?: () => unknown }>();
const options = () => [
    { value: '', label: langText('setup.group.none') },
    { value: 'new', label: langText('setup.group.new') },
    ...(model.value === 'new-custom' ? [{ value: 'new-custom', label: props.customName }] : []),
    ...props.groups.map((group) => ({ value: group.id, label: group.name })),
];
const choose = (value: string | number | null) =>
    (model.value = value === '' || value === null ? null : value === 'new' || value === 'new-custom' ? value : Number(value));
</script>

<template>
    <AppSelect floating :label="langText('setup.group.label')" :options="options()" :model-value="model ?? ''" @update:model-value="choose">
        <template v-if="$slots.after" #after><slot name="after" /></template>
    </AppSelect>
</template>
