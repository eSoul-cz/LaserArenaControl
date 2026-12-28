import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { caption, inLanguage, panel, stack, teams, themes } from '../../stories/lac';
import type { Person, SessionTeam } from '../sessionTypes';
import AppPersonAdd from './AppPersonAdd.vue';
import AppPersonRow from './AppPersonRow.vue';
import AppTeamCard from './AppTeamCard.vue';
import AppTeamSelect from './AppTeamSelect.vue';

const person = (id: number, name: string, extra: Partial<Person> = {}): Person => ({
    id,
    name,
    label: null,
    displayName: name,
    code: null,
    stars: null,
    preferredVest: null,
    paused: false,
    free: false,
    teamId: null,
    addedBy: 'staff',
    played: 0,
    queued: 0,
    playing: false,
    averageSkill: null,
    strength: 100,
    onTurn: false,
    round: null,
    last: null,
    owed: 0,
    prepaid: 0,
    similarTo: [],
    ...extra,
});
const people = [
    person(1, 'Anna', { stars: 2, played: 3, preferredVest: 5 }),
    person(2, 'Bořek s dlouhou přezdívkou', { code: '1-ABC12', paused: true }),
    person(3, 'Cyril', { free: true, stars: 6 }),
];
const team: SessionTeam = {
    id: 1,
    name: 'Draci',
    color: 0,
    people: [1, 2, 3],
    paused: false,
    fixed: true,
    retired: false,
    continues: null,
    games: 2,
    strength: 300,
    rated: true,
    sort: 1,
    last: null,
};
const choices = [
    { id: 1, name: 'Draci', color: teams[0]!.color },
    { id: 2, name: 'Sovy', color: teams[1]!.color },
];

const row = (item: Person) =>
    h(AppPersonRow, {
        key: item.id,
        person: item,
        stars: item.stars,
        vest: item.id === 1 ? 5 : null,
        teams: choices.slice(1),
        similar: item.id === 3 ? { id: 1, name: 'Anna' } : null,
        vests: [1, 2, 3, 4, 5, 6, 7, 8],
        maxSkill: 6,
    });

const card = (cardTeam: SessionTeam, members: Person[], adding = false) =>
    h(
        AppTeamCard,
        { team: cardTeam, teams, adding, balance: members.length ? 'stronger' : null },
        {
            default: () => members.map(row),
            add: () => (adding ? h(AppPersonAdd, { card: true, vests: [1, 2, 3, 4, 5, 6, 7, 8], maxSkill: 3 }) : null),
        },
    );

const content = () =>
    panel(
        '42rem',
        stack([
            caption('Přidávací řádek'),
            h(AppPersonAdd, { teams: choices, colours: teams, vests: [1, 2, 3, 4, 5, 6, 7, 8], maxSkill: 3 }),
            caption('Karta týmu'),
            h('ul', { style: { display: 'grid', gap: '1rem', padding: 0, listStyle: 'none', inlineSize: '100%' } }, [
                card(team, people, true),
                card({ ...team, id: 2, name: 'Sovy', color: 1, people: [], games: 0, paused: true }, []),
            ]),
        ]),
    );

const meta = { title: 'LAC/Nová hra/AppGroupPeople' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Zaklad: Story = { name: 'Řádek, karta týmu', render: () => ({ setup: () => () => themes(content) }) };
export const VyberTymu: Story = {
    name: 'Výběr týmu',
    render: () => ({
        setup: () => {
            const value = ref<number | string | null>(null);
            return () =>
                h('div', { style: { inlineSize: '14rem', minBlockSize: '16rem' } }, [
                    h(AppTeamSelect, {
                        label: 'Tým',
                        teams: choices,
                        modelValue: value.value,
                        'onUpdate:modelValue': (next: number | string | null) => (value.value = next),
                    }),
                    h('p', { 'data-value': '' }, JSON.stringify(value.value)),
                ]);
        },
    }),
};
export const Nemecky: Story = { name: 'Německy', render: () => ({ setup: () => () => inLanguage('de_DE', content) }) };
