/** How long the gate hides results, as the staff choose it (`HidingMode`). */
export type HidingMode = 'open' | 'games' | 'minutes';

/** The gate's switch to hide results (`HidingStatus`, `GET /api/results-hiding`). */
export interface HidingStatus {
    hidden: boolean;
    /** The switch ended by itself, the game it hid is still on the gate. */
    lingering: boolean;
    mode: HidingMode | null;
    /** Unix time when the minutes end, at the latest 5:00. */
    until: number | null;
    /** Games still to be loaded and hidden. */
    remaining: number;
}
