/** The gate's switch to hide results, kept the same in every window of the new game page by the arena's events. */
import { useLacEvents } from '@/composables/useLacEvents';
import { useNotifications } from '@/composables/useNotifications';
import { langText } from '@/copy';
import type { HidingMode, HidingStatus } from '@/design-system';
import { HttpError, request } from '@/utils/http';
import { serverWait } from '@/utils/serverWait';
import { onScopeDispose, shallowRef } from 'vue';

export const HIDING_URL = '/api/results-hiding';

/** The switch as LAC answers with it: `now` is LAC's unix time, which `until` is compared with. */
type Answer = HidingStatus & { now: number };

/** A game still on the gate after the switch ended leaves it without an event. */
const LINGERING_CHECK_MS = 30_000;

export function useResultsHiding(eventsUrl: string) {
    const status = shallowRef<HidingStatus | null>(null);
    const busy = shallowRef(false);
    let reads = 0;
    let timer: number | undefined;
    let gone = false;

    function take(next: Answer): void {
        status.value = next;
        window.clearTimeout(timer);
        if (gone || !next.hidden) return;
        // The switch ends by itself at a time: the page asks again then.
        const wait = next.lingering || next.until === null ? LINGERING_CHECK_MS : serverWait(next.until, next.now);
        timer = window.setTimeout(() => void refresh(), wait);
    }

    let failing = false;

    /** @return Whether the server answered */
    async function refresh(): Promise<boolean> {
        const number = ++reads;
        try {
            const next = await request<Answer>(HIDING_URL);
            failing = false;
            // A late answer of an older read, or of one made before a change, is out of date.
            if (number === reads) take(next);
            return true;
        } catch (error) {
            // Said once; asked again until it answers, else the control stays disabled or out of date.
            if (!failing) useNotifications().notifyError(error);
            failing = true;
            window.clearTimeout(timer);
            if (!gone) timer = window.setTimeout(() => void refresh(), LINGERING_CHECK_MS);
            return false;
        }
    }

    async function change(url: string, body?: { mode: HidingMode; value: number }): Promise<boolean> {
        busy.value = true;
        const number = ++reads;
        try {
            const next = await request<Answer>(url, { method: 'POST', body });
            if (number === reads) take(next);
            return true;
        } catch (error) {
            if (error instanceof HttpError && error.status === 404) {
                useNotifications().notify({ type: 'warning', content: langText('setup.hiding.nothingToAnnounce') });
            } else {
                useNotifications().notifyError(error);
            }
            return false;
        } finally {
            busy.value = false;
        }
    }

    /** The change being made, which a load or start of a game waits for. */
    let pending: Promise<boolean> | null = null;
    function track(work: Promise<boolean>): Promise<boolean> {
        pending = work;
        void work.finally(() => {
            if (pending === work) pending = null;
        });
        return work;
    }

    const hide = (mode: HidingMode, value: number) => track(change(HIDING_URL, { mode, value }));

    async function nextGame(): Promise<boolean> {
        // What the server holds is not known: setting it now could cut a longer hiding short.
        if (!(await refresh())) return false;
        const now = status.value;
        // Already hidden for that game as well.
        if (now?.hidden && !now.lingering && (now.mode !== 'games' || now.remaining > 0)) return true;
        return change(HIDING_URL, { mode: 'games', value: 1 });
    }

    /** An old prepared game that hides its results: they are hidden for the game about to be loaded. */
    const hideNextGame = () => track(nextGame());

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
        /** Resolves to false when the change still being made fails. */
        settled: () => pending ?? Promise.resolve(true),
        show: () => change(`${HIDING_URL}/show`),
        announce: () => change(`${HIDING_URL}/announce`),
    };
}
