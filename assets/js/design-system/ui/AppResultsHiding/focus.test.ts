// @vitest-environment happy-dom
import { expect, test } from 'vitest';
import { createApp, h, nextTick, reactive } from 'vue';

import { loadTexts } from '../../../copy';

import AppResultsHiding from './AppResultsHiding.vue';
import type { HidingStatus } from './types';

const off: HidingStatus = { hidden: false, lingering: false, mode: null, until: null, remaining: 0 };
const on: HidingStatus = { ...off, hidden: true, mode: 'open' };

test('a change the staff did not make moves no focus, so that Enter keeps its meaning', async () => {
    await loadTexts(['setup', 'game']);
    const state = reactive({ status: off });
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({ render: () => h(AppResultsHiding, { status: state.status }) });
    app.mount(host);
    host.querySelector<HTMLButtonElement>('[data-focus]')!.focus();

    // Another window switched it on, or it ended by itself.
    state.status = on;
    await nextTick();
    await nextTick();

    expect(document.activeElement?.hasAttribute('data-focus')).toBeFalsy();
    app.unmount();
});
