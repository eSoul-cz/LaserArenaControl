/** Made-up groups for the stories of the session groups. */
import type { SessionGame, SessionGroup } from '@/design-system';
import { fakeGroup, fakePerson, fakeTeam } from '@/new-game/groups-v2/fake';

/** A school class in two teams and two people without one; a birthday; an archived company with debts. */
const player = (vest: number, name: string, personId: number, color: 0 | 1, score: number) => ({
    vest,
    name,
    personId,
    color,
    score,
    skill: null,
    position: null,
});
/** A finished game of the two teams. */
const played = (number: number): SessionGame => ({
    code: `game${number}`,
    number,
    start: `2026-12-27T1${number}:00:00+01:00`,
    state: 'finished',
    mode: 'Team Deathmatch',
    solo: false,
    sides: [
        { color: 0, name: 'Draci', teamId: 21, score: 1200 + number, position: 1 },
        { color: 1, name: 'Sovy', teamId: 22, score: 900 + number, position: 2 },
    ],
    players: [player(1, 'Anna', 11, 0, 700), player(2, 'Bořek', 12, 0, 500), player(3, 'Cyril', 13, 1, 600), player(4, 'Dana', 14, 1, 300)],
    otherGroups: [],
});

export const storyGroups = (): SessionGroup[] => [
    fakeGroup(1, 'ZŠ Lipová 6.B', {
        games: 2,
        playing: false,
        gamesPlayed: [played(1), played(2)],
        payments: [
            { personId: 13, code: 'game1' },
            { personId: 13, code: 'game2' },
        ],
        queue: [
            {
                id: 900,
                sort: 1,
                origin: 'teams',
                addedBy: 'tablet',
                solo: false,
                sides: [
                    { color: 0, teamId: 21, people: [11, 12] },
                    { color: 1, teamId: 22, people: [13] },
                ],
            },
        ],
        suggestion: { teamIds: [21, 22], reason: { waitingMinutes: [12, 8], met: 2 } },
        rotation: { round: 2 },
        phone: false,
        persons: [
            fakePerson(11, 'Anna', { teamId: 21, played: 2, stars: 2, strength: 120, owed: 2 }),
            fakePerson(12, 'Bořek', { teamId: 21, played: 2, preferredVest: 5, strength: 140, owed: 2 }),
            fakePerson(13, 'Cyril', { teamId: 22, played: 2, strength: 90 }),
            fakePerson(14, 'Dana', { teamId: 22, paused: true, strength: 80, played: 2, owed: 2 }),
            fakePerson(15, 'Emil', { similarTo: [16] }),
            fakePerson(16, 'Emila', { similarTo: [15], code: '1-ABC12' }),
            fakePerson(17, 'Paní učitelka', { free: true, stars: 3 }),
        ],
        teams: [fakeTeam(21, 'Draci', 0, { games: 2, fixed: true }), fakeTeam(22, 'Sovy', 1, { games: 2, fixed: true })],
    }),
    fakeGroup(2, 'Narozeniny Matyáš', { persons: [fakePerson(31, 'Matyáš'), fakePerson(32, 'Nela')] }),
    fakeGroup(3, 'Firma s velmi dlouhým názvem, která se nevejde na jeden řádek', {
        state: 'archived',
        games: 4,
        persons: [fakePerson(41, 'Ota', { owed: 4, played: 4 })],
    }),
];

/** A class after one game, with more people than the ranking shows at first. */
export const rankedGroup = (): SessionGroup => {
    const names = ['Anna', 'Bořek', 'Cyril', 'Dana', 'Emil', 'Filip', 'Gábina'];
    const game: SessionGame = {
        ...played(1),
        players: names.map((name, at) => ({
            ...player(at + 1, name, 11 + at, at % 2 === 0 ? 0 : 1, 5000 - at * 400),
            skill: 700 - at * 60,
        })),
    };
    return fakeGroup(1, 'ZŠ Lipová 6.B', {
        games: 1,
        resultsHidden: true,
        gamesPlayed: [game],
        persons: names.map((name, at) => fakePerson(11 + at, name, { teamId: at % 2 === 0 ? 21 : 22, played: 1, stars: 1 + (at % 3) })),
        teams: [fakeTeam(21, 'Draci', 0, { games: 1, fixed: true }), fakeTeam(22, 'Sovy', 1, { games: 1, fixed: true })],
    });
};
