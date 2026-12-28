// @vitest-environment happy-dom
import { resetLacEvents } from '@/composables/useLacEvents';
import { createCatalog, installCatalog, loadLocale, loadTexts } from '@/copy';
import { afterEach, beforeAll, describe, expect, it } from 'vitest';
import { createApp, nextTick } from 'vue';
import { GroupsApi } from './api';
import { fakeGroup, FakeGroups } from './fake';
import TabletSend from './TabletSend.vue';
import { useGroupStore } from './useGroupStore';

beforeAll(async () => {
    await loadTexts(['dialogs', 'game', 'sessionGroups']);
    await loadLocale('cs_CZ');
});
afterEach(() => {
    resetLacEvents();
    document.body.innerHTML = '';
});

const button = (name: string) =>
    [...document.querySelectorAll('button')].find((item) => (item.getAttribute('aria-label') ?? item.textContent ?? '').trim() === name);
const press = async (name: string) => {
    await expect.poll(() => button(name)).toBeDefined();
    button(name)!.click();
    await nextTick();
};

describe('"Na tablet" in a group’s header', () => {
    it('sends the group to a tablet, says which shows it and takes it back', async () => {
        const server = new FakeGroups([fakeGroup(4, 'Narozeniny')]);
        server.tablets = [{ id: 2, name: 'Herna', groupId: null, groupName: null, lastSeen: '2026-12-27T15:00:00+01:00', online: true }];
        const app = createApp(TabletSend, { group: { id: 4 }, store: useGroupStore(new GroupsApi(server.send), '') });
        installCatalog(app, createCatalog({ locale: 'cs_CZ' }));
        app.mount(document.body.appendChild(document.createElement('div')));

        await press('Na tablet');
        await press('Poslat na tablet Herna');
        await expect.poll(() => server.tablets[0]!.groupId).toBe(4);

        // With one tablet there is one button: taking back, named short
        expect(button('Na tablet')).toBeUndefined();
        expect(button('Vzít zpět z: Herna')!.textContent!.trim()).toBe('Vzít zpět');
        await press('Vzít zpět z: Herna');
        await expect.poll(() => server.tablets[0]!.groupId).toBeNull();
        app.unmount();
    });

    it('sends it to a second tablet too, and forgets one only when asked again', async () => {
        const server = new FakeGroups([fakeGroup(4, 'Narozeniny')]);
        server.tablets = [
            { id: 2, name: 'Herna', groupId: 4, groupName: 'Narozeniny', lastSeen: '2026-12-27T15:00:00+01:00', online: true },
            { id: 3, name: 'Bar', groupId: null, groupName: null, lastSeen: '2026-12-27T15:00:00+01:00', online: true },
        ];
        const app = createApp(TabletSend, { group: { id: 4 }, store: useGroupStore(new GroupsApi(server.send), '') });
        installCatalog(app, createCatalog({ locale: 'cs_CZ' }));
        app.mount(document.body.appendChild(document.createElement('div')));

        await expect.poll(() => button('Vzít zpět z: Herna')).toBeDefined();
        await press('Na tablet');
        await press('Poslat na tablet Bar');
        await expect.poll(() => server.tablets.map((tablet) => tablet.groupId)).toEqual([4, 4]);

        await press('Na tablet');
        await press('Zapomenout tablet Bar');
        await expect.poll(() => button('Ponechat')).toBeDefined();
        expect(server.tablets).toHaveLength(2);
        await press('Zapomenout');
        await expect.poll(() => server.tablets.map((tablet) => tablet.name)).toEqual(['Herna']);
        app.unmount();
    });
});
