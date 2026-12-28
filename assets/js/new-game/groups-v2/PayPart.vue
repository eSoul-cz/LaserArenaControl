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
import { computed, shallowReactive, shallowRef, useTemplateRef } from 'vue';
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

/** What each of those payments did, said at "Zpět". */
const done = shallowReactive(new Map<string, string>());
/** Payments not answered yet: "Zpět" already belongs to them. */
const sending = shallowRef(0);
/** The payment asked for last, while it is on its way and no "Zpět" means it yet. */
let sent: { failed: boolean } | null = null;

const state = (payments: SessionGroup['payments']) =>
    payments
        .map((payment) => `${payment.personId}:${payment.code}`)
        .sort()
        .join();

// A payment's token is added, and "Zpět"'s is taken, in the store's turn: each sees what the one before it left
async function pay(data: PaymentRequest, what: string) {
    const id = props.group.id;
    const click = { failed: false };
    sent = click;
    sending.value++;
    await props.store.write(id, async (api) => {
        const before = state((props.store.get(id) ?? props.group).payments);
        try {
            const answer = await api.pay(id, data);
            // A click that changed nothing (a second "Zaplatil vše") is no step to take back
            if (answer.undo && state(answer.payments) !== before) {
                undo.value = [...undo.value, answer.undo].slice(-KEPT);
                done.set(answer.undo, what);
                announce(what);
            }
            return answer;
        } catch (error) {
            click.failed = true;
            throw error;
        }
    });
    sending.value--;
    if (sent === click) sent = null;
}
async function back() {
    // "Zpět" means the payment asked for last: when that one fails, there is nothing to take back
    const meant = sent;
    sent = null;
    const id = props.group.id;
    await props.store.write(id, async (api) => {
        const token = meant?.failed ? undefined : undo.value.at(-1);
        if (token === undefined) return undefined;
        undo.value = undo.value.slice(0, -1);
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
const lastDone = computed(() => (sending.value ? '' : (done.get(undo.value.at(-1) ?? '') ?? '')));

const paidWhat = (what: string) => langText('sessionGroups.pay.paidWhat', { what });
const nameOf = (person: number) => props.group.persons.find((item) => item.id === person)?.displayName ?? '';
const numberOf = (code: string) => String(props.group.gamesPlayed.find((game) => game.code === code)?.number ?? '');
const payPerson = (person: number) => pay({ person }, paidWhat(nameOf(person)));
const payGame = (game: string) => pay({ game }, paidWhat(langText('sessionGroups.play.number', { number: numberOf(game) })));
function payBox(personId: number, code: string, paid: boolean) {
    const what = langText('sessionGroups.pay.box', { name: nameOf(personId), number: numberOf(code) });
    void pay({ cells: [{ personId, code, paid }] }, paid ? paidWhat(what) : langText('sessionGroups.pay.unpaidWhat', { what }));
}

/** The games the group's people played, the running one too. */
const games = computed(() => {
    const own = new Set(props.group.persons.map((person) => person.id));
    return props.group.gamesPlayed
        .filter((game) => game.state !== 'loaded' && game.players.some((player) => player.personId !== null && own.has(player.personId)))
        .sort((a, b) => a.number - b.number);
});
const paid = computed(() => new Set(props.group.payments.map((payment) => `${payment.personId}:${payment.code}`)));

/** Payments of a game that is only loaded: its column is not there yet, the row counts them as paid ahead. */
const ahead = computed(() => {
    const loaded = new Set(props.group.gamesPlayed.flatMap((game) => (game.state === 'loaded' ? [game.code] : [])));
    const counts = new Map<number, number>();
    for (const { personId, code } of props.group.payments) {
        if (code !== null && loaded.has(code)) counts.set(personId, (counts.get(personId) ?? 0) + 1);
    }
    return counts;
});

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
                prepaid: person.prepaid + (ahead.value.get(person.id) ?? 0),
                played: person.played,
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
        // A running game is not owed yet: its boxes and its column wait until it is over
        owing: game.state === 'playing' ? 0 : rows.value.filter((row) => !row.free && row.games.get(game.code) === false).length,
    })),
);

/* "Kdo platí?": the best match first, the arrows choose among the rest. */
const query = shallowRef('');
/** Who Enter pays: the one the hint names, whoever arrives meanwhile. */
const picked = shallowRef<number | null>(null);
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
const match = computed(() => matches.value.find((row) => row.id === picked.value) ?? matches.value[0] ?? null);
function type(value: string) {
    query.value = value;
    picked.value = null;
    picked.value = match.value?.id ?? null;
}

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
        const at = matches.value.findIndex((row) => row.id === match.value?.id);
        if (count) picked.value = matches.value[(at + (event.key === 'ArrowDown' ? 1 : -1) + count) % count]!.id;
    } else if (event.key === 'Enter') {
        event.preventDefault();
        const row = match.value;
        if (!row) return;
        type('');
        if (row.owed && !row.free) void payPerson(row.id);
        else announce(`${row.name}: ${langText('sessionGroups.pay.nothingOwed')}`);
    }
}

const sections = computed(() => {
    if (query.value.trim()) return [{ title: langText('sessionGroups.pay.found'), rows: matches.value }];
    const all = rows.value;
    return [
        { title: langText('sessionGroups.pay.unpaid'), rows: all.filter((row) => !row.free && row.owed > 0) },
        { title: langText('sessionGroups.pay.paid'), rows: all.filter((row) => !row.free && !row.owed && row.played > 0) },
        { title: langText('sessionGroups.pay.freeOnes'), rows: all.filter((row) => row.free) },
        { title: langText('sessionGroups.pay.notPlayed'), rows: all.filter((row) => !row.free && !row.owed && !row.played) },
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
    void pay({ everybody: count }, paidWhat(langText('sessionGroups.pay.everybodyWhat', { games: games_(count) })));
}
/** Three games, fewer when nobody has played that many: the most anybody played is rarely what everybody paid for. */
const typical = (persons: readonly Person[]) =>
    String(Math.min(3, Math.max(1, ...persons.filter((person) => !person.free).map((person) => person.played))));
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
                @update:model-value="type"
            />
        </div>
        <div class="app-group-pay__actions">
            <AppColorButton outline icon="users" :disabled="!group.persons.length" @click="everybody = typical(group.persons)">{{
                langText('sessionGroups.pay.everybody')
            }}</AppColorButton>
            <AppColorButton outline color="secondary" icon="rotate-left" :disabled="!undo.length && !sending" @click="back">{{
                langText('sessionGroups.pay.undo')
            }}</AppColorButton>
        </div>
        <p class="app-group-pay__last">{{ lastDone }}</p>
        <AppPayTable
            v-if="group.persons.length"
            :games="columns"
            :sections="sections"
            :highlight="query.trim() ? (match?.id ?? null) : null"
            @pay="payBox"
            @pay-all="payPerson"
            @pay-game="payGame"
        />
        <p v-else class="app-group-pay__empty">{{ langText('sessionGroups.team.noPeople') }}</p>

        <Teleport to="body">
            <AppModal :open="everybody !== null" :title="langText('sessionGroups.pay.everybody')" @update:open="!$event && (everybody = null)">
                <form id="app-pay-everybody" @submit.prevent="payEverybody">
                    <AppTextField
                        :model-value="everybody ?? ''"
                        type="number"
                        min="1"
                        max="100"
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
