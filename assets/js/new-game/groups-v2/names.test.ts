// @vitest-environment happy-dom
import { nameKey, similarNames } from '@/design-system';
import { describe, expect, it } from 'vitest';

// The same pairs as LAC's server decides them (tests/Unit/Groups/NameKeyTest.php, SimilarNamesTest.php).
describe('names of the people of a group', () => {
    it.each([
        ['Adéla', 'adela'],
        ['  Jan   Novák ', 'jan novak'],
        ['Anna K.', 'anna k'],
        ['Ondra!', 'ondra'],
        ['Łukasz', 'lukasz'],
    ])('“%s” and “%s” are one person', (a, b) => expect(nameKey(a)).toBe(nameKey(b)));

    it('keeps two names of emoji and signs apart', () => expect(nameKey('🔥 2')).not.toBe(nameKey('⭐ 2')));

    it.each([
        ['Ondra', 'Ondraa'],
        ['Filip', 'Filp'],
        ['Bára', 'Barča'],
        ['Jakub', 'Jakbu'],
        ['Tom', 'Tomáš'],
        ['Anna', 'Anna K'],
        ['Jan', 'Jana'],
    ])('“%s” and “%s” are similar', (a, b) => {
        expect(similarNames(a, b)).toBe(true);
        expect(similarNames(b, a)).toBe(true);
    });

    it.each([
        ['Adéla', 'adela'],
        ['Honza', 'Honza 2'],
        ['Anna K', 'Anna M.'],
        ['Ema', 'Eva'],
        ['Al', 'Aleš'],
        ['Anička', 'Anča'],
        ['Dana', 'Dxaa'],
        ['Jan', 'Honza'],
    ])('“%s” and “%s” are not similar', (a, b) => {
        expect(similarNames(a, b)).toBe(false);
        expect(similarNames(b, a)).toBe(false);
    });
});
