// @vitest-environment happy-dom
import { beforeAll, beforeEach, expect, test } from 'vitest';

import ResultsHiddenScreen from './resultsHidden';

beforeAll(() => {
    // The tips under the screen, which the layout of the gate sets.
    Object.assign(globalThis, { tips: [], tipsDefault: [], tipsCustom: [] });
    const box = () => new DOMRect(0, 0, 100, 20);
    Element.prototype.getBoundingClientRect = box;
    Range.prototype.getBoundingClientRect = box;
    window.matchMedia = () => ({ matches: true }) as MediaQueryList;
});
beforeEach(() => sessionStorage.clear());

function open(classes: string, html: string): HTMLDivElement {
    const content = document.createElement('div');
    content.className = `content results results-game-1 ${classes}`;
    content.innerHTML = html;
    document.body.replaceChildren(content);
    const screen = new ResultsHiddenScreen();
    screen.init(content, () => {});
    screen.animateIn();
    return content;
}

test('a registered player keeps the boxes of a guest after the blackout', () => {
    const content = open(
        'results-hidden hidden-classified',
        `<section class="players">
            <div class="player">
                <img class="player-avatar" src="/avatar/ABC">
                <div class="rank-name"><div class="rank"></div><div class="name">Registered</div></div>
                <div class="score"><span class="value">0</span></div>
            </div>
        </section>`,
    );
    const player = content.querySelector('.player')!;

    expect(player.querySelector('.name .marker')).not.toBeNull();
    expect(player.querySelectorAll('.marker')).toHaveLength(3);
    expect(player.textContent).not.toContain('Registered');
    expect(player.querySelector('img')!.hasAttribute('src')).toBe(false);
});

test('with reduced motion the players of the changing numbers are seen and the bars tell nothing', () => {
    const player = (score: number) => `<div class="player" data-team="1">
        <div class="position">1.</div><div class="name">P</div>
        <div class="score" data-score="${score}"><span class="value">${score}</span></div>
    </div>`;
    const content = open(
        'results-hidden hidden-reveal',
        `<section class="info"></section>
        <section class="players">${player(100)}${player(900)}</section>
        <section class="teams">
            <div class="team" data-team="1" style="height: 90%"><div class="score" data-score="900"><span class="value">900</span></div></div>
        </section>`,
    );

    // The message of the style that has it beside the numbers is not left pushed out of the screen.
    expect(content.querySelector('.info')!.classList.contains('hide')).toBe(false);
    expect(content.querySelectorAll('.player.animate-in')).toHaveLength(0);
    expect(content.querySelector<HTMLElement>('.team')!.style.height).not.toBe('90%');
});
