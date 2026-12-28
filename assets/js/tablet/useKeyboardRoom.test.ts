// @vitest-environment happy-dom
import { afterEach, expect, it, vi } from 'vitest';
import { createApp, h } from 'vue';
import { useKeyboardRoom } from './useKeyboardRoom';

afterEach(() => vi.unstubAllGlobals());

it('takes a keyboard for what hides the page, not a zoom with fingers', () => {
    const view = Object.assign(new EventTarget(), { height: window.innerHeight, scale: 1, offsetTop: 0 });
    vi.stubGlobal('visualViewport', view);
    const app = createApp({
        setup() {
            useKeyboardRoom();
            return () => h('div');
        },
    });
    app.mount(document.createElement('div'));
    const resized = (height: number, scale: number) => {
        Object.assign(view, { height, scale });
        view.dispatchEvent(new Event('resize'));
        return document.documentElement.hasAttribute('data-keyboard');
    };

    expect(resized(window.innerHeight / 2, 2)).toBe(false);
    expect(resized(window.innerHeight / 2, 1)).toBe(true);
    app.unmount();
});
