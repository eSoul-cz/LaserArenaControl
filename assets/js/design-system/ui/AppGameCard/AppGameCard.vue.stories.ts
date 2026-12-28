import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { panel, stack, teams, themes } from '../../stories/lac';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppGameCard from './AppGameCard.vue';

const pills = ['Anna', 'Bořek s velmi dlouhou přezdívkou', 'Cyril'].map((name, at) => ({
    name,
    color: teams[at % 2]!.color,
    textColor: teams[at % 2]!.textColor,
}));

const cards = () =>
    panel(
        '37.5rem',
        stack([
            h(AppGameCard, { kind: 'Právě hraje', icon: 'circle-play', tone: 'loaded', title: 'Hra 3', players: pills }),
            h(
                AppGameCard,
                { kind: 'Připraví se · Z týmů', icon: 'clipboard-list', title: 'Draci × Sovy', players: pills },
                {
                    actions: ({ titleId }: { titleId: string }) => [
                        h(AppColorButton, { color: 'success', icon: 'upload', label: 'Na vesty', 'aria-describedby': titleId }),
                        h(AppColorButton, { color: 'danger', icon: 'trash', label: 'Smazat z fronty', 'aria-describedby': titleId }),
                    ],
                },
            ),
        ]),
    );

const meta = { title: 'LAC/Nová hra/AppGameCard' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Karty: Story = { name: 'Karty her', render: () => ({ setup: () => () => themes(cards) }) };
