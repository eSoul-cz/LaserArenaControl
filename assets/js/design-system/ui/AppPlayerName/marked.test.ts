// @vitest-environment happy-dom
import { expect, test } from 'vitest';
import { createApp, h, nextTick, reactive } from 'vue';

import { loadTexts } from '../../../copy';

import type { PlayerRecord } from '../gameTypes';
import AppPlayerName from './AppPlayerName.vue';

const honza: PlayerRecord = { nickname: 'Honza', code: '9-TST01', rank: 100 };
const honzik: PlayerRecord = { nickname: 'Honzík', code: '9-TST02', rank: 100 };

test('what the arrows marked stays marked when an answer to the search arrives later', async () => {
    await loadTexts(['setup', 'game']);
    const state = reactive({ suggestions: [honza] });
    const picked: PlayerRecord[] = [];
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({
        render: () =>
            h(AppPlayerName, {
                modelValue: 'Hon',
                label: 'Jméno',
                keepTyped: true,
                suggestions: state.suggestions,
                onPick: (record: PlayerRecord) => picked.push(record),
            }),
    });
    app.mount(host);
    const input = host.querySelector('input')!;
    const press = (key: string) => input.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }));
    input.focus();
    input.dispatchEvent(new Event('input', { bubbles: true }));
    press('ArrowDown');

    state.suggestions = [honzik, honza];
    await nextTick();
    press('Enter');

    expect(picked).toEqual([honza]);
    app.unmount();
});
