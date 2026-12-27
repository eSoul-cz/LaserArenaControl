<script setup lang="ts">
import { langText } from '@/copy';
import { AppCollapse, AppColorButton, AppRadioChips, AppTextField } from '@/design-system';
import { computed, reactive, ref } from 'vue';
import type { Divide } from './api';
import './DividePanel.css';

/** Dividing into teams: whom, how many in a team, into which teams, at random or by strength. */
const props = defineProps<{ people: number }>();
const emit = defineEmits<{ divide: [data: Divide] }>();

const open = ref(false);
const who = ref<'free' | 'all'>('free');
const where = ref<'fill' | 'new' | 'both'>('both');
const sizes = reactive({ typed: '' });
/** Two teams of everybody, unless the operator says otherwise. */
const size = computed(() => Math.max(1, Number(sizes.typed) || Math.min(8, Math.ceil(props.people / 2))));

const run = (fair: boolean) =>
    emit('divide', { who: who.value, size: size.value, fill: where.value !== 'new', create: where.value !== 'fill', fair });
</script>

<template>
    <AppCollapse v-model:open="open" :label="langText('sessionGroups.divide.title')" color="purple" lazy>
        <div class="app-divide">
            <AppRadioChips
                v-model="who"
                :label="langText('sessionGroups.divide.who')"
                :options="[
                    { value: 'free', label: langText('sessionGroups.divide.free') },
                    { value: 'all', label: langText('sessionGroups.divide.all') },
                ]"
            />
            <AppTextField
                :model-value="sizes.typed || String(size)"
                class="app-divide__size"
                type="number"
                min="1"
                :label="langText('sessionGroups.divide.size')"
                @update:model-value="sizes.typed = $event"
            />
            <AppRadioChips
                v-model="where"
                :label="langText('sessionGroups.divide.where')"
                :options="[
                    { value: 'fill', label: langText('sessionGroups.divide.fill') },
                    { value: 'new', label: langText('sessionGroups.divide.new') },
                    { value: 'both', label: langText('sessionGroups.divide.both') },
                ]"
            />
            <div class="app-divide__go">
                <AppColorButton color="purple" icon="shuffle" :disabled="people < 2" @click="run(false)">{{
                    langText('sessionGroups.divide.random')
                }}</AppColorButton>
                <AppColorButton color="success" icon="star" :disabled="people < 2" @click="run(true)">{{
                    langText('sessionGroups.divide.fair')
                }}</AppColorButton>
            </div>
        </div>
    </AppCollapse>
</template>
