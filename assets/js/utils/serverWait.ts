/**
 * The milliseconds until just after LAC's unix time `until`, counted by LAC's own clock (`now`, sent with it): the
 * computer's may be hours off. At least a second.
 */
export const serverWait = (until: number, now: number): number => Math.max(1000, (until - now) * 1000 + 1000);
