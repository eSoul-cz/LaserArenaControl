import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { panel, themes } from '../../stories/lac';
import type { SessionGroupSummary } from '../sessionTypes';
import AppGroupIndex from './AppGroupIndex.vue';

const group = (id: number, name: string, extra: Partial<SessionGroupSummary> = {}): SessionGroupSummary => ({
    id,
    name,
    state: 'active',
    people: 12,
    games: 3,
    unpaidPeople: 0,
    playing: false,
    lastActivity: '2026-12-27T10:00:00+01:00',
    resultsHidden: false,
    ...extra,
});

const index = (groups: SessionGroupSummary[]) =>
    h({
        setup() {
            const search = ref('');
            const name = ref('');
            const archive = ref(true);
            return () =>
                panel(
                    '37.5rem',
                    h(AppGroupIndex, {
                        groups,
                        more: groups.length > 0,
                        archived: [group(9, 'Firma Lesní', { state: 'archived', unpaidPeople: 2 })],
                        moreArchived: false,
                        fromForm: true,
                        fromRunning: true,
                        search: search.value,
                        'onUpdate:search': (value: string) => (search.value = value),
                        name: name.value,
                        'onUpdate:name': (value: string) => (name.value = value),
                        archive: archive.value,
                        'onUpdate:archive': (value: boolean) => (archive.value = value),
                    }),
                );
        },
    });

const meta = { title: 'LAC/Nová hra/AppGroupIndex' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Skupiny: Story = {
    name: 'Skupiny',
    render: () => ({
        setup: () => () =>
            themes(() =>
                index([
                    group(1, 'ZŠ Lipová 6.B', { playing: true, unpaidPeople: 21 }),
                    group(2, 'Narozeniny s velmi dlouhým názvem, který se nevejde na řádek', { people: 1, games: 1 }),
                ]),
            ),
    }),
};
export const Prazdne: Story = { name: 'Žádné skupiny', render: () => ({ setup: () => () => index([]) }) };
