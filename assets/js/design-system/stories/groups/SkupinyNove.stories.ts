import RotationPart from '@/new-game/groups-v2/RotationPart.vue';
import type { VestPeople } from '@/new-game/groups-v2/useVestPeople';
import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { inLanguage, teams, themes } from '../lac';
import SessionGroupsHarness from './SessionGroupsHarness.vue';
import { rankedGroup, storyGroups, turnsGroup } from './storyData';

const page = (open?: number | null, chosen?: number) => () => h(SessionGroupsHarness, { groups: storyGroups(), teams, open, chosen });

/** "Střídání" alone, light and dark beside each other, as wide as the drawer on a tablet. */
const rotation = (size: number, inGame: number) => () =>
    themes(
        () =>
            h(RotationPart, {
                group: turnsGroup(size, inGame),
                // The story loads nothing: the button only has to be there
                people: { loadGame: () => {} } as unknown as VestPeople,
                teams,
                vests: [1, 2, 3, 4, 5, 6, 7, 8, 9, 10],
                busy: false,
                write: () => Promise.resolve(undefined),
                settings: { size: String(inGame), games: '1', fair: 'random', solo: false },
            }),
        '34rem',
    );

const meta = { title: 'LAC/Nová hra/Skupiny (nové)' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Seznam: Story = { name: 'Seznam skupin', render: () => ({ setup: () => page(null) }) };
export const Skupina: Story = { name: 'Skupina: hráči a týmy', render: () => ({ setup: () => page(1) }) };
export const Poradi: Story = {
    name: 'Skupina: pořadí a vyhlášení',
    render: () => ({ setup: () => () => h(SessionGroupsHarness, { groups: [rankedGroup()], teams, open: 1 }) }),
};
export const StridaniVelka: Story = { name: 'Střídání: 30 lidí', render: () => ({ setup: () => rotation(30, 10) }) };
export const StridaniMala: Story = { name: 'Střídání: malá skupina', render: () => ({ setup: () => rotation(5, 2) }) };
export const Vesty: Story = { name: 'Ze skupiny na vesty', render: () => ({ setup: () => page(undefined, 1) }) };
export const Nemecky: Story = {
    name: 'Německy',
    render: () => ({ setup: () => () => themes(() => inLanguage('de_DE', page(undefined, 1))) }),
};
