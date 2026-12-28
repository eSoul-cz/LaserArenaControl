<script setup lang="ts">
import { reactive, useId, useTemplateRef } from 'vue';
import { langText } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppPlayerName from '../AppPlayerName/AppPlayerName.vue';
import type { PlayerRecord, TeamDef } from '../gameTypes';
import { NAME_MAX } from '../sessionTypes';
import './AppPersonAdd.css';
import AppPersonStars from './AppPersonStars.vue';
import AppTeamSelect from './AppTeamSelect.vue';

/** A person as typed in the line. */
export interface PersonDraft {
    name: string;
    code: string | null;
    stars: number | null;
    preferredVest: number | null;
    /** A team's id, or the name of a new one. */
    team: number | string | null;
}

/**
 * The line that adds people: name (with the registered players), stars, team, wished vest. Enter or "Přidat" adds, empties
 * the line and keeps the cursor in the name; the team stays for the next one. Several pasted lines are several people.
 * `card` is the line inside a team's card: the team is that one.
 */
const props = withDefaults(
    defineProps<{
        teams?: readonly { id: number; name: string; color: string }[];
        suggestions?: PlayerRecord[];
        /** The vest numbers of the system. */
        vests: readonly number[];
        maxSkill: number;
        /** The teams of the colour list, for Ctrl+1 to 9. */
        colours?: readonly TeamDef[];
        card?: boolean;
    }>(),
    { teams: () => [], suggestions: () => [], colours: () => [], card: false },
);
const emit = defineEmits<{ add: [draft: PersonDraft]; lines: [names: string[], team: number | string | null]; query: [text: string] }>();

defineSlots<{
    /** Beside the label of the name, such as help with choosing a nickname. */
    hint?: () => unknown;
}>();

const id = useId();
const draft = reactive<PersonDraft>({ name: '', code: null, stars: null, preferredVest: null, team: null });
const line = useTemplateRef<HTMLFormElement>('line');
const focus = () => line.value?.querySelector<HTMLInputElement>('.app-player-name__input')?.focus();

function clear() {
    Object.assign(draft, { name: '', code: null, stars: null, preferredVest: null });
}

function add() {
    const name = draft.name.trim();
    focus();
    // Past the limit it stays in the line, marked, until it is shortened.
    if (!name || (draft.code === null && name.length > NAME_MAX)) return;
    emit('add', { ...draft, name });
    clear();
}

function pick(record: PlayerRecord) {
    // A longer LaserLiga nickname is kept: the limit is for what somebody types.
    draft.name = record.nickname;
    draft.code = record.code;
}

function paste(event: ClipboardEvent) {
    const names = (event.clipboardData?.getData('text') ?? '')
        .split(/\r?\n/)
        .map((name) => name.trim().replace(/\s+/g, ' '))
        .filter(Boolean);
    if (names.length < 2) return;
    event.preventDefault();
    emit('lines', names, draft.team);
    clear();
}

function toTeam(position: number) {
    const colour = props.colours[position - 1];
    const team = props.teams.find((item) => item.color === colour?.color);
    if (team) draft.team = team.id;
}

defineExpose({
    focus,
    /** A person LAC did not take: back into the line, unless the next one is being typed (false then). */
    restore(failed: PersonDraft) {
        if (draft.name !== '') return false;
        Object.assign(draft, failed);
        return true;
    },
});
</script>

<template>
    <form
        ref="line"
        class="app-person-add"
        :data-card="card || undefined"
        :aria-label="card ? langText('sessionGroups.add.intoTeam') : langText('sessionGroups.add.label')"
        novalidate
        @submit.prevent="add"
    >
        <div class="app-person-add__part app-person-add__name" @paste="paste">
            <span class="app-person-add__label-row">
                <span class="app-person-add__label" aria-hidden="true">{{ langText('sessionGroups.add.name') }}</span>
                <slot name="hint" />
            </span>
            <AppPlayerName
                v-model="draft.name"
                :suggestions="suggestions"
                :registered="draft.code !== null"
                :label="langText('sessionGroups.add.name')"
                :maxlength="NAME_MAX"
                soft-limit
                keep-typed
                @update:model-value="draft.code = null"
                @query="emit('query', $event)"
                @pick="pick"
                @enter="add"
                @skill="draft.stars = Math.min(maxSkill, Math.max(1, (draft.stars ?? 0) + $event))"
                @team="toTeam"
                @clear="clear"
            />
        </div>
        <div class="app-person-add__part app-person-add__stars">
            <span class="app-person-add__label" aria-hidden="true">{{ langText('sessionGroups.add.stars') }}</span>
            <span class="app-person-add__box"><AppPersonStars v-model="draft.stars" :max="maxSkill" /></span>
        </div>
        <div v-if="!card" class="app-person-add__part app-person-add__team">
            <span class="app-person-add__label" aria-hidden="true">{{ langText('sessionGroups.add.team') }}</span>
            <AppTeamSelect v-model="draft.team" :teams="teams" :label="langText('sessionGroups.add.team')" />
        </div>
        <div class="app-person-add__part app-person-add__vest">
            <label :for="`${id}-vest`" class="app-person-add__label">{{ langText('sessionGroups.add.vest') }}</label>
            <select :id="`${id}-vest`" v-model="draft.preferredVest" class="app-person-add__select">
                <option :value="null">–</option>
                <option v-for="num in vests" :key="num" :value="num">{{ num }}</option>
            </select>
        </div>
        <AppColorButton type="submit" class="app-person-add__submit" color="success" icon="plus">{{
            langText('sessionGroups.add.submit')
        }}</AppColorButton>
    </form>
</template>
