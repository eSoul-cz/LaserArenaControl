import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { inLanguage, teams, themes } from '../lac';
import SessionGroupsHarness from './SessionGroupsHarness.vue';
import { rankedGroup, storyGroups } from './storyData';

const page = (open?: number | null, chosen?: number) => () => h(SessionGroupsHarness, { groups: storyGroups(), teams, open, chosen });

const meta = { title: 'LAC/Nová hra/Skupiny (nové)' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Seznam: Story = { name: 'Seznam skupin', render: () => ({ setup: () => page(null) }) };
export const Skupina: Story = { name: 'Skupina: hráči a týmy', render: () => ({ setup: () => page(1) }) };
export const Poradi: Story = {
    name: 'Skupina: pořadí a vyhlášení',
    render: () => ({ setup: () => () => h(SessionGroupsHarness, { groups: [rankedGroup()], teams, open: 1 }) }),
};
export const Vesty: Story = { name: 'Ze skupiny na vesty', render: () => ({ setup: () => page(undefined, 1) }) };
export const Nemecky: Story = {
    name: 'Německy',
    render: () => ({ setup: () => () => themes(() => inLanguage('de_DE', page(undefined, 1))) }),
};
