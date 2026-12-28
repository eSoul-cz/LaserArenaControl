// @vitest-environment happy-dom
import { createCatalog, installCatalog, loadLocale, loadTexts } from '@/copy';
import { afterEach, beforeAll, describe, expect, it } from 'vitest';
import { createApp } from 'vue';
import { GroupsApi } from './api';
import { fakeGroup, FakeGroups } from './fake';
import PhoneCode from './PhoneCode.vue';

beforeAll(async () => {
    await loadTexts(['dialogs', 'game', 'sessionGroups']);
    await loadLocale('cs_CZ');
});
afterEach(() => {
    document.body.innerHTML = '';
});

async function show(code: Partial<FakeGroups['code']>) {
    const server = new FakeGroups([fakeGroup(4, 'Narozeniny')]);
    Object.assign(server.code, code);
    const app = createApp(PhoneCode, { group: { id: 4, name: 'Narozeniny' }, api: new GroupsApi(server.send) });
    installCatalog(app, createCatalog({ locale: 'cs_CZ' }));
    app.mount(document.body.appendChild(document.createElement('div')));
    [...document.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'QR kód')!.click();
    return app;
}

describe('"QR kód" of a group', () => {
    it('shows the code with the group’s name', async () => {
        const app = await show({});

        await expect.poll(() => document.querySelector('.app-phone-code__qr svg')).not.toBeNull();
        expect(document.body.textContent).toContain('Narozeniny');
        expect(document.querySelector('.app-alert')).toBeNull();
        app.unmount();
    });

    it('says that it does not work while LaserLiga cannot be reached', async () => {
        const app = await show({ url: null, qr: null, working: false });

        await expect.poll(() => document.querySelector('.app-alert')?.textContent).toContain('Kód teď nefunguje');
        expect(document.querySelector('.app-phone-code__qr')).toBeNull();
        app.unmount();
    });
});
