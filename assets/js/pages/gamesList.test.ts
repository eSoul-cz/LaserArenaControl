// @vitest-environment happy-dom
import { expect, it, vi } from 'vitest';
import { setGameGroup } from '../api/endpoints/games';
import initGamesList from './gamesList';

vi.mock('bootstrap', () => ({
    Modal: class {
        show() {}
    },
    Tooltip: { getOrCreateInstance: () => ({ setContent() {} }) },
}));
vi.mock('../datePickers', () => ({ default: () => {} }));
vi.mock('../loaders', () => ({ startLoading: vi.fn(), stopLoading: vi.fn() }));
vi.mock('../api/endpoints/games', () => ({
    changeGameMode: vi.fn(),
    recalcGameSkill: vi.fn(),
    reimportResults: vi.fn(),
    setGameGroup: vi.fn(async () => ({})),
    syncGame: vi.fn(),
}));
vi.mock('../api/endpoints/gameGroups', () => ({ createGameGroup: vi.fn(), getGameGroups: vi.fn(async () => []) }));
vi.mock('../api/endpoints/tasks', () => ({ planGameHighlightsTask: vi.fn(), planGamePrecacheTask: vi.fn() }));
vi.mock('../includes/notifications', () => ({ triggerNotificationError: vi.fn() }));

// The markup of templates/pages/games-list/index.latte: two games of two groups, both checked
document.body.innerHTML = `
    <input type="checkbox" id="game-select-check-all">
    <input type="checkbox" class="game-select-check" value="a1" data-group="1" data-groupname="A">
    <input type="checkbox" class="game-select-check" value="b1" data-group="2" data-groupname="B">
    <div id="bulk-actions"><button class="select-group" data-label="Skupina">Skupina</button></div>
    <div class="modal" id="game-group-modal">
        <select id="group-select"><option value="">Bez skupiny</option><option value="new">Nová skupina</option></select>
        <div class="d-none" id="group-name"><input type="text"></div>
        <button type="button" id="group-save" data-bs-dismiss="modal">Uložit</button>
    </div>`;

const settle = () => new Promise((resolve) => setTimeout(resolve));

it('gives games a group from "Uložit" only: closing the dialog changes nothing', async () => {
    initGamesList();
    for (const check of document.querySelectorAll<HTMLInputElement>('.game-select-check')) check.click();
    document.querySelector<HTMLButtonElement>('.select-group')!.click();
    await settle();

    // The cross, Escape and the backdrop
    document.getElementById('game-group-modal')!.dispatchEvent(new Event('hide.bs.modal'));
    await settle();
    expect(setGameGroup).not.toHaveBeenCalled();

    document.getElementById('group-save')!.click();
    await settle();
    expect(vi.mocked(setGameGroup).mock.calls).toEqual([
        ['a1', 0],
        ['b1', 0],
    ]);
});
