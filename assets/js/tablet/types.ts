import type { Person } from '@/design-system';

/** What a row of a person asks for on the tablet. */
export interface PersonActs {
    edit(person: Person): void;
    wish(person: Person, vest: number | null): void;
    /** On the tablet's scale of three. */
    stars(person: Person, shown: number | null): void;
    pause(person: Person): void;
}

/** How long a child can take a second person of a name back: later somebody else would tap it. */
export const TAKEN_MS = 15_000;
