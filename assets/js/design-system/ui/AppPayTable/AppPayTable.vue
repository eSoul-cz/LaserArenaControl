<script setup lang="ts">
import { computed, useTemplateRef } from 'vue';
import { langText, langTextPlural } from '../../../copy';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import './AppPayTable.css';

/**
 * Who paid for which game: a box per person and game played, a whole game by the column's button, everything of a person
 * by the row's. The arrows move between the boxes.
 */
export interface PayRow {
    id: number;
    name: string;
    color?: string;
    free: boolean;
    owed: number;
    prepaid: number;
    /** Finished games: nobody has paid up before the first one is over. */
    played: number;
    /** By game code: the person played, and whether it is paid. */
    games: ReadonlyMap<string, boolean>;
}

export interface PaySection {
    title: string;
    rows: readonly PayRow[];
}

const props = defineProps<{
    games: readonly { code: string; number: number; running: boolean; owing: number }[];
    sections: readonly PaySection[];
    /** The row the typed name points at. */
    highlight?: number | null;
}>();
const emit = defineEmits<{ pay: [person: number, code: string, paid: boolean]; payAll: [person: number]; payGame: [code: string] }>();

const table = useTemplateRef<HTMLTableElement>('table');
const columns = computed(() => props.games.length + 3);

/** The same column in the next row with a box, or the next box of the row. */
function onKeydown(event: KeyboardEvent) {
    const box = (event.target as HTMLElement).closest<HTMLInputElement>('input[type="checkbox"]');
    if (!box) return;
    const boxes = (selector: string) => [...table.value!.querySelectorAll<HTMLInputElement>(selector)];
    let next: HTMLInputElement | undefined;
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        const column = boxes(`input[data-code="${CSS.escape(box.dataset.code!)}"]`);
        next = column[column.indexOf(box) + (event.key === 'ArrowDown' ? 1 : -1)];
    } else if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
        const row = boxes(`input[data-person="${box.dataset.person}"]`);
        next = row[row.indexOf(box) + (event.key === 'ArrowRight' ? 1 : -1)];
    } else return;
    event.preventDefault();
    next?.focus();
}

/** The box stays as stored until LAC answers: a payment that fails must not look like one that was made. */
function toggle(person: number, code: string, box: HTMLInputElement) {
    const paid = box.checked;
    box.checked = !paid;
    emit('pay', person, code, paid);
}

const owedGames = (count: number) => langTextPlural('sessionGroups.games.one', 'sessionGroups.games.plural', count, { count });
</script>

<template>
    <div class="app-pay-table" tabindex="-1">
        <table ref="table" class="app-pay-table__table" @keydown="onKeydown">
            <caption class="visually-hidden">
                {{
                    langText('sessionGroups.pay.caption')
                }}
            </caption>
            <thead>
                <tr>
                    <th scope="col" class="app-pay-table__name">{{ langText('sessionGroups.pay.name') }}</th>
                    <th v-for="game in games" :key="game.code" scope="col" class="app-pay-table__cell">
                        <AppColorButton
                            size="s"
                            outline
                            color="secondary"
                            :aria-label="langText('sessionGroups.pay.wholeGame', { number: String(game.number), owing: String(game.owing) })"
                            :disabled="!game.owing"
                            @click="emit('payGame', game.code)"
                            >{{ game.number }}</AppColorButton
                        >
                        <span v-if="game.running" class="app-pay-table__note">{{ langText('sessionGroups.pay.running') }}</span>
                    </th>
                    <th scope="col">{{ langText('sessionGroups.pay.owes') }}</th>
                    <th scope="col">
                        <span class="visually-hidden">{{ langText('sessionGroups.pay.actions') }}</span>
                    </th>
                </tr>
            </thead>
            <tbody v-for="section in sections" :key="section.title">
                <tr>
                    <th :colspan="columns" scope="colgroup" class="app-pay-table__section">{{ section.title }}</th>
                </tr>
                <tr
                    v-for="row in section.rows"
                    :key="row.id"
                    :data-person="row.id"
                    :data-highlight="highlight === row.id || undefined"
                    :data-done="(!row.free && !row.owed && row.played > 0) || undefined"
                >
                    <th scope="row" class="app-pay-table__name">
                        <span class="app-pay-table__swatch" :style="row.color ? { '--team-color': row.color } : undefined" aria-hidden="true"></span>
                        {{ row.name }}
                    </th>
                    <td v-for="game in games" :key="game.code" class="app-pay-table__cell">
                        <template v-if="row.games.has(game.code)">
                            <span v-if="row.free" class="app-pay-table__note">{{ langText('sessionGroups.pay.played') }}</span>
                            <label v-else class="app-pay-table__box">
                                <input
                                    type="checkbox"
                                    :checked="row.games.get(game.code)"
                                    :disabled="game.running"
                                    :data-code="game.code"
                                    :data-person="row.id"
                                    :aria-label="langText('sessionGroups.pay.box', { name: row.name, number: String(game.number) })"
                                    @change="toggle(row.id, game.code, $event.target as HTMLInputElement)"
                                />
                            </label>
                        </template>
                    </td>
                    <td class="app-pay-table__owed">
                        <span v-if="row.free" class="app-pay-table__note">{{ langText('sessionGroups.person.free') }}</span>
                        <span v-else-if="row.owed" class="app-pay-table__owes">{{ owedGames(row.owed) }}</span>
                        <span v-else-if="row.played" class="app-pay-table__paid">
                            <i class="fa-solid fa-check" aria-hidden="true"></i> {{ langText('sessionGroups.pay.paid') }}
                        </span>
                        <span v-else class="app-pay-table__note">{{ langText('sessionGroups.pay.unfinished') }}</span>
                        <span v-if="row.prepaid" class="app-pay-table__note">{{
                            langText('sessionGroups.pay.prepaid', { games: owedGames(row.prepaid) })
                        }}</span>
                    </td>
                    <td>
                        <AppColorButton
                            v-if="row.owed && !row.free"
                            size="s"
                            color="success"
                            :aria-label="langText('sessionGroups.pay.allNamed', { name: row.name })"
                            @click="emit('payAll', row.id)"
                            >{{ langText('sessionGroups.pay.all') }}</AppColorButton
                        >
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
