// @vitest-environment happy-dom
import { resetLacEvents } from '@/composables/useLacEvents';
import { loadTexts } from '@/copy';
import { HttpError, type RequestOptions } from '@/utils/http';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope } from 'vue';
import { DeviceApi, TabletApi, type TabletSent } from './api';
import { POLL_MS, TABLET_STORE, useTabletDevice } from './useTabletDevice';

/** LAC's answers to the device: what is sent to it, or a failure. */
function lac(initial: TabletSent | null = null) {
    const state = { sent: initial, failure: null as Error | null, asked: 0 };
    const send = <T>() => {
        state.asked++;
        return state.failure ? Promise.reject(state.failure) : Promise.resolve({ name: 'Herna', sent: state.sent } as T);
    };
    return { state, api: new DeviceApi(send) };
}
const sent = (revision: number, token = 'first'): TabletSent => ({ groupId: 4, revision, token });
let running: ReturnType<typeof effectScope>;

beforeEach(() => {
    vi.useFakeTimers();
    localStorage.setItem(TABLET_STORE, JSON.stringify({ key: 'device-key', name: 'Herna' }));
    running = effectScope();
});
afterEach(() => {
    running.stop();
    resetLacEvents();
    vi.useRealTimers();
    localStorage.clear();
});

describe('a tablet asking what is sent to it', () => {
    it('learns of a sending by the slow question alone, and keeps what it has without network', async () => {
        const server = lac();
        const device = running.run(() => useTabletDevice('', server.api))!;
        await vi.advanceTimersByTimeAsync(0);
        expect(device.sent.value).toBeNull();

        server.state.sent = sent(1);
        await vi.advanceTimersByTimeAsync(POLL_MS);
        expect(device.sent.value?.token).toBe('first');

        server.state.failure = new TypeError('no network');
        await vi.advanceTimersByTimeAsync(POLL_MS);
        expect([device.sent.value?.token, device.offline.value]).toEqual(['first', true]);
    });

    it('asks at once on waking up and has the group read again', async () => {
        const server = lac(sent(1));
        const device = running.run(() => useTabletDevice('', server.api))!;
        await vi.advanceTimersByTimeAsync(0);
        const woken = device.wake.value;

        server.state.sent = sent(2, 'second');
        window.dispatchEvent(new Event('online'));
        await vi.advanceTimersByTimeAsync(0);

        expect(device.sent.value?.token).toBe('second');
        expect(device.wake.value).toBeGreaterThan(woken);
    });

    it('is new again once the operator forgot it', async () => {
        const server = lac(sent(1));
        server.state.failure = new HttpError(401, 'unknown', '', {});
        const device = running.run(() => useTabletDevice('', server.api))!;
        await vi.advanceTimersByTimeAsync(0);

        expect(device.identity.value).toBeNull();
        expect(localStorage.getItem(TABLET_STORE)).toBeNull();
    });
});

describe('what the tablet sends and takes', () => {
    beforeAll(() => loadTexts(['tablet']));

    const group = {
        id: 4,
        name: 'Narozeniny',
        state: 'active',
        revision: 2,
        games: 0,
        persons: [{ id: 1, name: 'Adam', displayName: 'Adam', registered: true, teamId: null }],
        teams: [],
        gamesPlayed: [],
        queue: [],
        suggestion: null,
        rotation: { round: 0 },
        phone: false,
    };

    it('asks under its token with what it showed, and knows nothing of money or accounts', async () => {
        const calls: { url: string; options: RequestOptions }[] = [];
        const api = new TabletApi('token', vi.fn(), <T>(url: string, options: RequestOptions = {}) => {
            calls.push({ url, options });
            return Promise.resolve(group as T);
        });

        const answer = await api.updatePerson(4, 1, { teamId: 7 }, { teamId: null });

        expect(calls[0]!.url).toBe('/public/tablet/group/people/1');
        expect(calls[0]!.options.headers).toEqual({ 'X-Tablet-Token': 'token' });
        expect(calls[0]!.options.body).toEqual({ teamId: 7, was: { teamId: null } });
        expect(answer.payments).toEqual([]);
        expect(answer.persons[0]).toMatchObject({ owed: 0, free: false, code: '' });
    });

    it('says the operator changed it, and that the group is gone', async () => {
        const lost = vi.fn();
        let failure = new HttpError(409, 'x', '', { values: { reason: 'operator' } });
        const api = new TabletApi('token', lost, () => Promise.reject(failure));

        await expect(api.queue(4, { origin: 'teams', solo: false, sides: [] })).rejects.toMatchObject({
            title: expect.stringMatching(/\S/),
            body: { values: { reason: 'operator' } },
        });
        expect(lost).not.toHaveBeenCalled();

        failure = new HttpError(401, 'gone', '', {});
        await expect(api.get(4)).rejects.toBe(failure);
        expect(lost).toHaveBeenCalledOnce();
    });
});
