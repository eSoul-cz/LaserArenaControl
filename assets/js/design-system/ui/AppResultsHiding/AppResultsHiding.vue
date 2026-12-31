<script setup lang="ts">
import { computed, nextTick, ref, useId, useTemplateRef, watch } from 'vue';
import { langText, langTextPlural } from '../../../copy';
import { announce as say } from '../announce';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppModal from '../AppModal/AppModal.vue';
import AppNotice from '../AppNotice/AppNotice.vue';
import AppTextField from '../AppTextField/AppTextField.vue';
import './AppResultsHiding.css';
import type { HidingMode, HidingStatus } from './types';

/**
 * The gate's switch to hide results, on the new game page. Off: one button that asks how long. On: a strip that says
 * until when, with the buttons to show the results again or to announce them on the gate. A group of the page that
 * hides its own results has a strip of its own here, which says until when, with the button to show them again (G-37).
 */
const props = defineProps<{
    /** Null until LAC answered. */
    status: HidingStatus | null;
    /** A change is being sent. */
    busy?: boolean;
    /**
     * The groups chosen or playing that hide their results, with the unix time when that ends by itself; null: it has
     * ended and the gate still hides the group's last game.
     */
    groups?: readonly { id: number; name: string; until: number | null }[];
}>();
const emit = defineEmits<{
    hide: [mode: HidingMode, value: number];
    show: [];
    announce: [];
    showGroup: [id: number];
}>();

const open = ref(false);
const games = ref('2');
const minutes = ref('30');
const gamesCount = computed(() => clamp(games.value, 50));
const minutesCount = computed(() => clamp(minutes.value, 1440));
const formId = useId();

function clamp(value: string, max: number): number {
    const number = Math.round(Number(value));
    return Number.isFinite(number) && number >= 1 ? Math.min(number, max) : 1;
}

// Set by a press in this component: only after one is the focus moved.
let acted = false;

function choose(mode: HidingMode, value = 0): void {
    acted = true;
    open.value = false;
    emit('hide', mode, value);
}

const clock = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { hour: 'numeric', minute: '2-digit' });
const time = computed(() => (props.status?.until == null ? '' : clock.format(props.status.until * 1000)));

const title = computed(() => (props.status?.lingering ? langText('setup.hiding.lingeringTitle') : langText('setup.hiding.onTitle')));
const detail = computed(() => {
    const status = props.status;
    if (!status) return '';
    if (status.lingering) return langText('setup.hiding.lingering');
    if (status.mode === 'open') return langText('setup.hiding.untilOff', { time: time.value });
    if (status.mode === 'minutes') return langText('setup.hiding.untilTime', { time: time.value });
    if (status.remaining === 0) return langText('setup.hiding.lastGame', { time: time.value });
    return langTextPlural('setup.hiding.remaining.one', 'setup.hiding.remaining.plural', status.remaining, {
        count: status.remaining,
        time: time.value,
    });
});

function act(event: 'show' | 'announce'): void {
    acted = true;
    if (event === 'show') emit('show');
    else emit('announce');
}

/** The group's strip was pressed here: its focus is given back when the strip goes. */
let actedGroup = false;
function showGroup(id: number): void {
    actedGroup = true;
    emit('showGroup', id);
}

const root = useTemplateRef<HTMLElement>('root');
// The button that was pressed goes with its state: the focus would fall to the page, where Enter loads the game.
watch(
    () => props.status?.hidden,
    async (hidden, was) => {
        // It ended by itself or another window set it: Enter must keep doing what the staff meant it to.
        const own = acted;
        acted = false;
        if (was === undefined) return;
        const focused = root.value?.contains(document.activeElement) || document.activeElement === document.body;
        if (!hidden) say(langText('setup.hiding.shown'));
        await nextTick();
        if (focused && own) root.value?.querySelector<HTMLButtonElement>('[data-focus]')?.focus();
    },
);

// As the gate's own strip: the pressed button goes, and Enter on the page would load the game.
watch(
    () => props.groups?.length ?? 0,
    async (count, was) => {
        if (count >= was || !actedGroup) return;
        actedGroup = false;
        say(langText('setup.hiding.shown'));
        await nextTick();
        if (document.activeElement === document.body) root.value?.querySelector<HTMLButtonElement>('[data-focus]')?.focus();
    },
);

// An action that changed nothing (nothing to announce, a failed request) moves no focus later.
watch(
    () => props.busy,
    async (busy) => {
        if (busy) return;
        await nextTick();
        acted = false;
    },
);
</script>

<template>
    <div ref="root" class="app-results-hiding" :data-groups="groups?.length ? true : undefined">
        <AppNotice v-if="status?.hidden" :title="title" class="app-results-hiding__strip">
            <p class="app-results-hiding__detail">{{ detail }}</p>
            <template #actions>
                <AppColorButton color="warning" icon="eye" data-focus :disabled="busy" @click="act('show')">
                    {{ langText('setup.hiding.show') }}
                </AppColorButton>
                <AppColorButton color="primary" icon="ranking-star" :disabled="busy" @click="act('announce')">
                    {{ langText('setup.hiding.announce') }}
                </AppColorButton>
                <AppColorButton color="secondary" outline :disabled="busy" @click="open = true">
                    {{ langText('setup.hiding.change') }}
                </AppColorButton>
            </template>
        </AppNotice>
        <AppColorButton v-else color="secondary" outline icon="eye-slash" data-focus :disabled="busy || !status" @click="open = true">
            {{ langText('setup.hiding.button') }}
        </AppColorButton>
        <AppNotice
            v-for="group in groups"
            :key="group.id"
            :title="group.until === null ? langText('setup.hiding.lingeringTitle') : langText('setup.hiding.groupTitle', { group: group.name })"
            class="app-results-hiding__strip"
        >
            <p class="app-results-hiding__detail">
                {{
                    group.until === null
                        ? langText('setup.hiding.lingering')
                        : langText('setup.hiding.untilOff', { time: clock.format(group.until * 1000) })
                }}
            </p>
            <template #actions>
                <AppColorButton
                    color="warning"
                    icon="eye"
                    :aria-label="langText('setup.hiding.showGroup', { group: group.name })"
                    @click="showGroup(group.id)"
                >
                    {{ langText('setup.hiding.show') }}
                </AppColorButton>
            </template>
        </AppNotice>

        <AppModal v-model:open="open" :title="langText('setup.hiding.dialogTitle')">
            <div class="app-results-hiding__choices">
                <AppColorButton color="primary" size="l" @click="choose('open')">{{ langText('setup.hiding.open') }}</AppColorButton>
                <AppColorButton color="primary" size="l" @click="choose('games', 1)">{{ langText('setup.hiding.next') }}</AppColorButton>
                <form :id="`${formId}-games`" class="app-results-hiding__row" @submit.prevent="choose('games', gamesCount)">
                    <AppTextField v-model="games" type="number" min="1" max="50" inputmode="numeric" :label="langText('setup.hiding.gamesLabel')" />
                    <AppColorButton color="primary" size="l" type="submit">
                        {{ langTextPlural('setup.hiding.games.one', 'setup.hiding.games.plural', gamesCount, { count: gamesCount }) }}
                    </AppColorButton>
                </form>
                <form :id="`${formId}-minutes`" class="app-results-hiding__row" @submit.prevent="choose('minutes', minutesCount)">
                    <AppTextField
                        v-model="minutes"
                        type="number"
                        min="1"
                        max="1440"
                        inputmode="numeric"
                        :label="langText('setup.hiding.minutesLabel')"
                    />
                    <AppColorButton color="primary" size="l" type="submit">
                        {{ langTextPlural('setup.hiding.minutes.one', 'setup.hiding.minutes.plural', minutesCount, { count: minutesCount }) }}
                    </AppColorButton>
                </form>
            </div>
            <p class="app-results-hiding__note">{{ langText('setup.hiding.note') }}</p>
        </AppModal>
    </div>
</template>
