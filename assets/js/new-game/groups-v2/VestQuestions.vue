<script setup lang="ts">
import { langText } from '@/copy';
import { AppColorButton, AppColourChoice, AppModal, type TeamDef } from '@/design-system';
import { computed } from 'vue';
import type { VestPeople } from './useVestPeople';

/** What the operator is asked before people go onto the vests: another group's game, a taken colour, too few vests. */
const props = defineProps<{ people: VestPeople; teams: readonly TeamDef[] }>();
const question = computed(() => props.people.question.value);

const title = computed(() => {
    const ask = question.value;
    if (ask?.kind === 'group') return langText('sessionGroups.ask.group.title', { group: ask.current });
    if (ask?.kind === 'colour') return langText('sessionGroups.ask.colour.title', { team: ask.team.name });
    return langText('sessionGroups.ask.vests.title');
});
</script>

<template>
    <Teleport to="body">
        <AppModal :open="question !== null" :title="title" @update:open="!$event && people.dismiss()">
            <template v-if="question?.kind === 'group'">
                <p>{{ langText('sessionGroups.ask.group.text', { group: question.group, current: question.current }) }}</p>
            </template>
            <template v-else-if="question?.kind === 'colour'">
                <p>{{ langText('sessionGroups.ask.colour.text', { team: question.team.name }) }}</p>
                <AppColourChoice
                    :teams="teams"
                    :colours="question.colours"
                    @pick="(colour) => question?.kind === 'colour' && question.pick(colour)"
                />
            </template>
            <p v-else-if="question?.kind === 'vests'">
                {{
                    langText('sessionGroups.ask.vests.text', {
                        free: String(question.free),
                        team: question.team.name,
                        waiting: String(question.waiting),
                    })
                }}
            </p>
            <template #footer>
                <AppColorButton color="secondary" autofocus @click="people.dismiss()">{{ langText('sessionGroups.cancel') }}</AppColorButton>
                <template v-if="question?.kind === 'group'">
                    <AppColorButton icon="user-plus" @click="question.add()">{{ langText('sessionGroups.ask.group.add') }}</AppColorButton>
                    <AppColorButton color="success" @click="question.switch()">{{
                        langText('sessionGroups.ask.group.switch', { group: question.group })
                    }}</AppColorButton>
                </template>
                <AppColorButton v-else-if="question?.kind === 'vests'" :disabled="!question.free" @click="question.put()">{{
                    langText('sessionGroups.ask.vests.put', { free: String(question.free) })
                }}</AppColorButton>
            </template>
        </AppModal>
    </Teleport>
</template>
