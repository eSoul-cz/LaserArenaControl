// @vitest-environment happy-dom
import { describe, expect, it } from 'vitest';
import { fakeGroup, fakePerson } from './fake';
import { mergeable } from './people';

describe('merging two entries of a group', () => {
    it('does not offer whom the person stood with in one game, played or on the vests', () => {
        const game = (code: string, state: 'loaded' | 'finished', people: number[]) => ({
            code,
            number: 1,
            start: null,
            state,
            mode: 'TDM',
            solo: true,
            sides: [],
            players: people.map((personId, at) => ({
                vest: at + 1,
                personId,
                name: `${personId}`,
                color: 0 as const,
                score: null,
                skill: null,
                position: null,
            })),
            otherGroups: [],
        });
        const group = fakeGroup(1, 'Testers', {
            persons: [11, 12, 13, 14].map((id) => fakePerson(id, `Person ${id}`)),
            gamesPlayed: [game('g1', 'finished', [11, 12]), game('g2', 'loaded', [13, 11]), game('g3', 'finished', [12, 14])],
        });

        expect(mergeable(group, 11).map((person) => person.id)).toEqual([14]);
    });
});
