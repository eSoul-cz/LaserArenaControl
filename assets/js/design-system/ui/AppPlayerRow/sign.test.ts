// @vitest-environment happy-dom
import { loadTexts } from '@/copy';
import { expect, it, vi } from 'vitest';
import { createApp, h } from 'vue';
import AppPlayerRow from './AppPlayerRow.vue';

vi.mock('@/design-system/ui/announce', async (original) => ({ ...(await original()), announce: vi.fn() }));
await loadTexts(['setup', 'game']);

it('keeps the keyboard at the name when its sign is used by it, so that the next Enter loads no game', async () => {
    const run = vi.fn();
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({
        render: () =>
            h(AppPlayerRow, {
                vest: { num: 1, type: 'vest' } as never,
                player: { name: 'Tereza', team: null, skill: 1, vip: false, registered: false } as never,
                teams: [],
                note: { text: 'Tereza je ve skupině', sign: 'Tereza?', action: { label: 'Vzít', run } },
            }),
    });
    app.mount(host);
    const sign = host.querySelector<HTMLButtonElement>('.app-player-row__sign')!;
    sign.focus();
    // What a browser sends for Enter or Space on a button: a click without a count
    sign.click();

    expect(run).toHaveBeenCalledOnce();
    expect(document.activeElement).toBe(host.querySelector('.app-player-name__input'));
    app.unmount();
});
