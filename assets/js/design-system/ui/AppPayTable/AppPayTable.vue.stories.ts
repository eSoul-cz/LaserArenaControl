import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { panel, teams, themes } from '../../stories/lac';
import AppPayTable, { type PayRow } from './AppPayTable.vue';

const row = (id: number, name: string, extra: Partial<PayRow> = {}): PayRow => ({
    id,
    name,
    color: teams[id % 2]!.color,
    free: false,
    owed: 2,
    prepaid: 0,
    played: 2,
    games: new Map([
        ['a', false],
        ['b', false],
    ]),
    ...extra,
});
const games = Array.from({ length: 6 }, (_, at) => ({
    code: at < 2 ? 'ab'[at]! : `g${at}`,
    number: at + 1,
    running: at === 5,
    owing: at < 2 ? 2 : 0,
}));

const table = () =>
    h({
        setup() {
            const clicks = ref('');
            return () =>
                panel(
                    '30rem',
                    h('div', [
                        h(AppPayTable, {
                            games,
                            highlight: 1,
                            sections: [
                                { title: 'Nezaplatili (2)', rows: [row(1, 'Anna'), row(2, 'Bořek s velmi dlouhou přezdívkou', { prepaid: 2 })] },
                                {
                                    title: 'Zdarma (1)',
                                    rows: [row(3, 'Paní učitelka', { free: true, owed: 0 })],
                                },
                            ],
                            onPay: (person: number, code: string, paid: boolean) => (clicks.value = `${person} ${code} ${paid}`),
                            onPayGame: (code: string) => (clicks.value = `game ${code}`),
                        }),
                        h('p', { 'data-log': '' }, clicks.value),
                    ]),
                );
        },
    });

const meta = { title: 'LAC/Nová hra/AppPayTable' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Tabulka: Story = { name: 'Tabulka placení', render: () => ({ setup: () => () => themes(table) }) };
