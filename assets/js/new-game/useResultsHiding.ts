/** The gate's switch to hide results, kept the same in every window of the new game page by the arena's events. */
import { useLacEvents } from '@/composables/useLacEvents';
import { useNotifications } from '@/composables/useNotifications';
import { langText } from '@/copy';
import type { HidingMode, HidingStatus } from '@/design-system';
import { HttpError, request } from '@/utils/http';
import { onScopeDispose, shallowRef } from 'vue';

export const HIDING_URL = '/api/results-hiding';

/** A game still on the gate after the switch ended leaves it without an event. */
const LINGERING_CHECK_MS = 30_000;

export function useResultsHiding(eventsUrl: string) {
    const status = shallowRef<HidingStatus | null>(null);
    const busy = shallowRef(false);
    let reads = 0;
    let timer: number | undefined;
    let gone = false;

    function take(next: HidingStatus): void {
        status.value = next;
        window.clearTimeout(timer);
        if (gone || !next.hidden) return;
        // The switch ends by itself at a time: the page asks again then.
        const wait = next.lingering || next.until === null ? LINGERING_CHECK_MS : Math.max(1000, next.until * 1000 - Date.now() + 1000);
        timer = window.setTimeout(() => void refresh(), wait);
    }

    async function refresh(): Promise<void> {
        const number = ++reads;
        try {
            const next = await request<HidingStatus>(HIDING_URL);
            // A late answer of an older read, or of one made before a change, is out of date.
            if (number === reads) take(next);
        } catch (error) {
            useNotifications().notifyError(error);
        }
    }

    async function change(url: string, body?: { mode: HidingMode; value: number }): Promise<void> {
        busy.value = true;
        const number = ++reads;
        try {
            const next = await request<HidingStatus>(url, { method: 'POST', body });
            if (number === reads) take(next);
        } catch (error) {
            if (error instanceof HttpError && error.status === 404) {
                useNotifications().notify({ type: 'warning', content: langText('setup.hiding.nothingToAnnounce') });
            } else {
                useNotifications().notifyError(error);
            }
        } finally {
            busy.value = false;
        }
    }

    const hide = (mode: HidingMode, value: number) => change(HIDING_URL, { mode, value });

    /** An old prepared game that hides its results: they are hidden for the game about to be loaded. */
    async function hideNextGame(): Promise<void> {
        await refresh();
        const now = status.value;
        // Already hidden for that game as well.
        if (now?.hidden && !now.lingering && (now.mode !== 'games' || now.remaining > 0)) return;
        await hide('games', 1);
    }

    const events = useLacEvents(eventsUrl);
    events.on(['gate-reload', 'game-loaded', 'game-started', 'game-imported'], () => void refresh());
    events.onReconnect(() => void refresh());
    const visible = () => document.visibilityState === 'visible' && void refresh();
    document.addEventListener('visibilitychange', visible);
    onScopeDispose(() => {
        gone = true;
        window.clearTimeout(timer);
        document.removeEventListener('visibilitychange', visible);
    });
    void refresh();

    return {
        status,
        busy,
        refresh,
        hide,
        hideNextGame,
        show: () => change(`${HIDING_URL}/show`),
        announce: () => change(`${HIDING_URL}/announce`),
    };
}
