import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { themes } from '../../stories/lac';
import type { Person } from '../sessionTypes';
import AppGroupOffer from './AppGroupOffer.vue';

const people = Array.from(
    { length: 14 },
    (_, index) => ({ id: index + 1, displayName: `Hráč ${index + 1}`, onTurn: index < 2, playing: index === 3 }) as Person,
);

const offer = (list: Person[]) =>
    h({
        setup() {
            const respect = ref(true);
            return () =>
                h('div', { style: { maxInlineSize: '40rem' } }, [
                    h(AppGroupOffer, {
                        people: list,
                        respect: respect.value,
                        'onUpdate:respect': (value: boolean) => (respect.value = value),
                    }),
                ]);
        },
    });

const meta = { title: 'LAC/Nová hra/AppGroupOffer' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Nabidka: Story = { name: 'Nabídka hráčů', render: () => ({ setup: () => () => themes(() => offer(people)) }) };
export const Vsichni: Story = { name: 'Všichni na vestách', render: () => ({ setup: () => () => offer([]) }) };
