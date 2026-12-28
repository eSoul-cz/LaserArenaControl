<script setup lang="ts">
import { computed, nextTick, ref, shallowRef, useId } from 'vue';
import { langText } from '../../../copy';
import '../AppPlayerName/AppPlayerName.css';
import { NAME_MAX, nameKey } from '../sessionTypes';
import './AppTeamSelect.css';

/**
 * A team by its name, its colour beside it: the APG combobox of `AppPlayerName` over the group's teams. Type to filter;
 * a name no team has offers a new team of that name, unless
 * only an `existing` team can be chosen.
 */
const props = defineProps<{ label: string; teams: readonly { id: number; name: string; color: string }[]; existing?: boolean }>();
/** A team's id, the name of a new team, or no team. */
const model = defineModel<number | string | null>({ default: null });

interface Option {
    value: number | string | null;
    text: string;
    color: string | null;
}

const id = useId();
const open = ref(false);
/** What is typed; null while the field shows the choice. */
const typed = ref<string | null>(null);
const active = shallowRef(0);

const chosen = computed(() => props.teams.find((team) => team.id === model.value));
const shown = computed(() => typed.value ?? (typeof model.value === 'string' ? model.value : (chosen.value?.name ?? '')));

const empty = computed(() => (props.existing ? '–' : langText('sessionGroups.team.none')));

const options = computed<Option[]>(() => {
    const text = typed.value?.trim() ?? '';
    const key = nameKey(text);
    const teams = props.teams.filter((team) => !key || nameKey(team.name).includes(key));
    const list: Option[] = teams.map((team) => ({ value: team.id, text: team.name, color: team.color }));
    if (!key) list.unshift({ value: null, text: empty.value, color: null });
    else if (!props.existing && !props.teams.some((team) => nameKey(team.name) === key)) {
        list.push({ value: text, text: langText('sessionGroups.team.newNamed', { name: text }), color: null });
    }
    return list;
});

function close() {
    open.value = false;
    typed.value = null;
}

function pick(option: Option) {
    model.value = option.value;
    close();
}

function onInput(event: Event) {
    typed.value = (event.target as HTMLInputElement).value;
    open.value = true;
    active.value = 0;
}

async function show() {
    if (open.value) return;
    open.value = true;
    active.value = Math.max(
        0,
        options.value.findIndex((option) => option.value === model.value),
    );
    await nextTick();
    document.getElementById(`${id}-${active.value}`)?.scrollIntoView({ block: 'nearest' });
}

async function onKeydown(event: KeyboardEvent) {
    if (event.isComposing || event.ctrlKey || event.altKey || event.metaKey) return;
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        if (!open.value) await show();
        else {
            const count = options.value.length;
            active.value = (active.value + (event.key === 'ArrowDown' ? 1 : -1) + count) % count;
            await nextTick();
            document.getElementById(`${id}-${active.value}`)?.scrollIntoView({ block: 'nearest' });
        }
    } else if (event.key === 'Enter' && open.value) {
        const option = options.value[active.value];
        if (option) pick(option);
    } else if (event.key === 'Escape' && open.value) close();
    else return;
    event.preventDefault();
    event.stopPropagation();
}

/** Leaving with text typed takes the team of that name, or the new one: what was typed is not lost. */
function onBlur() {
    const key = typed.value === null ? '' : nameKey(typed.value);
    if (typed.value !== null) {
        const team = props.teams.find((item) => nameKey(item.name) === key);
        if (team) model.value = team.id;
        else if (!key) model.value = null;
        else if (!props.existing) model.value = typed.value.trim();
    }
    close();
}
</script>

<template>
    <div class="app-player-name app-team-select" :data-open="open || undefined">
        <span class="app-team-select__swatch" :style="{ '--team-color': chosen?.color }" :data-none="!chosen || undefined" aria-hidden="true"></span>
        <input
            type="text"
            class="app-player-name__input"
            role="combobox"
            aria-autocomplete="list"
            autocomplete="off"
            spellcheck="false"
            :maxlength="NAME_MAX"
            :aria-label="label"
            :aria-expanded="open"
            :aria-controls="`${id}-list`"
            :aria-activedescendant="open ? `${id}-${active}` : undefined"
            :value="shown"
            :placeholder="empty"
            @input="onInput"
            @click="show"
            @focus="($event.target as HTMLInputElement).select()"
            @keydown="onKeydown"
            @blur="onBlur"
        />
        <ul v-show="open" :id="`${id}-list`" class="app-player-name__list" role="listbox" :aria-label="label">
            <!-- A press on an option must not take the focus off the field: the list closes with it. -->
            <li
                v-for="(option, index) in options"
                :id="`${id}-${index}`"
                :key="String(option.value)"
                class="app-player-name__option app-team-select__option"
                role="option"
                :aria-selected="index === active"
                @pointerdown.prevent
                @click="pick(option)"
            >
                <span v-if="option.color" class="app-team-select__swatch" :style="{ '--team-color': option.color }" aria-hidden="true"></span>
                {{ option.text }}
            </li>
        </ul>
    </div>
</template>
