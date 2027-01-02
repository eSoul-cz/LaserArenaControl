// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { LiveHit, LivePlayer, LiveView } from './liveFeed';
import { renderHits, renderRanking, renderWarnings } from './liveRender';

const player = (vest: number, power: LivePlayer['power'] = null): LivePlayer => ({
    vest,
    team: 0,
    name: `P${vest}`,
    code: null,
    position: vest,
    score: 0,
    hits: 0,
    deaths: 0,
    ownHits: 0,
    streak: 0,
    bestStreak: 0,
    power,
});

const view = (...players: LivePlayer[]): LiveView =>
    ({ systemId: 1, systemType: 'evo6', run: 'run', gameSeq: 1, hidden: false, teams: [], players }) as unknown as LiveView;

const stealth = (left: number | null = null): LivePlayer['power'] => ({ type: 'stealth', since: '12:00:00', left });

describe('the moving border of a stealth row', () => {
    let list: HTMLElement;
    const render = (...players: LivePlayer[]) => renderRanking(list, view(...players), {}, { gate: true });
    const row = (name: string) => [...list.children].find((child) => child.querySelector('.live-rank-name')!.textContent === name)!;
    const edges = (name: string) => [...row(name).querySelectorAll('.live-rank-glow > i')];

    beforeEach(() => {
        vi.useFakeTimers();
        vi.stubGlobal('matchMedia', () => ({ matches: false }));
        list = document.body.appendChild(document.createElement('ul'));
    });
    afterEach(() => {
        document.body.innerHTML = '';
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    // A new or moved element would restart the CSS animation on every hit.
    it('keeps the four edges of the row in place while scores change and rows change places', () => {
        render(player(1, stealth()), player(2));
        const before = edges('P1');
        expect(before).toHaveLength(4);
        const moved = new MutationObserver(() => {});
        moved.observe(list, { childList: true });
        moved.observe(row('P1'), { childList: true });
        moved.observe(row('P1').querySelector('.live-rank-glow')!, { childList: true });

        render(player(2), { ...player(1, stealth()), score: 100, hits: 1 });

        expect(moved.takeRecords()).toHaveLength(0);
        edges('P1').forEach((edge, i) => expect(edge).toBe(before[i]));
        expect(edges('P2')).toHaveLength(0);
    });

    it('removes them when the power ends, by a new view or by its own time', () => {
        render(player(1, stealth()), player(2, stealth(5)));
        render(player(1), player(2, stealth(5)));
        expect(edges('P1')).toHaveLength(0);

        vi.advanceTimersByTime(5000);
        expect(edges('P2')).toHaveLength(0);
    });

    it('leaves the other powers as they are', () => {
        render(player(1, stealth()), player(2));
        render(player(1, { type: 'spy', since: '12:00:01', left: null }), player(2, { type: 'shield', since: '12:00:01', left: null }));
        expect(edges('P1')).toHaveLength(0);
        expect(edges('P2')).toHaveLength(0);
    });
});

describe('the warnings of a feed that does not follow the game', () => {
    const labels = { interrupted: 'no agent', busLost: 'no console' };
    const said = (extra: Partial<LiveView>, silent = false): string[] => {
        const box = document.createElement('div');
        renderWarnings(box, { ...view(), unscored: null, ...extra }, labels, silent);
        return [...box.children].map((line) => line.textContent!);
    };

    it('names the lost console bus, not a silent agent', () => {
        expect(said({ interrupted: true, busLost: true })).toEqual(['no console']);
        expect(said({ interrupted: true })).toEqual(['no agent']);
    });

    it('says the agent when the screen itself hears nothing, whatever the last view said', () => {
        expect(said({ interrupted: true, busLost: true }, true)).toEqual(['no agent']);
    });
});

describe('a game with hidden teams', () => {
    const hidden = { ...view({ ...player(1), team: null }, { ...player(2), team: null }), teamsHidden: true, phase: 'playing' } as LiveView;
    const coloured = (element: Element): string[] =>
        [...element.querySelectorAll('*')].flatMap((child) => [...child.classList]).filter((name) => /team-/.test(name));

    it('draws no row in a team colour', () => {
        const list = document.createElement('ol');
        renderRanking(list, hidden, {});
        expect(coloured(list)).toEqual([]);
        expect((list.children[0] as HTMLElement).style.getPropertyValue('--pack')).toBe('');
    });

    it('draws no name of a hit in the colour the console gave with it', () => {
        const list = document.createElement('ul');
        renderHits(list, [{ seq: 1, t: 4, shooter: 1, target: 2, targetTeam: 1 } as LiveHit], hidden, {}, 5);
        expect(coloured(list)).toEqual([]);
    });
});

describe('a console that sends no hits', () => {
    const silent = { ...view(player(1), player(2)), systemType: 'evo5', unscored: 'console', phase: 'playing' } as LiveView;
    const labels = { noLiveHits: 'none', noHits: 'no hits yet', noRanking: 'no ranking yet' };

    it('draws unknown hits and deaths, not zero', () => {
        const list = document.createElement('ol');
        renderRanking(list, silent, labels);
        expect([...list.querySelectorAll('.live-rank-hits, .live-rank-deaths')].map((cell) => cell.textContent?.trim())).toEqual([
            '–',
            '–',
            '–',
            '–',
        ]);
    });

    it('draws no order of the players and no medal', () => {
        const list = document.createElement('ol');
        renderRanking(list, silent, labels, { gate: true });
        expect([...list.querySelectorAll('.live-rank-position')].map((cell) => cell.textContent)).toEqual(['–', '–']);
        expect(list.querySelectorAll('.text-gold, .text-dark-silver')).toHaveLength(0);
    });

    it('says it instead of a ranking or hits that are yet to come', () => {
        const ranking = document.createElement('ol');
        const hits = document.createElement('ul');
        renderRanking(ranking, { ...silent, players: [] }, labels);
        renderHits(hits, [], silent, labels, 5);
        expect([ranking.textContent, hits.textContent]).toEqual(['none', 'none']);
    });

    it('is not a warning about one game', () => {
        const box = document.createElement('div');
        renderWarnings(box, silent, { unscored: 'no score for this game' }, false);
        expect(box.textContent).toBe('');
    });
});
