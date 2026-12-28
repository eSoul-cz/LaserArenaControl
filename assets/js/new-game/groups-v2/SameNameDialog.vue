<script setup lang="ts">
import { langText } from '@/copy';
import { AppColorButton, AppModal, AppTextField, NAME_MAX } from '@/design-system';
import { useId } from 'vue';
import type { AddPeople } from './useAddPeople';

/** An equal name is in the group: the same person, or a second one with a distinction. */
defineProps<{ adding: AddPeople }>();
const form = useId();
</script>

<template>
    <AppModal
        :open="adding.same.ask !== null"
        :title="langText('sessionGroups.same.title', { name: adding.same.ask?.draft.name ?? '' })"
        @update:open="!$event && adding.close()"
    >
        <form :id="form" @submit.prevent="adding.isAnother">
            <p>{{ langText('sessionGroups.same.text') }}</p>
            <AppTextField
                :model-value="adding.secondName.value"
                :label="langText('sessionGroups.same.label')"
                :maxlength="NAME_MAX"
                :error="adding.secondTaken.value ? langText('sessionGroups.same.taken') : undefined"
                autocomplete="off"
                autofocus
                @update:model-value="adding.typeSecond($event)"
            />
        </form>
        <template #footer>
            <AppColorButton color="secondary" @click="adding.isSame">{{ langText('sessionGroups.same.same') }}</AppColorButton>
            <AppColorButton type="submit" :form="form" :disabled="!adding.secondName.value.trim() || adding.secondTaken.value">{{
                langText('sessionGroups.same.second')
            }}</AppColorButton>
        </template>
    </AppModal>
</template>
