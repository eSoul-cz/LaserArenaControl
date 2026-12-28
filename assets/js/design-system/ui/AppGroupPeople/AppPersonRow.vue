<script setup lang="ts">
import { DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuPortal, DropdownMenuRoot, DropdownMenuTrigger } from 'reka-ui';
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import { langText, langTextPlural } from '../../../copy';
import '../AppMenu/AppMenu.css';
import type { Person } from '../sessionTypes';
import { installTooltips } from '../tooltips';
import './AppPersonRow.css';
import AppPersonStars from './AppPersonStars.vue';

/**
 * One person of a group as one joined line: handle, name (a click puts them on a vest and off it), wished vest, stars,
 * pause. The handle's menu does by keyboard and touch what dragging does. A mouse drags from the name or the handle, a
 * finger only from the handle, so that the list scrolls. A customer (the tablet) has no vests to put anybody on: the name
 * opens the person; `noDrag` is a list with nowhere to drop (G-72), without the handle.
 */
const props = withDefaults(
    defineProps<{
        person: Person;
        /** The vest the person is on now. */
        vest?: number | null;
        /** The teams they can be moved to, their own left out. */
        teams?: readonly { id: number; name: string; color: string }[];
        /** A person of a similar name. */
        similar?: { id: number; name: string } | null;
        /** The person's stars on the scale of `maxSkill`. */
        stars: number | null;
        /** The vest numbers of the system. */
        vests: readonly number[];
        maxSkill: number;
        customer?: boolean;
        noDrag?: boolean;
        /** Said first under the name, such as the person's team. */
        note?: string | null;
    }>(),
    { vest: null, teams: () => [], similar: null, customer: false, noDrag: false, note: null },
);

const emit = defineEmits<{
    toggle: [];
    press: [event: PointerEvent];
    move: [team: number | 'none' | 'new'];
    edit: [];
    wish: [vest: number | null];
    stars: [stars: number | null];
    pause: [];
    merge: [into: number];
    distinct: [from: number];
}>();

const meta = computed(() =>
    [
        props.note,
        props.person.playing && langText('sessionGroups.person.playing'),
        props.person.paused && langText('sessionGroups.person.paused'),
        props.person.code && `LaserLiga ${props.person.code}`,
        props.person.free && langText('sessionGroups.person.free'),
        props.person.played > 0 &&
            langTextPlural('sessionGroups.games.one', 'sessionGroups.games.plural', props.person.played, { count: props.person.played }),
    ]
        .filter(Boolean)
        .join(' · '),
);

function press(event: PointerEvent) {
    if (props.noDrag) return;
    const handle = (event.currentTarget as HTMLElement).classList.contains('app-person-row__handle');
    if (handle || event.pointerType === 'mouse') emit('press', event);
}

const open = ref(false);
const root = shallowRef<HTMLElement>();
const portal = shallowRef<string | HTMLElement>('body');
// As `AppMenu`: inside a modal dialog the menu belongs to it, and Esc closes the menu only.
function onEscape(event: KeyboardEvent) {
    if (event.key !== 'Escape') return;
    event.preventDefault();
    event.stopPropagation();
    open.value = false;
}
watch(open, (isOpen) => {
    if (isOpen) {
        portal.value = root.value?.closest('dialog') ?? 'body';
        window.addEventListener('keydown', onEscape, true);
    } else window.removeEventListener('keydown', onEscape, true);
});
onBeforeUnmount(() => window.removeEventListener('keydown', onEscape, true));

installTooltips();
</script>

<template>
    <li ref="root" class="app-person-row" :data-person="person.id" :data-paused="person.paused || undefined" :data-on="vest !== null || undefined">
        <div class="app-person-row__line">
            <DropdownMenuRoot v-if="!noDrag" v-model:open="open" :modal="false">
                <DropdownMenuTrigger as-child>
                    <button
                        type="button"
                        class="app-person-row__handle"
                        :aria-label="langText('sessionGroups.person.handle', { name: person.displayName })"
                        :data-tooltip="langText('sessionGroups.person.handleHint')"
                        @pointerdown="press"
                        @contextmenu.prevent
                    >
                        <i class="fa-solid fa-grip-lines" aria-hidden="true"></i>
                    </button>
                </DropdownMenuTrigger>
                <DropdownMenuPortal :to="portal">
                    <DropdownMenuContent class="app-menu" align="start" :side-offset="4" :collision-padding="8" loop>
                        <DropdownMenuItem v-if="!customer" class="app-menu__item" @select="emit('toggle')">{{
                            vest === null ? langText('sessionGroups.person.toVest') : langText('sessionGroups.person.offVest', { vest: String(vest) })
                        }}</DropdownMenuItem>
                        <DropdownMenuItem class="app-menu__item" @select="emit('edit')">{{ langText('sessionGroups.person.edit') }}</DropdownMenuItem>
                        <DropdownMenuLabel class="app-person-row__menu-label">{{ langText('sessionGroups.person.moveTo') }}</DropdownMenuLabel>
                        <DropdownMenuItem v-for="team in teams" :key="team.id" class="app-menu__item" @select="emit('move', team.id)">
                            <span class="app-person-row__swatch" :style="{ '--team-color': team.color }" aria-hidden="true"></span>
                            {{ team.name }}
                        </DropdownMenuItem>
                        <DropdownMenuItem v-if="person.teamId !== null" class="app-menu__item" @select="emit('move', 'none')">{{
                            langText('sessionGroups.team.none')
                        }}</DropdownMenuItem>
                        <DropdownMenuItem class="app-menu__item" @select="emit('move', 'new')">{{
                            langText('sessionGroups.team.new')
                        }}</DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenuPortal>
            </DropdownMenuRoot>
            <button
                type="button"
                class="app-person-row__name"
                :aria-pressed="customer ? undefined : vest !== null"
                :aria-haspopup="customer ? 'dialog' : undefined"
                @pointerdown="press"
                @click="customer ? emit('edit') : emit('toggle')"
            >
                <span class="app-person-row__who" :data-registered="person.code !== null || undefined">{{ person.displayName }}</span>
                <span v-if="meta" class="app-person-row__meta">{{ meta }}</span>
                <span v-if="vest !== null" class="app-person-row__vest">{{ langText('sessionGroups.person.onVest', { vest: String(vest) }) }}</span>
            </button>
            <button
                v-if="!customer"
                type="button"
                class="app-person-row__rename"
                :aria-label="langText('sessionGroups.person.rename', { name: person.displayName })"
                :data-tooltip="langText('sessionGroups.person.renameHint')"
                @click="emit('edit')"
            >
                <i class="fa-solid fa-edit" aria-hidden="true"></i>
            </button>
            <span class="app-person-row__wish" :data-set="person.preferredVest !== null || undefined">
                <span class="app-person-row__wish-value" aria-hidden="true">
                    <i class="fa-solid fa-heart"></i><span class="app-person-row__vest-icon"></span>{{ person.preferredVest ?? '–' }}
                </span>
                <select
                    class="app-person-row__wish-select"
                    :value="person.preferredVest ?? ''"
                    :aria-label="langText('sessionGroups.person.wish', { name: person.displayName })"
                    :data-tooltip="langText('sessionGroups.person.wishHint')"
                    @change="emit('wish', Number(($event.target as HTMLSelectElement).value) || null)"
                >
                    <option value="">{{ langText('sessionGroups.person.noWish') }}</option>
                    <option v-for="num in vests" :key="num" :value="num">{{ num }}</option>
                </select>
            </span>
            <AppPersonStars :model-value="stars" :name="person.displayName" :max="maxSkill" @update:model-value="emit('stars', $event)" />
            <button
                type="button"
                class="app-person-row__pause"
                :aria-label="
                    person.paused
                        ? langText('sessionGroups.person.resume', { name: person.displayName })
                        : langText('sessionGroups.person.pause', { name: person.displayName })
                "
                :data-tooltip="person.paused ? langText('sessionGroups.pause.resumeHint') : langText('sessionGroups.pause.hint')"
                @click="emit('pause')"
            >
                <i class="fa-solid" :class="person.paused ? 'fa-play' : 'fa-pause'" aria-hidden="true"></i>
            </button>
        </div>
        <p v-if="similar" class="app-person-row__similar">
            {{ langText('sessionGroups.person.similar', { name: similar.name }) }}
            <button type="button" class="app-person-row__link" @click="emit('merge', similar.id)">
                {{ langText('sessionGroups.person.merge', { name: person.displayName, into: similar.name }) }}
            </button>
            <button type="button" class="app-person-row__link" @click="emit('distinct', similar.id)">
                {{ langText('sessionGroups.person.two') }}
            </button>
        </p>
    </li>
</template>
