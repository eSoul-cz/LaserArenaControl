<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { langText, langTextPlural } from '../../../copy';
import AppBadge from '../AppBadge/AppBadge.vue';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppTextField from '../AppTextField/AppTextField.vue';
import type { SessionGroupSummary } from '../sessionTypes';
import './AppGroupIndex.css';

/**
 * The groups of the arena: a new one (empty, from the form or from the running game), the search by group or person, the
 * active groups and the archive. Each says who has not paid and whether it plays now.
 */
const props = defineProps<{
    /** Null before the first answer. */
    groups: readonly SessionGroupSummary[] | null;
    more: boolean;
    /** Null until the archive is opened. */
    archived: readonly SessionGroupSummary[] | null;
    moreArchived: boolean;
    /** The form has named players: a group can be made of them. */
    fromForm: boolean;
    /** A game is running or loaded. */
    fromRunning: boolean;
}>();

const search = defineModel<string>('search', { required: true });
const name = defineModel<string>('name', { required: true });
const archive = defineModel<boolean>('archive', { required: true });

const emit = defineEmits<{
    create: [name: string];
    createFromForm: [name: string];
    createFromRunning: [name: string];
    open: [id: number];
    restore: [id: number];
    more: [state: 'active' | 'archived'];
}>();

const id = useId();
const missing = ref(false);

// A search that finds an archived group shows the archive, until it is closed or something else is searched.
const closed = ref(false);
watch(search, () => (closed.value = false));
const found = computed(() => !!search.value.trim() && !!props.archived?.length);
const opened = computed(() => archive.value || (found.value && !closed.value));
function toggleArchive() {
    const open = !opened.value;
    archive.value = open;
    closed.value = !open;
}

function create() {
    missing.value = !name.value.trim();
    if (!missing.value) emit('create', name.value.trim());
}

const meta = (group: SessionGroupSummary) =>
    [
        langTextPlural('sessionGroups.people.one', 'sessionGroups.people.plural', group.people, { count: group.people }),
        langTextPlural('sessionGroups.games.one', 'sessionGroups.games.plural', group.games, { count: group.games }),
        group.lastActivity && new Date(group.lastActivity).toLocaleDateString(document.documentElement.lang || 'cs'),
    ]
        .filter(Boolean)
        .join(' · ');

const unpaid = (group: SessionGroupSummary) =>
    langTextPlural('sessionGroups.unpaid.one', 'sessionGroups.unpaid.plural', group.unpaidPeople, { count: group.unpaidPeople });
</script>

<template>
    <div class="app-group-index">
        <form class="app-group-index__new" novalidate @submit.prevent="create">
            <AppTextField
                v-model="name"
                :label="langText('sessionGroups.index.newName')"
                :error="missing && !name.trim() ? langText('sessionGroups.index.nameRequired') : undefined"
                autocomplete="off"
                maxlength="50"
            />
            <AppColorButton type="submit" color="success" icon="plus">{{ langText('sessionGroups.index.create') }}</AppColorButton>
        </form>
        <div v-if="fromForm || fromRunning" class="app-group-index__from">
            <AppColorButton v-if="fromForm" outline icon="people-group" @click="emit('createFromForm', name.trim())">{{
                langText('sessionGroups.index.fromForm')
            }}</AppColorButton>
            <AppColorButton v-if="fromRunning" outline icon="people-group" @click="emit('createFromRunning', name.trim())">{{
                langText('sessionGroups.index.fromRunning')
            }}</AppColorButton>
        </div>
        <AppTextField v-model="search" type="search" :label="langText('sessionGroups.index.search')" autocomplete="off" />

        <ul v-if="groups?.length" class="app-group-index__list">
            <li v-for="group in groups" :key="group.id" class="app-group-index__entry">
                <button type="button" class="app-group-index__open" :data-group="group.id" @click="emit('open', group.id)">
                    <span class="app-group-index__name">{{ group.name }}</span>
                    <span class="app-group-index__meta">{{ meta(group) }}</span>
                    <span v-if="group.playing || group.unpaidPeople" class="app-group-index__signs">
                        <AppBadge v-if="group.playing">{{ langText('sessionGroups.playing') }}</AppBadge>
                        <AppBadge v-if="group.unpaidPeople" tone="check">{{ unpaid(group) }}</AppBadge>
                    </span>
                </button>
            </li>
        </ul>
        <p v-else-if="groups && !found" class="app-group-index__empty" role="status">
            {{ search.trim() ? langText('sessionGroups.index.nothing') : langText('sessionGroups.index.empty') }}
        </p>
        <AppColorButton v-if="more" outline color="secondary" @click="emit('more', 'active')">{{
            langText('sessionGroups.index.more')
        }}</AppColorButton>

        <div class="app-group-index__archive">
            <AppColorButton
                outline
                color="secondary"
                :icon="opened ? 'angle-down' : 'angle-right'"
                :aria-expanded="opened"
                :aria-controls="`${id}-archive`"
                @click="toggleArchive"
                >{{ langText('sessionGroups.index.archive') }}</AppColorButton
            >
            <div v-show="opened" :id="`${id}-archive`">
                <ul v-if="archived?.length" class="app-group-index__list">
                    <li v-for="group in archived" :key="group.id" class="app-group-index__entry">
                        <button type="button" class="app-group-index__open" :data-group="group.id" @click="emit('open', group.id)">
                            <span class="app-group-index__name">{{ group.name }}</span>
                            <span class="app-group-index__meta">{{ meta(group) }}</span>
                            <!-- Quiet: an old group has no payments recorded, it is no debt to chase -->
                            <span v-if="group.unpaidPeople" class="app-group-index__meta">{{ unpaid(group) }}</span>
                        </button>
                        <AppColorButton
                            outline
                            color="secondary"
                            :aria-label="langText('sessionGroups.index.restoreNamed', { name: group.name })"
                            icon="rotate-left"
                            @click="emit('restore', group.id)"
                            >{{ langText('sessionGroups.restore') }}</AppColorButton
                        >
                    </li>
                </ul>
                <p v-else-if="archived" class="app-group-index__empty">{{ langText('sessionGroups.index.nothing') }}</p>
                <AppColorButton v-if="moreArchived" outline color="secondary" @click="emit('more', 'archived')">{{
                    langText('sessionGroups.index.more')
                }}</AppColorButton>
            </div>
        </div>
    </div>
</template>
