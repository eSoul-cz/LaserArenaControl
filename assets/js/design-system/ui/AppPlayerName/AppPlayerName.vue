<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, useId, watch } from 'vue';
import { langText } from '../../../copy';
import { announce } from '../announce';
import type { PlayerRecord } from '../gameTypes';
import type { NameOption } from '../sessionTypes';
import './AppPlayerName.css';

/**
 * A player's name with the suggestions of registered players: the APG combobox with a list under the field.
 *
 * The suggestions come from the parent (`query` asks for them from three characters on, a moment after the typing). In the open list:
 * the arrows move, Enter takes the marked one, Esc and Tab close it. With the list closed the field has today's shortcuts, which only
 * emit: ↑ and ↓ change the stars, Ctrl+1 to 9 the team, Ctrl+S toggles VIP, Ctrl+Backspace or Delete clears the row.
 *
 * With `people`, the chosen group's, they stand first in the list, which then opens from the first character on.
 */
const props = withDefaults(
    defineProps<{
        modelValue: string;
        suggestions?: PlayerRecord[];
        /** A registered player: the name is bold. */
        registered?: boolean;
        label: string;
        invalid?: boolean;
        describedBy?: string;
        /** Today's Tab order: the names by vest number before the other controls. */
        tabindex?: number;
        maxlength?: number;
        /**
         * With session groups: a name is never cut without a word. Typing stops at `maxlength` with a hint; what is pasted or
         * brought in longer stays whole and is marked, to be shortened. A registered player's nickname is never marked.
         */
        softLimit?: boolean;
        /** Enter keeps what was typed: a suggestion is taken only once the arrows or a click marked it. */
        keepTyped?: boolean;
        /** The people of the chosen group who fit what is typed; not set without a group. */
        people?: readonly NameOption[];
    }>(),
    {
        suggestions: () => [],
        registered: false,
        invalid: false,
        describedBy: undefined,
        tabindex: undefined,
        maxlength: 12,
        softLimit: false,
        keepTyped: false,
        people: undefined,
    },
);
const emit = defineEmits<{
    'update:modelValue': [value: string];
    query: [text: string];
    pick: [suggestion: PlayerRecord];
    pickPerson: [id: number];
    /** What was typed stays the name: Enter, or the field is left. */
    commit: [];
    skill: [step: 1 | -1];
    team: [position: number];
    toggleVip: [];
    clear: [];
    /** Enter with no suggestion marked. */
    enter: [];
}>();

const MIN_CHARS = 3;
const DEBOUNCE_MS = 100;
const id = useId();
const focused = ref(false);
/** Esc, a pick or leaving the field close the list until the next typing. */
const dismissed = ref(true);
const active = shallowRef(-1);
const offered = computed(() => props.people ?? []);
// A list with people is open below three characters: the registered players of an earlier query must not be in it then.
const registeredOffered = computed(() => (props.people === undefined || props.modelValue.trim().length >= MIN_CHARS ? props.suggestions : []));
const count = computed(() => offered.value.length + registeredOffered.value.length);
const open = computed(() => focused.value && !dismissed.value && count.value > 0);
// The first is marked as the list arrives, so that Enter takes it, as on today's page. With `keepTyped` an answer marks
// nothing, and what the arrows marked stays marked.
watch(
    () => props.suggestions,
    (suggestions, before) => {
        if (!props.keepTyped) active.value = suggestions.length ? 0 : -1;
        else if (active.value >= offered.value.length) {
            // A registered player: at their new place in the list
            const code = before[active.value - offered.value.length]?.code;
            const at = suggestions.findIndex((suggestion) => suggestion.code === code);
            active.value = at < 0 ? -1 : offered.value.length + at;
        }
    },
);
watch(
    () => offered.value.map((person) => person.id).join(),
    () => (active.value = -1),
);

let timer: ReturnType<typeof setTimeout> | undefined;
onBeforeUnmount(() => clearTimeout(timer));

const over = computed(() => props.softLimit && !props.registered && props.modelValue.length > props.maxlength);
/** What stands above the field while it is typed in: the limit is reached, or the name is past it. */
const limit = computed(() => {
    if (!props.softLimit || props.registered || !focused.value || props.modelValue.length < props.maxlength) return '';
    return over.value
        ? langText('setup.name.tooLong', { count: String(props.modelValue.length), max: String(props.maxlength) })
        : langText('setup.name.limit', { max: String(props.maxlength) });
});
watch(limit, (text) => text && announce(text));

/** Typing stops at the limit; a paste or a drop goes in whole and is marked. */
function onBeforeInput(event: InputEvent) {
    if (!props.softLimit || event.inputType !== 'insertText') return;
    const input = event.target as HTMLInputElement;
    const selected = (input.selectionEnd ?? 0) - (input.selectionStart ?? 0);
    if (input.value.length - selected + (event.data?.length ?? 0) > props.maxlength) {
        event.preventDefault();
        announce(langText('setup.name.limit', { max: String(props.maxlength) }));
    }
}

/** An Android keyboard composes a word, which no `beforeinput` can stop: what it wrote past the limit goes after it. */
let composedFrom = 0;
const onCompositionStart = (event: CompositionEvent) => (composedFrom = (event.target as HTMLInputElement).value.length);
function onCompositionEnd(event: CompositionEvent) {
    const input = event.target as HTMLInputElement;
    // A longer paste stays whole: only what the composition added goes
    const keep = Math.max(props.maxlength, composedFrom);
    if (!props.softLimit || input.value.length <= keep) return;
    input.value = input.value.slice(0, keep);
    announce(langText('setup.name.limit', { max: String(props.maxlength) }));
    emit('update:modelValue', input.value);
}

function onInput(event: Event) {
    const value = (event.target as HTMLInputElement).value;
    emit('update:modelValue', value);
    dismissed.value = false;
    active.value = -1;
    clearTimeout(timer);
    const text = value.trim();
    if (text.length < MIN_CHARS) dismissed.value = props.people === undefined || text === '';
    else timer = setTimeout(() => emit('query', text), DEBOUNCE_MS);
}

function close() {
    clearTimeout(timer);
    dismissed.value = true;
    active.value = -1;
}

/** The option at this place of the list: the group's people first. */
function pick(index: number) {
    close();
    const person = offered.value[index];
    if (person) emit('pickPerson', person.id);
    else emit('pick', registeredOffered.value[index - offered.value.length]!);
}

async function move(step: 1 | -1) {
    const length = count.value;
    active.value = active.value < 0 && step < 0 ? length - 1 : (active.value + step + length) % length;
    await nextTick();
    document.getElementById(`${id}-${active.value}`)?.scrollIntoView({ block: 'nearest' });
}

function onKeydown(event: KeyboardEvent) {
    if (event.isComposing) return;
    if (event.key === 'Enter') {
        // Never the page's: with a list it takes the marked suggestion, without one it does nothing.
        if (!(event.ctrlKey || event.altKey || event.metaKey || event.shiftKey)) {
            if (open.value && active.value >= 0) pick(active.value);
            else {
                // The answer to what was typed must not open over the next name.
                if (props.keepTyped) close();
                emit('commit');
                emit('enter');
            }
        }
    } else if (event.ctrlKey) {
        const digit = /^Digit([1-9])$/.exec(event.code);
        if (digit) emit('team', Number(digit[1]));
        else if (event.code === 'KeyS') emit('toggleVip');
        else if (event.code === 'Backspace' || event.code === 'Delete') {
            close();
            emit('clear');
        } else return;
    } else if (event.altKey || event.metaKey || event.shiftKey) return;
    else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        const step = event.key === 'ArrowDown' ? 1 : -1;
        if (open.value) void move(step);
        // Today's keys: up raises the stars.
        else emit('skill', step === 1 ? -1 : 1);
    } else if (event.key === 'Escape' && open.value) close();
    else return;
    event.preventDefault();
    // The page's own shortcuts must not see a key the field used.
    event.stopPropagation();
}

function onBlur() {
    focused.value = false;
    close();
    emit('commit');
}
</script>

<template>
    <div class="app-player-name" :data-open="open || undefined" :data-over="over || undefined">
        <input
            type="text"
            class="app-player-name__input"
            role="combobox"
            aria-autocomplete="list"
            autocomplete="off"
            autocorrect="off"
            autocapitalize="none"
            spellcheck="false"
            :maxlength="softLimit ? undefined : maxlength"
            :aria-expanded="open"
            :aria-controls="`${id}-list`"
            :aria-activedescendant="open && active >= 0 ? `${id}-${active}` : undefined"
            :aria-label="label"
            :aria-invalid="invalid || over ? 'true' : undefined"
            :aria-describedby="describedBy"
            :tabindex="tabindex"
            :data-registered="registered || undefined"
            :value="modelValue"
            @beforeinput="onBeforeInput"
            @input="onInput"
            @compositionstart="onCompositionStart"
            @compositionend="onCompositionEnd"
            @keydown="onKeydown"
            @focus="focused = true"
            @blur="onBlur"
        />
        <span v-if="over" class="app-player-name__over" aria-hidden="true">{{ modelValue.length }}/{{ maxlength }}</span>
        <span v-if="$slots.sign" class="app-player-name__sign"><slot name="sign" /></span>
        <span v-if="limit" class="app-player-name__limit" aria-hidden="true">{{ limit }}</span>
        <ul v-show="open" :id="`${id}-list`" class="app-player-name__list" role="listbox" :aria-label="langText('setup.suggestions')">
            <!-- A press on an option must not take the focus off the field: the list closes with it. -->
            <li
                v-for="(person, index) in offered"
                :id="`${id}-${index}`"
                :key="person.id"
                class="app-player-name__option"
                role="option"
                :aria-selected="index === active"
                @mousedown.prevent
                @click="pick(index)"
            >
                {{ person.name }} <span class="app-player-name__note">{{ person.note }}</span>
            </li>
            <li
                v-for="(suggestion, index) in registeredOffered"
                :id="`${id}-${offered.length + index}`"
                :key="suggestion.code"
                class="app-player-name__option"
                role="option"
                :aria-selected="offered.length + index === active"
                @mousedown.prevent
                @click="pick(offered.length + index)"
            >
                {{ suggestion.noCode ? suggestion.nickname : `${suggestion.code}: ${suggestion.nickname}` }}
                <span v-if="suggestion.hint" class="app-player-name__note">{{ suggestion.hint }}</span>
            </li>
        </ul>
    </div>
</template>
