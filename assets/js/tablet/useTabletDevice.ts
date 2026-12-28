/**
 * What this device is as a tablet: its name, kept on the device and registered in LAC, and what is sent to it. LAC is asked
 * again at every sign that something changed, on waking up, and every half a minute as a safety net.
 */
import { useLacEvents } from '@/composables/useLacEvents';
import { useNotifications } from '@/composables/useNotifications';
import { HttpError } from '@/utils/http';
import { onScopeDispose, readonly, shallowRef } from 'vue';
import { DeviceApi, type TabletSent } from './api';

export const TABLET_STORE = 'lac-tablet';
export const POLL_MS = 30_000;
/** Every so many polls the group is read even without a new revision: who plays changes without one. */
const REREAD = 4;

interface Identity {
    key: string;
    name: string;
}

function stored(): Identity | null {
    try {
        const value = JSON.parse(localStorage.getItem(TABLET_STORE) ?? 'null') as Partial<Identity> | null;
        return typeof value?.key === 'string' && typeof value.name === 'string' ? { key: value.key, name: value.name } : null;
    } catch {
        return null;
    }
}

export function useTabletDevice(eventsUrl: string, api = new DeviceApi()) {
    const identity = shallowRef(stored());
    /** Undefined until LAC has answered once. */
    const sent = shallowRef<TabletSent | null>();
    const offline = shallowRef(false);
    /** Raised when the sent group should be read again. */
    const wake = shallowRef(0);

    let asking: Promise<void> | null = null;
    let again = false;
    function refresh(): Promise<void> {
        if (asking) {
            // Something changed while the question was on its way: ask once more.
            again = true;
            return asking;
        }
        asking = ask().finally(() => {
            asking = null;
            if (again) {
                again = false;
                void refresh();
            }
        });
        return asking;
    }

    async function ask(): Promise<void> {
        const key = identity.value?.key;
        if (!key) return;
        try {
            const state = await api.state(key);
            offline.value = false;
            const now = sent.value;
            if (now === undefined || now?.token !== state.sent?.token || now?.revision !== state.sent?.revision) sent.value = state.sent;
        } catch (error) {
            // Forgotten by the operator: the device is new again.
            if (error instanceof HttpError && error.status === 401) {
                localStorage.removeItem(TABLET_STORE);
                identity.value = null;
                sent.value = undefined;
            } else {
                // Without network the tablet keeps showing what it has.
                offline.value = true;
            }
        }
    }

    async function register(name: string): Promise<void> {
        try {
            const tablet = await api.register(name);
            localStorage.setItem(TABLET_STORE, JSON.stringify({ key: tablet.key, name: tablet.name }));
            identity.value = { key: tablet.key, name: tablet.name };
            await refresh();
        } catch (error) {
            useNotifications().notifyError(error);
        }
    }

    function woke(): void {
        wake.value++;
        void refresh();
    }
    const shown = () => document.visibilityState === 'visible' && woke();
    const restored = (event: PageTransitionEvent) => event.persisted && woke();
    let polls = 0;
    const timer = window.setInterval(() => {
        if (++polls % REREAD === 0) wake.value++;
        void refresh();
    }, POLL_MS);
    document.addEventListener('visibilitychange', shown);
    window.addEventListener('pageshow', restored);
    window.addEventListener('online', woke);
    onScopeDispose(() => {
        window.clearInterval(timer);
        document.removeEventListener('visibilitychange', shown);
        window.removeEventListener('pageshow', restored);
        window.removeEventListener('online', woke);
    });

    const events = useLacEvents(eventsUrl);
    events.on('tablets', () => void refresh());
    events.onReconnect(woke);
    void refresh();

    return { identity: readonly(identity), sent: readonly(sent), offline: readonly(offline), wake: readonly(wake), refresh, register };
}
