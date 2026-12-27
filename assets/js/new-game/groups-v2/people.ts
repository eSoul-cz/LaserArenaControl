/** Adding people: names a pasted list gets, and where a line's team leads. */
import { NAME_MAX, nameKey, type Person, type SessionGroup } from '@/design-system';

/**
 * Names that are each their own: one already taken gets the next number, cut so that it fits.
 *
 * @param taken The names of the group.
 */
export function distinctNames(names: readonly string[], taken: readonly string[]): string[] {
    const used = new Set(taken.map(nameKey));
    return names.map((raw) => {
        let name = raw.slice(0, NAME_MAX).trim();
        for (let number = 2; used.has(nameKey(name)); number++) {
            name = `${raw.slice(0, NAME_MAX - ` ${number}`.length).trim()} ${number}`;
        }
        used.add(nameKey(name));
        return name;
    });
}

/** LAC keeps a person's stars on the scale of six; a form of three shows and gives them halved. */
export const shownStars = (stored: number | null, max: 3 | 6): number | null => (stored === null || max === 6 ? stored : Math.ceil(stored / 2));
export const storedStars = (shown: number | null, max: 3 | 6): number | null => (shown === null || max === 6 ? shown : shown * 2);

/**
 * Whom a person can be merged with. Two who stood in one game, on the vests of a loaded or running one too, are two
 * people for certain: LAC refuses to merge them.
 */
export function mergeable(group: SessionGroup, person: number): Person[] {
    const together = new Set<number | null>(
        group.gamesPlayed.flatMap((game) =>
            game.players.some((player) => player.personId === person) ? game.players.map((player) => player.personId) : [],
        ),
    );
    return group.persons.filter((other) => other.id !== person && !together.has(other.id));
}
