<script setup lang="ts">
import { langText, langTextPlural } from '@/copy';
import { AppBadge, AppButton, AppColorButton, AppTabs, type SessionGroup, type TeamDef } from '@/design-system';
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, shallowRef, useTemplateRef, watch } from 'vue';
import GamesPart from './GamesPart.vue';
import './GroupView.css';
import PayPart from './PayPart.vue';
import PeoplePart from './PeoplePart.vue';
import PhoneCode from './PhoneCode.vue';
import TabletSend from './TabletSend.vue';
import type { Archiving } from './useArchiving';
import type { GroupStore } from './useGroupStore';
import type { VestPeople } from './useVestPeople';

/** One group in the drawer: its header and its parts. */
const props = defineProps<{
    group: SessionGroup;
    store: GroupStore;
    people: VestPeople;
    archiving: Archiving;
    teams: TeamDef[];
    /** The vest numbers of the system. */
    vests: readonly number[];
    maxSkill: 3 | 6;
    /** The drawer is open. */
    open?: boolean;
}>();
const emit = defineEmits<{ back: []; showVests: []; changed: [] }>();

type Part = 'people' | 'games' | 'pay';
const part = shallowRef<Part>('people');
/** The parts opened so far; they stay, with what is typed in them. */
const seen = reactive(new Set<Part>());
watch(part, (value) => seen.add(value));
const undo = shallowRef<string[]>([]);
const unpaid = computed(() => props.group.persons.filter((person) => person.owed > 0 && !person.free).length);

/** The name typed in the header; null while it is only shown. */
const renaming = shallowRef<string | null>(null);
const nameField = useTemplateRef<HTMLInputElement>('nameField');
const pencil = useTemplateRef<HTMLButtonElement>('pencil');
const back = useTemplateRef<InstanceType<typeof AppButton>>('back');
const peoplePart = useTemplateRef<InstanceType<typeof PeoplePart>>('peoplePart');

async function rename() {
    renaming.value = props.group.name;
    await nextTick();
    nameField.value?.select();
}
/** Leaving the field for the save button: it goes with the field, so the focus is the pencil's. */
const toSave = (event: FocusEvent) => !!(event.relatedTarget as Element | null)?.closest('.app-session-group__rename');
/** The focus goes back to the pencil after a key or the save button; a click elsewhere keeps it where it went. */
async function endRename(save: boolean, refocus = false) {
    const name = renaming.value?.trim();
    renaming.value = null;
    await nextTick();
    if (refocus) pencil.value?.focus();
    if (save && name && name !== props.group.name) {
        await props.store.write(props.group.id, (api) => api.rename(props.group.id, name));
        emit('changed');
    }
}

/** In the archive, or on the way there while it can still be taken back. */
const archived = computed(() => props.group.state === 'archived' || props.archiving.pending(props.group.id));

const archiveButton = useTemplateRef<InstanceType<typeof AppButton>>('archiveButton');
const takeBack = useTemplateRef<InstanceType<typeof AppColorButton>>('takeBack');
async function archive() {
    const { id, state } = props.group;
    if (state === 'active' && unpaid.value) {
        props.archiving.archive(props.group, unpaid.value);
        // The pressed button is gone: the focus goes to the way back
        await nextTick();
        (takeBack.value?.$el as HTMLElement | undefined)?.focus();
        return;
    }
    await props.store.write(id, (api) => (state === 'active' ? api.archive(id) : api.restore(id)));
    emit('changed');
}
async function keep() {
    props.archiving.undo(props.group.id);
    await nextTick();
    (archiveButton.value?.$el as HTMLElement | undefined)?.focus();
}

const meta = computed(() =>
    [
        langTextPlural('sessionGroups.people.one', 'sessionGroups.people.plural', props.group.persons.length, {
            count: props.group.persons.length,
        }),
        langTextPlural('sessionGroups.games.one', 'sessionGroups.games.plural', props.group.games, { count: props.group.games }),
        archived.value && langText('sessionGroups.archived'),
    ]
        .filter(Boolean)
        .join(' · '),
);

/** How many of this group are on a vest: said where the drawer covers the vests. */
const onVests = computed(() => props.group.persons.filter((person) => props.people.onVests.value.has(person.id)).length);
const covers = shallowRef(false);
const narrow = window.matchMedia('(width < 75rem)');
const follow = () => (covers.value = narrow.matches);
onMounted(() => {
    narrow.addEventListener('change', follow);
    follow();
    // A new group waits for its first name
    if (!props.group.persons.length) peoplePart.value?.focus();
    else (back.value?.$el as HTMLElement | undefined)?.focus({ preventScroll: true });
});
onBeforeUnmount(() => narrow.removeEventListener('change', follow));
</script>

<template>
    <div class="app-session-group" data-picker-bounds>
        <header class="app-session-group__head">
            <AppButton ref="back" variant="ghost" size="s" :aria-label="langText('sessionGroups.backLabel')" @click="emit('back')">
                <i class="fa-solid fa-angle-left" aria-hidden="true"></i> {{ langText('sessionGroups.back') }}
            </AppButton>
            <div class="app-session-group__title">
                <form v-if="renaming !== null" class="app-session-group__rename" @submit.prevent="endRename(true, true)">
                    <input
                        ref="nameField"
                        v-model="renaming"
                        type="text"
                        class="app-session-group__name-field"
                        maxlength="50"
                        autocomplete="off"
                        :aria-label="langText('sessionGroups.index.name')"
                        @keydown.esc.prevent.stop="endRename(false, true)"
                        @blur="endRename(true, toSave($event))"
                    />
                    <AppColorButton type="submit" color="success" icon="check" :label="langText('sessionGroups.dialog.save')" />
                </form>
                <template v-else>
                    <h3 class="app-session-group__name">{{ group.name }}</h3>
                    <button
                        ref="pencil"
                        type="button"
                        class="app-session-group__pencil"
                        :aria-label="langText('sessionGroups.rename')"
                        :data-tooltip="langText('sessionGroups.rename')"
                        @click="rename"
                    >
                        <i class="fa-solid fa-edit" aria-hidden="true"></i>
                    </button>
                </template>
                <p class="app-session-group__meta">
                    {{ meta }}
                    <AppBadge v-if="group.playing">{{ langText('sessionGroups.playing') }}</AppBadge>
                </p>
            </div>
            <PhoneCode v-if="group.state === 'active' && group.phone" :group="group" :api="store.api" />
            <!-- While the archiving can be taken back, "Zpět" below is the one way back: archiving takes the tablet back itself. -->
            <TabletSend v-if="group.state === 'active' && !archiving.pending(group.id)" :group="group" :store="store" />
            <AppButton v-if="!archiving.pending(group.id)" ref="archiveButton" variant="ghost" size="s" @click="archive">
                <i class="fa-solid" :class="archived ? 'fa-rotate-left' : 'fa-box-archive'" aria-hidden="true"></i>
                {{ archived ? langText('sessionGroups.restore') : langText('sessionGroups.archive') }}
            </AppButton>
        </header>
        <!-- The same for a game put on the vests over what was typed there, or into the line; in sight wherever the drawer is scrolled. -->
        <div v-if="people.wayBack.value" class="app-session-group__on-vests app-session-group__way-back" role="status">
            <span>{{ people.wayBack.value.headline }}</span>
            <AppColorButton size="s" outline icon="rotate-left" @click="people.wayBack.value?.undo()">{{
                langText('sessionGroups.archiving.undo')
            }}</AppColorButton>
        </div>
        <!-- The toast with "Zpět" lies under the drawer: the way back is here too. -->
        <div v-if="archiving.pending(group.id)" class="app-session-group__on-vests" role="status">
            <span>{{
                langTextPlural('sessionGroups.archiving.unpaid.one', 'sessionGroups.archiving.unpaid.plural', unpaid, { count: unpaid })
            }}</span>
            <AppColorButton ref="takeBack" size="s" outline icon="rotate-left" @click="keep">{{
                langText('sessionGroups.archiving.undo')
            }}</AppColorButton>
        </div>
        <div v-if="covers && onVests" class="app-session-group__on-vests" role="status">
            <span>{{ langText('sessionGroups.onVests', { count: String(onVests) }) }}</span>
            <AppColorButton size="s" outline icon="circle-chevron-up" @click="emit('showVests')">{{
                langText('sessionGroups.showVests')
            }}</AppColorButton>
        </div>
        <AppTabs
            v-model="part"
            :label="langText('sessionGroups.parts')"
            :tabs="[
                { id: 'people', label: langText('sessionGroups.part.people') },
                { id: 'games', label: langText('sessionGroups.part.games') },
                {
                    id: 'pay',
                    label: langText('sessionGroups.part.pay'),
                    count: unpaid,
                    countLabel: langTextPlural('sessionGroups.unpaid.one', 'sessionGroups.unpaid.plural', unpaid, { count: unpaid }),
                },
            ]"
        >
            <PeoplePart
                ref="peoplePart"
                v-show="part === 'people'"
                :group="group"
                :store="store"
                :people="people"
                :teams="teams"
                :vests="vests"
                :max-skill="maxSkill"
            />
            <GamesPart
                v-if="seen.has('games')"
                v-show="part === 'games'"
                :group="group"
                :store="store"
                :people="people"
                :teams="teams"
                :vests="vests"
                @loaded="covers && emit('showVests')"
            />
            <PayPart
                v-if="seen.has('pay')"
                v-show="part === 'pay'"
                v-model:undo="undo"
                :group="group"
                :store="store"
                :teams="teams"
                :shown="part === 'pay' && open !== false"
            />
        </AppTabs>
    </div>
</template>
