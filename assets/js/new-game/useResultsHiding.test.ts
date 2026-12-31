// @vitest-environment happy-dom
import { request } from '@/utils/http';
import { afterEach, expect, it, vi } from 'vitest';
import { effectScope } from 'vue';
import { useResultsHiding } from './useResultsHiding';

vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));
vi.mock('@/utils/http', async (original) => ({ ...(await original<object>()), request: vi.fn() }));

afterEach(() => vi.useRealTimers());

it.each([2, -2])('reads the switch again when it ends, with the computer’s clock %i hours off', async (hours) => {
    vi.useFakeTimers({ now: new Date('2026-12-31T04:00:00+01:00') });
    const lac = () => Math.floor(Date.now() / 1000) - hours * 3600;
    const until = lac() + 3600;
    const asked = vi.mocked(request).mockReset();
    asked.mockImplementation(async () => {
        const now = lac();
        return { hidden: now < until, lingering: false, mode: 'open', until, remaining: 0, now };
    });
    const scope = effectScope();
    const hiding = scope.run(() => useResultsHiding(''))!;
    await vi.waitFor(() => expect(hiding.status.value?.hidden).toBe(true));

    await vi.advanceTimersByTimeAsync(3_600_000 - 60_000);
    expect(asked).toHaveBeenCalledTimes(1);

    await vi.advanceTimersByTimeAsync(62_000);
    expect(asked).toHaveBeenCalledTimes(2);
    expect(hiding.status.value?.hidden).toBe(false);
    scope.stop();
});
