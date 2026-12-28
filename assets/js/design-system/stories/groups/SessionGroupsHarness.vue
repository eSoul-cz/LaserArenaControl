<script setup lang="ts">
/** The drawer beside the vests as the new game page puts them together, over the fake server: for stories and their tests. */
import { langText } from '@/copy';
import {
    AppColorButton,
    AppGameDrawers,
    AppGroupOffer,
    AppGroupSelect,
    AppVestList,
    type DrawerId,
    type SessionGroup,
    type TeamDef,
    type Vest,
} from '@/design-system';
import { useGameForm } from '@/game-form/useGameForm';
import { GroupsApi } from '@/new-game/groups-v2/api';
import { FakeGroups } from '@/new-game/groups-v2/fake';
import SessionGroups from '@/new-game/groups-v2/SessionGroups.vue';
import { useSessionGroups } from '@/new-game/groups-v2/useSessionGroups';
import VestQuestions from '@/new-game/groups-v2/VestQuestions.vue';
import { shallowRef } from 'vue';
import './SessionGroupsHarness.css';

const props = defineProps<{ groups: SessionGroup[]; teams: TeamDef[]; open?: number | null; chosen?: number | null }>();

const vests: Vest[] = [1, 2, 3, 4, 5, 6, 7, 8].map((num) => ({ num, type: 'vest', status: num === 7 ? 'broken' : 'ok', info: '' }));
const server = new FakeGroups(props.groups);
const form = useGameForm(
    {
        vests,
        teams: props.teams,
        modes: [
            { id: 1, name: 'TDM', label: 'Týmový deathmatch', description: '', type: 'TEAM', teams: [0, 1, 2, 3, 4, 5], variations: [], script: '' },
        ],
        music: [],
        playlists: [],
        groups: props.groups.map(({ id, name }) => ({ id, name })),
        tables: null,
    },
    { getItem: () => null, setItem: () => {} },
);
const sessions = useSessionGroups({ form, eventsUrl: '', vests, api: new GroupsApi(server.send) });
sessions.shown.value = props.open ?? null;
if (props.chosen) form.group.value = props.chosen;
const drawer = shallowRef<DrawerId | null>(props.open === undefined ? null : 'groups');
</script>

<template>
    <div class="app-session-harness">
        <AppGroupSelect v-model="form.group.value" :groups="form.groupOptions.value">
            <template v-if="typeof form.group.value === 'number'" #after>
                <AppColorButton
                    outline
                    icon="eye"
                    :label="langText('sessionGroups.show')"
                    @click="
                        sessions.shown.value = form.group.value as number;
                        drawer = 'groups';
                    "
                />
            </template>
        </AppGroupSelect>
        <AppGroupOffer
            v-if="sessions.people.formGroup.value"
            v-model:respect="sessions.people.respect.value"
            :people="sessions.people.offer.value"
            @put="(person) => sessions.people.put(sessions.people.formGroup.value!, person)"
        />
        <AppVestList
            :vests="vests"
            :players="form.entries.value"
            :teams="teams"
            :drop-target="sessions.vestExtras.value.dropTarget"
            :notes="sessions.vestExtras.value.notes"
            keep-typed
            @update="form.update"
            @clear-player="form.clearPlayer"
            @swap="form.swap"
        />
        <VestQuestions :people="sessions.people" :teams="teams" />
        <AppGameDrawers v-model:open="drawer" :drawers="['groups']" :sizes="sessions.shown.value !== null ? { groups: 'l' } : undefined">
            <template #groups>
                <SessionGroups
                    v-model:group="sessions.shown.value"
                    :open="drawer === 'groups'"
                    :system="1"
                    :store="sessions.store"
                    :people="sessions.people"
                    :archiving="sessions.archiving"
                    :form="form"
                    :teams="teams"
                    :vests="vests"
                    @close="drawer = null"
                />
            </template>
        </AppGameDrawers>
    </div>
</template>
