<script setup lang="ts">
import { nextTick, ref, shallowRef, useId, useTemplateRef } from 'vue';
import { langText, langTextPlural } from '../../../copy';
import AppBadge from '../AppBadge/AppBadge.vue';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppTeamPicker from '../AppTeamPicker/AppTeamPicker.vue';
import type { TeamDef, TeamKey } from '../gameTypes';
import type { SessionTeam } from '../sessionTypes';
import { installTooltips } from '../tooltips';
import './AppTeamCard.css';

/**
 * A team of a group: its number of people in its colour (a click changes the colour), its name, pause, the people (slot)
 * and the line that adds into it (slot `add`). The name typed stays until LAC answers, whatever arrives meanwhile.
 */
const props = withDefaults(
    defineProps<{
        team: SessionTeam;
        teams: TeamDef[];
        /** How its strength compares with the others', when that can be said. */
        balance?: 'stronger' | 'even' | 'weaker' | null;
        /** Everybody of the team is on a vest. */
        allOnVests?: boolean;
        playing?: boolean;
        adding?: boolean;
        /** The tablet: no vests to put the team on. */
        noVests?: boolean;
    }>(),
    { balance: null, allOnVests: false, playing: false, adding: false, noVests: false },
);

const emit = defineEmits<{
    /** `done` shows LAC's name again. `from` is the name that was there when the typing began. */
    rename: [name: string, done: () => void, from: string];
    colour: [colour: TeamKey];
    pause: [];
    vests: [];
    toggleAdd: [];
    remove: [];
}>();
defineSlots<{ default?: () => unknown; add?: () => unknown }>();

const id = useId();
const colouring = ref(false);
const draft = shallowRef<string | null>(null);
/** The typed text on its way to LAC: the blur after Enter does not send it again. */
let sent: string | null = null;
let from = '';
function type(event: Event) {
    if (draft.value === null) from = props.team.name;
    draft.value = (event.target as HTMLInputElement).value;
}
const root = useTemplateRef<HTMLLIElement>('root');
const input = useTemplateRef<HTMLInputElement>('input');
const colourButton = useTemplateRef<HTMLButtonElement>('colourButton');
const def = () => props.teams.find((item) => item.key === props.team.color);
// Literal keys: the compiled catalog takes no other.
const balanceWord = () => {
    if (props.balance === 'stronger') return langText('sessionGroups.balance.stronger');
    return props.balance === 'weaker' ? langText('sessionGroups.balance.weaker') : langText('sessionGroups.balance.even');
};

function commit() {
    const name = draft.value?.trim();
    if (name === undefined || draft.value === sent) return;
    if (!name || name === props.team.name) return void (draft.value = null);
    const mine = (sent = draft.value);
    emit(
        'rename',
        name,
        () => {
            if (sent === mine) sent = null;
            if (draft.value === mine) draft.value = null;
        },
        from,
    );
}

async function onEnter() {
    commit();
    // A team made just now is named and filled in one go.
    if (props.adding) focusAdd();
}

function pick(colour: TeamKey | null) {
    if (colour !== null && colour !== props.team.color) emit('colour', colour);
}

async function closeColours() {
    colouring.value = false;
    await nextTick();
    colourButton.value?.focus();
}

const focusAdd = () => root.value?.querySelector<HTMLInputElement>('.app-person-add .app-player-name__input')?.focus();

/** A click on the name selects it whole, so that typing replaces it: a second click places the caret. */
let selected = false;
function selectName() {
    input.value?.select();
    selected = true;
}
/** The click that focused the field would put the caret back and undo the selection. */
function keepSelection(event: MouseEvent) {
    if (selected) event.preventDefault();
    selected = false;
}

defineExpose({
    focusName() {
        root.value?.scrollIntoView({ block: 'nearest' });
        input.value?.focus();
        input.value?.select();
    },
    focusAdd,
});

installTooltips();
</script>

<template>
    <li
        ref="root"
        class="app-team-card"
        :data-drop="`team:${team.id}`"
        :data-paused="team.paused || undefined"
        :style="{ '--team-color': def()?.color, '--team-text': def()?.textColor }"
        :aria-labelledby="`${id}-name`"
    >
        <div class="app-team-card__head">
            <button
                ref="colourButton"
                type="button"
                class="app-team-card__colour"
                :aria-expanded="colouring"
                :aria-label="langText('sessionGroups.team.colour', { name: team.name, count: String(team.people.length) })"
                :data-tooltip="langText('sessionGroups.team.colourHint')"
                @click="colouring = !colouring"
            >
                {{ team.people.length }}
            </button>
            <input
                :id="`${id}-name`"
                ref="input"
                type="text"
                class="app-team-card__name"
                maxlength="50"
                autocomplete="off"
                :aria-label="langText('sessionGroups.team.name', { name: team.name })"
                :value="draft ?? team.name"
                @input="type"
                @focus="selectName"
                @mouseup="keepSelection"
                @keydown.enter.prevent="onEnter"
                @keydown.esc="draft !== null && ($event.preventDefault(), (draft = null))"
                @blur="commit"
            />
            <button
                type="button"
                class="app-team-card__pause"
                :aria-label="
                    team.paused
                        ? langText('sessionGroups.team.resume', { name: team.name })
                        : langText('sessionGroups.team.pause', { name: team.name })
                "
                :data-tooltip="team.paused ? langText('sessionGroups.pause.resumeHint') : langText('sessionGroups.pause.hint')"
                @click="emit('pause')"
            >
                <i class="fa-solid" :class="team.paused ? 'fa-play' : 'fa-pause'" aria-hidden="true"></i>
            </button>
        </div>
        <div v-if="colouring" class="app-team-card__colours" @keydown.esc.prevent.stop="closeColours">
            <AppTeamPicker
                :teams="teams"
                :model-value="team.color"
                :label="langText('sessionGroups.team.colourOf', { name: team.name })"
                @update:model-value="pick"
            />
        </div>
        <p class="app-team-card__meta">
            <span v-if="balance" class="app-team-card__balance">{{ balanceWord() }}</span>
            <span>{{
                team.games
                    ? langTextPlural('sessionGroups.games.one', 'sessionGroups.games.plural', team.games, { count: team.games })
                    : langText('sessionGroups.team.notPlayed')
            }}</span>
            <AppBadge v-if="team.paused" tone="check">{{ langText('sessionGroups.team.paused') }}</AppBadge>
            <AppBadge v-if="playing">{{ langText('sessionGroups.playing') }}</AppBadge>
        </p>
        <div class="app-team-card__actions">
            <AppColorButton
                v-if="team.people.length && !noVests"
                size="s"
                outline
                :color="allOnVests ? 'secondary' : 'primary'"
                :icon="allOnVests ? 'xmark' : 'circle-chevron-up'"
                :aria-describedby="`${id}-name`"
                @click="emit('vests')"
                >{{ allOnVests ? langText('sessionGroups.team.offVests') : langText('sessionGroups.team.toVests') }}</AppColorButton
            >
            <AppColorButton
                size="s"
                outline
                color="success"
                :icon="adding ? 'angle-up' : 'plus'"
                :aria-expanded="adding"
                :aria-describedby="`${id}-name`"
                @click="emit('toggleAdd')"
                >{{ langText('sessionGroups.team.add') }}</AppColorButton
            >
            <AppColorButton
                v-if="!team.people.length && !team.games"
                size="s"
                outline
                color="danger"
                icon="trash"
                :label="langText('sessionGroups.team.remove', { name: team.name })"
                @click="emit('remove')"
            />
        </div>
        <ul v-if="team.people.length" class="app-team-card__people">
            <slot />
        </ul>
        <p v-else class="app-team-card__empty">{{ langText('sessionGroups.team.empty') }}</p>
        <slot name="add" />
    </li>
</template>
