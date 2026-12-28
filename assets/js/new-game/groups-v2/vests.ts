/** Which vests people of a group get. */
import type { Vest } from '@/design-system';

/**
 * A vest for each person, as far as the free ones go: the wished one first (when wishes count), everybody else the free
 * vests in order. A broken vest is nobody's.
 *
 * @param vests In the order of the form's rows.
 * @param taken Vests somebody is on.
 */
export function assignVests(
    people: readonly { id: number; preferredVest: number | null }[],
    vests: readonly Pick<Vest, 'num' | 'status'>[],
    taken: ReadonlySet<number>,
    respect: boolean,
): Map<number, number> {
    const free = new Set(vests.filter((vest) => vest.status !== 'broken' && !taken.has(vest.num)).map((vest) => vest.num));
    const given = new Map<number, number>();
    if (respect) {
        for (const person of people) {
            if (person.preferredVest !== null && free.delete(person.preferredVest)) given.set(person.id, person.preferredVest);
        }
    }
    const rest = free.values();
    for (const person of people) {
        if (given.has(person.id)) continue;
        const next = rest.next();
        if (next.done) break;
        given.set(person.id, next.value);
    }
    // In the order of the people, whoever wished.
    return new Map(people.flatMap((person) => (given.has(person.id) ? [[person.id, given.get(person.id)!]] : [])));
}
