<script setup lang="ts">
import { langText, langTextPlural } from '@/copy';
import {
    activeTeams,
    announce,
    AppColorButton,
    AppModal,
    AppPayTable,
    AppTextField,
    nameKey,
    type PayRow,
    type Person,
    type SessionGroup,
    type TeamDef,
} from '@/design-system';
import { HttpError } from '@/utils/http';
import { computed, shallowRef, useTemplateRef } from 'vue';
import type { PaymentRequest } from './api';
import './PayPart.css';
import type { GroupStore } from './useGroupStore';

/**
 * "Placení": who paid for which game. Typing a name and Enter pays everything that person owes and waits for the next one;
 * "Zpět" takes the last clicks back.
 */
const props = defineProps<{ group: SessionGroup; store: GroupStore; teams: TeamDef[] }>();
type Refused = { values?: { reason?: string } } | null;
/** How many clicks LAC can take back. */
const KEPT = 20;
/** The tokens of the last payments, newest last; kept while the group is open. */
const undo = defineModel<string[]>('undo', { required: true });

async function pay(data: PaymentRequest) {
    const id = props.group.id;
    const answer = await props.store.write(id, (api) => api.pay(id, data));
    if (answer?.undo) undo.value = [...undo.value, answer.undo].slice(-KEPT);
}
async function back() {
    const token = undo.value.at(-1);
    if (token === undefined) return;
    undo.value = undo.value.slice(0, -1);
    const id = props.group.id;
    await props.store.write(id, async (api) => {
        try {
            return await api.undoPayment(id, token);
        } catch (error) {
            // Gone when LAC does not know the click any more, or the payments changed since it (it takes back all of a
            // click or nothing): after "a game is being saved" or no answer it is still there
            const gone = error instanceof HttpError && (error.status === 422 || (error.body as Refused)?.values?.reason === 'changed');
            if (!gone) undo.value = [...undo.value, token];
            throw error;
        }
    });
}

/** The games the group's people played, the running one too. */
const games = computed(() => {
    const own = new Set(props.group.persons.map((person) => person.id));
    return props.group.gamesPlayed
        .filter((game) => game.state !== 'loaded' && game.players.some((player) => player.personId !== null && own.has(player.personId)))
        .sort((a, b) => a.number - b.number);
});
const paid = computed(() => new Set(props.group.payments.map((payment) => `${payment.personId}:${payment.code}`)));

const rows = computed(() => {
    const teams = activeTeams(props.group);
    return props.group.persons
        .map((person): PayRow => {
            const team = teams.find((item) => item.id === person.teamId);
            return {
                id: person.id,
                name: person.displayName,
                color: team && props.teams.find((item) => item.key === team.color)?.color,
                free: person.free,
                owed: person.owed,
                prepaid: person.prepaid,
                games: new Map(
                    games.value
                        .filter((game) => game.players.some((player) => player.personId === person.id))
                        .map((game) => [game.code, paid.value.has(`${person.id}:${game.code}`)]),
                ),
            };
        })
        .sort((a, b) => a.name.localeCompare(b.name));
});

const columns = computed(() =>
    games.value.map((game) => ({
        code: game.code,
        number: game.number,
        running: game.state === 'playing',
        owing: rows.value.filter((row) => !row.free && row.games.get(game.code) === false).length,
    })),
);

/* "Kdo platí?": the best match first, the arrows choose among the rest. */
const query = shallowRef('');
const at = shallowRef(0);
const matches = computed(() => {
    const key = nameKey(query.value);
    if (!key) return [];
    const rank = (row: PayRow) => {
        const name = nameKey(row.name);
        if (name === key) return 0;
        if (name.startsWith(key)) return 1;
        return name.split(' ').some((word) => word.startsWith(key)) ? 2 : 9;
    };
    return rows.value
        .filter((row) => rank(row) < 9)
        .sort((a, b) => rank(a) - rank(b) || Number(b.owed > 0) - Number(a.owed > 0) || a.name.localeCompare(b.name));
});
const match = computed(() => matches.value[at.value] ?? null);

const games_ = (count: number) => langTextPlural('sessionGroups.games.one', 'sessionGroups.games.plural', count, { count });
const hint = computed(() => {
    if (!query.value.trim()) return langText('sessionGroups.pay.hint');
    const row = match.value;
    if (!row) return langText('sessionGroups.pay.nobody');
    let what = langText('sessionGroups.pay.nothingOwed');
    if (row.free) what = langText('sessionGroups.person.free');
    else if (row.owed) what = langText('sessionGroups.pay.enterPays', { games: games_(row.owed) });
    const more = matches.value.length > 1 ? ` · ${langText('sessionGroups.pay.more', { count: String(matches.value.length) })}` : '';
    return `${row.name}: ${what}${more}`;
});

const field = useTemplateRef<HTMLDivElement>('field');
function onKeydown(event: KeyboardEvent) {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        const count = matches.value.length;
        if (count) at.value = (at.value + (event.key === 'ArrowDown' ? 1 : -1) + count) % count;
    } else if (event.key === 'Enter') {
        event.preventDefault();
        const row = match.value;
        if (!row) return;
        query.value = '';
        at.value = 0;
        if (row.owed && !row.free) void pay({ person: row.id });
        else announce(`${row.name}: ${langText('sessionGroups.pay.nothingOwed')}`);
    }
}

const sections = computed(() => {
    if (query.value.trim()) return [{ title: langText('sessionGroups.pay.found'), rows: matches.value }];
    const all = rows.value;
    return [
        { title: langText('sessionGroups.pay.unpaid'), rows: all.filter((row) => !row.free && row.owed > 0) },
        { title: langText('sessionGroups.pay.paid'), rows: all.filter((row) => !row.free && !row.owed && row.games.size > 0) },
        { title: langText('sessionGroups.pay.freeOnes'), rows: all.filter((row) => row.free) },
        { title: langText('sessionGroups.pay.notPlayed'), rows: all.filter((row) => !row.free && !row.owed && row.games.size === 0) },
    ]
        .filter((section) => section.rows.length)
        .map((section) => ({ ...section, title: `${section.title} (${section.rows.length})` }));
});

/* N games for everybody. */
const everybody = shallowRef<string | null>(null);
function payEverybody() {
    const count = Math.floor(Number(everybody.value));
    if (!(count > 0)) return;
    everybody.value = null;
    void pay({ everybody: count });
}
const typical = (persons: readonly Person[]) => String(Math.max(1, ...persons.filter((person) => !person.free).map((person) => person.played)));
</script>

<template>
    <div class="app-group-pay">
        <div ref="field" class="app-group-pay__bar" @keydown="onKeydown">
            <AppTextField
                :model-value="query"
                :label="langText('sessionGroups.pay.who')"
                :hint="hint"
                autocomplete="off"
                enterkeyhint="done"
                @update:model-value="
                    query = $event;
                    at = 0;
                "
            />
        </div>
        <div class="app-group-pay__actions">
            <AppColorButton outline icon="users" :disabled="!group.persons.length" @click="everybody = typical(group.persons)">{{
                langText('sessionGroups.pay.everybody')
            }}</AppColorButton>
            <AppColorButton outline color="secondary" icon="rotate-left" :disabled="!undo.length" @click="back">{{
                langText('sessionGroups.pay.undo')
            }}</AppColorButton>
        </div>
        <AppPayTable
            v-if="group.persons.length"
            :games="columns"
            :sections="sections"
            :highlight="query.trim() ? (match?.id ?? null) : null"
            @pay="(personId, code, value) => pay({ cells: [{ personId, code, paid: value }] })"
            @pay-all="(person) => pay({ person })"
            @pay-game="(game) => pay({ game })"
        />
        <p v-else class="app-group-pay__empty">{{ langText('sessionGroups.team.noPeople') }}</p>

        <Teleport to="body">
            <AppModal :open="everybody !== null" :title="langText('sessionGroups.pay.everybody')" @update:open="!$event && (everybody = null)">
                <form id="app-pay-everybody" @submit.prevent="payEverybody">
                    <AppTextField
                        :model-value="everybody ?? ''"
                        type="number"
                        min="1"
                        :label="langText('sessionGroups.pay.everybodyCount')"
                        :hint="langText('sessionGroups.pay.everybodyHint')"
                        autofocus
                        @update:model-value="everybody = $event"
                    />
                </form>
                <template #footer>
                    <AppColorButton color="secondary" @click="everybody = null">{{ langText('sessionGroups.cancel') }}</AppColorButton>
                    <AppColorButton type="submit" form="app-pay-everybody" color="success" icon="check">{{
                        langText('sessionGroups.pay.mark')
                    }}</AppColorButton>
                </template>
            </AppModal>
        </Teleport>
    </div>
</template>
