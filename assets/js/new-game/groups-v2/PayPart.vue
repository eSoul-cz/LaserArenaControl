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
import { computed, shallowReactive, shallowRef, useTemplateRef, watch } from 'vue';
import type { PaymentRequest } from './api';
import './PayPart.css';
import type { GroupStore } from './useGroupStore';

/**
 * "Placení": who paid for which game. Typing a name and Enter pays everything that person owes and waits for the next one;
 * "Zpět" takes the last clicks back.
 *
 * Rows and columns keep their places while somebody works here, whatever a payment or another window changes: the unpaid
 * go first only when the part is opened and on the button, newcomers and new games are added at the ends.
 */
const props = withDefaults(defineProps<{ group: SessionGroup; store: GroupStore; teams: TeamDef[]; shown?: boolean }>(), { shown: true });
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

type SectionKey = 'unpaid' | 'paid' | 'freeOnes' | 'notPlayed';
/** Who stands where and in which order the games go, as when the part was opened or sorted. */
interface Layout {
    sections: { key: SectionKey; ids: number[] }[];
    added: number[];
    games: string[];
}
const sectionOf = (row: PayRow): SectionKey => (row.free ? 'freeOnes' : row.owed > 0 ? 'unpaid' : row.played > 0 ? 'paid' : 'notPlayed');
function sorted(): Layout {
    return {
        sections: (['unpaid', 'paid', 'freeOnes', 'notPlayed'] as const)
            .map((key) => ({ key, ids: rows.value.filter((row) => sectionOf(row) === key).map((row) => row.id) }))
            .filter((section) => section.ids.length),
        added: [],
        games: games.value.map((game) => game.code),
    };
}
const layout = shallowRef(sorted());
const listed = () => [...layout.value.sections.flatMap((section) => section.ids), ...layout.value.added];
const places = (value: Layout) => JSON.stringify([value.sections.flatMap((section) => section.ids).concat(value.added), value.games]);
const unsorted = computed(() => places(layout.value) !== places(sorted()));
function sort() {
    layout.value = sorted();
}
watch(
    () => props.shown,
    (shown) => shown && sort(),
);

/** What a row or a column that is gone was called, to keep its place. */
const names = new Map<number, string>();
const numbers = new Map<string, number>();
watch(
    [rows, games],
    () => {
        for (const row of rows.value) names.set(row.id, row.name);
        for (const game of games.value) numbers.set(game.code, game.number);
        const there = new Set(listed());
        const people = rows.value.filter((row) => !there.has(row.id)).map((row) => row.id);
        const codes = games.value.filter((game) => !layout.value.games.includes(game.code)).map((game) => game.code);
        if (people.length || codes.length) {
            layout.value = { ...layout.value, added: [...layout.value.added, ...people], games: [...layout.value.games, ...codes] };
        }
    },
    { immediate: true },
);

const byId = computed(() => new Map(rows.value.map((row) => [row.id, row])));
const rowAt = (id: number): PayRow =>
    byId.value.get(id) ?? { id, name: names.get(id) ?? '', free: false, owed: 0, prepaid: 0, played: 0, games: new Map(), gone: true };

const columns = computed(() =>
    layout.value.games.map((code) => {
        const game = games.value.find((item) => item.code === code);
        return {
            code,
            number: game?.number ?? numbers.get(code) ?? 0,
            running: game?.state === 'playing',
            // A running game is not owed yet: its boxes and its column wait until it is over
            owing: game?.state === 'playing' ? 0 : rows.value.filter((row) => !row.free && row.games.get(code) === false).length,
        };
    }),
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
    const order = listed();
    const late = new Set(layout.value.added);
    return (
        order
            .filter((id) => byId.value.has(id))
            .map(rowAt)
            .filter((row) => rank(row) < 9)
            // The better match, then who still owes, then who was here when the part was opened
            .sort(
                (a, b) =>
                    rank(a) - rank(b) ||
                    Number(sectionOf(b) === 'unpaid') - Number(sectionOf(a) === 'unpaid') ||
                    Number(late.has(a.id)) - Number(late.has(b.id)) ||
                    order.indexOf(a.id) - order.indexOf(b.id),
            )
    );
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

const TITLES = {
    unpaid: () => langText('sessionGroups.pay.unpaid'),
    paid: () => langText('sessionGroups.pay.paid'),
    freeOnes: () => langText('sessionGroups.pay.freeOnes'),
    notPlayed: () => langText('sessionGroups.pay.notPlayed'),
    added: () => langText('sessionGroups.pay.added'),
};
const sections = computed(() => {
    if (query.value.trim()) return [{ key: 'found', title: langText('sessionGroups.pay.found'), rows: matches.value }];
    return [...layout.value.sections, { key: 'added' as const, ids: layout.value.added }]
        .filter((section) => section.ids.length)
        .map(({ key, ids }) => {
            const list = ids.map(rowAt);
            const count = list.filter((row) => (key === 'unpaid' ? row.owed > 0 && !row.free : !row.gone)).length;
            return { key, title: `${TITLES[key]()} (${count})`, rows: list };
        });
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
            <AppColorButton outline color="secondary" icon="sort-down" :disabled="!unsorted" @click="sort">{{
                langText('sessionGroups.pay.sort')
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
