// @vitest-environment happy-dom
import type { SessionGame, TeamKey } from '@/design-system';
import { describe, expect, it } from 'vitest';
import { fakeGroup, fakePerson, fakeTeam } from './fake';
import { longestWaiting, personTurns, teamTurns } from './turns';

/** A game of those named by their ids, each on a colour. */
function game(number: number, state: SessionGame['state'], players: [number, TeamKey][], extra: Partial<SessionGame> = {}): SessionGame {
    return {
        code: `game${number}`,
        number,
        start: `2026-12-27T1${number}:00:00+01:00`,
        state,
        mode: 'TDM',
        solo: false,
        sides: [],
        players: players.map(([personId, color], vest) => ({ vest, name: `p${personId}`, personId, color, score: 0, skill: 0, position: 0 })),
        otherGroups: [],
        ...extra,
    };
}
const side = (teamId: number | null, color: TeamKey, name = '') => ({ teamId, color, name, score: 0, position: 1 });

describe('who is on turn', () => {
    const group = fakeGroup(1, 'Testers', {
        persons: [
            fakePerson(1, 'Anna', { played: 2, last: '2026-12-27T12:00:00+01:00' }),
            fakePerson(2, 'Bob', { played: 1, last: '2026-12-27T11:00:00+01:00' }),
            fakePerson(3, 'Cyril', { played: 2, last: '2026-12-27T12:00:00+01:00' }),
            fakePerson(4, 'Dana', { onTurn: true, queued: 1 }),
            fakePerson(5, 'Emil', { onTurn: true }),
            fakePerson(6, 'Fany', { onTurn: true, paused: true }),
        ],
        gamesPlayed: [
            game(1, 'finished', [
                [1, 0],
                [2, 0],
                [3, 1],
            ]),
            game(2, 'finished', [
                [1, 0],
                [3, 1],
            ]),
            game(3, 'loaded', [
                [2, 0],
                [5, 1],
            ]),
        ],
    });
    const turns = personTurns(group);
    const of = (id: number) => turns.find((turn) => turn.person.id === id)!;

    it('puts those on turn first, then who has played less, and a pause last', () => {
        expect(turns.map((turn) => turn.person.name)).toEqual(['Dana', 'Emil', 'Anna', 'Cyril', 'Bob', 'Fany']);
    });

    it('counts a loaded game as prepared and keeps it out of the history', () => {
        expect(of(2)).toMatchObject({ played: 1, prepared: 1 });
        expect(of(5)).toMatchObject({ prepared: 1, with: [], against: [] });
    });

    it('tells whom somebody played with and against, the most often first', () => {
        expect(of(1).with).toEqual([{ name: 'Bob', games: 1 }]);
        expect(of(1).against).toEqual([{ name: 'Cyril', games: 2 }]);
        expect(of(3).against).toEqual([
            { name: 'Anna', games: 2 },
            { name: 'Bob', games: 1 },
        ]);
    });

    it('in a game without teams everybody plays against everybody', () => {
        const solo = fakeGroup(1, 'Testers', {
            persons: [fakePerson(1, 'Anna'), fakePerson(2, 'Bob')],
            gamesPlayed: [
                game(
                    1,
                    'finished',
                    [
                        [1, 0],
                        [2, 0],
                    ],
                    { solo: true },
                ),
            ],
        });
        expect(personTurns(solo)[0]).toMatchObject({ with: [], against: [{ name: 'Bob', games: 1 }] });
    });
});

describe('who has waited longest', () => {
    const persons = [
        fakePerson(1, 'Anna', { played: 1, last: '2026-12-27T11:00:00+01:00' }),
        fakePerson(2, 'Bob'),
        fakePerson(3, 'Cyril'),
        fakePerson(4, 'Dana', { queued: 1 }),
        fakePerson(5, 'Emil', { playing: true }),
        fakePerson(6, 'Fany', { paused: true }),
    ];

    it('is everybody who has not played yet, whatever their number', () => {
        const turns = personTurns(fakeGroup(1, 'Testers', { persons }));
        const { people, since } = longestWaiting(turns);
        expect(people.map((person) => person.name)).toEqual(['Bob', 'Cyril']);
        expect(since).toBeNull();
    });

    it('then whose last game started first', () => {
        const turns = personTurns(
            fakeGroup(1, 'Testers', {
                persons: [
                    fakePerson(1, 'Anna', { played: 1, last: '2026-12-27T12:00:00+01:00' }),
                    fakePerson(2, 'Bob', { played: 1, last: '2026-12-27T11:00:00+01:00' }),
                ],
            }),
        );
        expect(longestWaiting(turns)).toMatchObject({ people: [{ name: 'Bob' }], since: '2026-12-27T11:00:00+01:00' });
    });
});

it('counts the games of each team, those it has coming and whom it met, also a side that is no team', () => {
    const group = fakeGroup(1, 'Testers', {
        persons: [fakePerson(1, 'Anna', { teamId: 21 }), fakePerson(2, 'Bob', { teamId: 22 })],
        teams: [
            fakeTeam(21, 'Draci', 0, { people: [1], games: 2, last: '2026-12-27T12:00:00+01:00' }),
            fakeTeam(22, 'Sovy', 1, { people: [2], games: 1, last: '2026-12-27T11:00:00+01:00' }),
        ],
        gamesPlayed: [
            game(1, 'finished', [], { sides: [side(21, 0, 'Red'), side(22, 1, 'Green')] }),
            game(2, 'finished', [], { sides: [side(21, 0, 'Red'), side(null, 2, 'Hosté')] }),
        ],
        queue: [
            {
                id: 900,
                sort: 1,
                origin: 'teams',
                addedBy: 'staff',
                solo: false,
                sides: [
                    { color: 0, teamId: 21, people: [1] },
                    { color: 1, teamId: 22, people: [2] },
                ],
            },
        ],
    });

    expect(teamTurns(group).map(({ team, played, prepared, against }) => [team.name, played, prepared, against])).toEqual([
        ['Sovy', 1, 1, [{ name: 'Draci', games: 1 }]],
        [
            'Draci',
            2,
            1,
            [
                { name: 'Hosté', games: 1 },
                { name: 'Sovy', games: 1 },
            ],
        ],
    ]);
});

describe('while a game runs', () => {
    // A round is over: Anna and Bob have played it, Cyril and Dana are playing it now. Their game is in no stored number.
    const group = fakeGroup(1, 'Testers', {
        persons: [
            fakePerson(1, 'Cyril', { playing: true, teamId: 22 }),
            fakePerson(2, 'Dana', { playing: true, teamId: 22 }),
            fakePerson(3, 'Anna', { played: 1, teamId: 21 }),
            fakePerson(4, 'Bob', { played: 1, teamId: 21 }),
        ],
        teams: [fakeTeam(22, 'Sovy', 1, { people: [1, 2] }), fakeTeam(21, 'Draci', 0, { people: [3, 4], games: 1 })],
        gamesPlayed: [
            game(
                1,
                'finished',
                [
                    [3, 0],
                    [4, 1],
                ],
                { sides: [side(21, 0)] },
            ),
            // Also without a start: it is still the latest there is
            game(
                2,
                'playing',
                [
                    [1, 0],
                    [2, 1],
                ],
                { sides: [side(22, 1)], start: null },
            ),
        ],
    });

    it('counts it in the order: those waiting are next, not those in the arena', () => {
        const turns = personTurns(group);
        expect(turns.map((turn) => turn.person.name)).toEqual(['Anna', 'Bob', 'Cyril', 'Dana']);
        // The columns still say what is over and what is to come
        expect(turns[2]).toMatchObject({ played: 0, prepared: 0 });
    });

    it('orders the teams the same way', () => {
        expect(teamTurns(group).map((row) => row.team.name)).toEqual(['Draci', 'Sovy']);
    });
});
