import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { themes } from '../../stories/lac';
import AppTabs from './AppTabs.vue';

const tabs = [
    { id: 'people', label: 'Hráči a týmy' },
    { id: 'games', label: 'Hry' },
    { id: 'pay', label: 'Placení', count: 21, countLabel: '21 nezaplatilo' },
];

const sample = () =>
    h({
        setup() {
            const part = ref('people');
            return () =>
                h(
                    AppTabs,
                    { label: 'Části skupiny', tabs, modelValue: part.value, 'onUpdate:modelValue': (value: string) => (part.value = value) },
                    { default: () => h('p', `Část: ${part.value}`) },
                );
        },
    });

const meta = { title: 'LAC/Nová hra/AppTabs' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Casti: Story = { name: 'Části', render: () => ({ setup: () => () => themes(sample) }) };
