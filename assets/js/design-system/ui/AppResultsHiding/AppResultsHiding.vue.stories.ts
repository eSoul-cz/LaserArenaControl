import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { inLanguage, stack, themes } from '../../stories/lac';
import AppResultsHiding from './AppResultsHiding.vue';
import type { HidingMode, HidingStatus } from './types';

/** 5:00 of the next morning, and half an hour from a fixed evening. */
const five = new Date(2026, 0, 16, 5, 0).getTime() / 1000;
const evening = new Date(2026, 0, 15, 18, 30).getTime() / 1000;

const off: HidingStatus = { hidden: false, lingering: false, mode: null, until: null, remaining: 0 };
const on = (mode: HidingMode, extra: Partial<HidingStatus> = {}): HidingStatus => ({
    hidden: true,
    lingering: false,
    mode,
    until: mode === 'minutes' ? evening : five,
    remaining: 0,
    ...extra,
});

/** One switch that works: what is chosen shows in the strip, and "show" and "announce" take it away. */
const one = (start: HidingStatus = off) =>
    h({
        setup() {
            const status = ref(start);
            return () =>
                h(AppResultsHiding, {
                    status: status.value,
                    onHide: (mode: HidingMode, value: number) => (status.value = on(mode, { remaining: mode === 'games' ? value : 0 })),
                    onShow: () => (status.value = off),
                    onAnnounce: () => (status.value = off),
                });
        },
    });

const meta = { title: 'LAC/Nová hra/AppResultsHiding' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

/** A group that hides its results has its own strip under the gate's switch; after 5:00 while its game is on the gate too. */
export const Skupina: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    h(AppResultsHiding, { status: off, groups: [{ id: 1, name: 'Kubovy narozeniny', until: five }] }),
                    h(AppResultsHiding, { status: off, groups: [{ id: 1, name: 'Kubovy narozeniny', until: null }] }),
                ]),
            ),
    }),
};

export const Vypnuto: Story = { render: () => ({ setup: () => () => themes(() => one()) }) };
export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    one(on('open')),
                    one(on('minutes')),
                    one(on('games', { remaining: 1 })),
                    one(on('games', { remaining: 3 })),
                    one(on('games')),
                    one(on('open', { lingering: true })),
                    inLanguage('en_US', () => one(on('games', { remaining: 3 }))),
                ]),
            ),
    }),
};
