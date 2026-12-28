/** Made-up groups for the stories of the session groups. */
import type { SessionGroup } from '@/design-system';
import { fakeGroup, fakePerson, fakeTeam } from '@/new-game/groups-v2/fake';

/** A school class in two teams and two people without one; a birthday; an archived company with debts. */
export const storyGroups = (): SessionGroup[] => [
    fakeGroup(1, 'ZŠ Lipová 6.B', {
        games: 2,
        playing: false,
        persons: [
            fakePerson(11, 'Anna', { teamId: 21, played: 2, stars: 2, strength: 120, owed: 2 }),
            fakePerson(12, 'Bořek', { teamId: 21, played: 2, preferredVest: 5, strength: 140 }),
            fakePerson(13, 'Cyril', { teamId: 22, played: 2, strength: 90 }),
            fakePerson(14, 'Dana', { teamId: 22, paused: true, strength: 80 }),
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
