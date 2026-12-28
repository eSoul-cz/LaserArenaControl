/**
 * Dragging a person of a group: onto a team card, the "new team" cell or the people without a team in the drawer, or onto
 * a vest row of the page beside it. The drawer is a modal dialog, so the rows behind it are found by their rectangles.
 */
import { onBeforeUnmount, readonly, shallowRef } from 'vue';

export type DropTarget = { team: number | 'new' | 'none' } | { vest: number };

export interface PersonDrag {
    person: number;
    name: string;
    x: number;
    y: number;
    target: DropTarget | null;
}

/** A press becomes a drag after this many pixels (as on the vest list). */
const SLOP = 4;
/** Within this distance from the top or bottom of the window a drag scrolls the drawer. */
const EDGE = 64;

const inside = (box: DOMRect, x: number, y: number) => x >= box.left && x <= box.right && y >= box.top && y <= box.bottom;

function targetAt(x: number, y: number, panel: Element | null): DropTarget | null {
    if (!panel || inside(panel.getBoundingClientRect(), x, y)) {
        const drop = document.elementFromPoint(x, y)?.closest<HTMLElement>('[data-drop]')?.dataset.drop;
        if (!drop) return null;
        if (drop === 'new' || drop === 'none') return { team: drop };
        return { team: Number(drop.replace('team:', '')) };
    }
    for (const row of document.querySelectorAll<HTMLElement>('.app-vest-list__rows > [data-vest]')) {
        if (inside(row.getBoundingClientRect(), x, y)) return { vest: Number(row.dataset.vest) };
    }
    return null;
}

/** The nearest ancestor that scrolls. */
function scrollerOf(element: Element): Element | null {
    for (let node = element.parentElement; node; node = node.parentElement) {
        if (node.scrollHeight > node.clientHeight && /auto|scroll/.test(getComputedStyle(node).overflowY)) return node;
    }
    return null;
}

export function usePersonDrag(drop: (person: number, target: DropTarget) => void) {
    const drag = shallowRef<PersonDrag | null>(null);
    let stop: (() => void) | undefined;

    function end() {
        stop?.();
        stop = undefined;
        drag.value = null;
    }

    /** `pointerdown` on the handle or the name of a person. */
    function press(person: number, name: string, event: PointerEvent) {
        if (event.button !== 0 || !event.isPrimary) return;
        end();
        const handle = event.currentTarget as HTMLElement;
        const panel = handle.closest('dialog');
        // On a page (the tablet) the document scrolls; in the drawer only its own panel.
        const scroller = scrollerOf(handle) ?? (panel ? null : document.scrollingElement);
        const { pointerId, clientX: startX, clientY: startY } = event;
        let x = startX;
        let y = startY;
        let frame = 0;
        handle.setPointerCapture(pointerId);

        const place = () => (drag.value = { person, name, x, y, target: targetAt(x, y, panel) });
        function tick() {
            const speed = y < EDGE ? y - EDGE : Math.max(0, y - (window.innerHeight - EDGE));
            if (speed && scroller) {
                const before = scroller.scrollTop;
                scroller.scrollTop += speed / 4;
                if (scroller.scrollTop !== before) place();
            }
            frame = requestAnimationFrame(tick);
        }
        function onMove(move: PointerEvent) {
            if (move.pointerId !== pointerId) return;
            x = move.clientX;
            y = move.clientY;
            if (!drag.value && Math.hypot(x - startX, y - startY) < SLOP) return;
            if (!frame) frame = requestAnimationFrame(tick);
            place();
        }
        /** The click a finished drag ends with is nobody's. */
        function swallowClick() {
            const swallow = (click: MouseEvent) => {
                click.preventDefault();
                click.stopPropagation();
            };
            window.addEventListener('click', swallow, { capture: true, once: true });
            setTimeout(() => window.removeEventListener('click', swallow, true));
        }
        function onUp(up: PointerEvent) {
            if (up.pointerId !== pointerId) return;
            const state = drag.value;
            end();
            if (!state) return;
            swallowClick();
            if (state.target) drop(person, state.target);
        }
        function onCancel(cancel: PointerEvent) {
            if (cancel.pointerId === pointerId) end();
        }
        function onKey(key: KeyboardEvent) {
            if (key.key !== 'Escape' || !drag.value) return;
            key.preventDefault();
            key.stopPropagation();
            end();
            // The button is still pressed: its release ends in a click too.
            window.addEventListener('pointerup', swallowClick, { capture: true, once: true });
        }
        // On the window: another window may move or remove the row, and the handle then hears no release.
        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', onUp);
        window.addEventListener('pointercancel', onCancel);
        window.addEventListener('keydown', onKey, true);
        stop = () => {
            cancelAnimationFrame(frame);
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onUp);
            window.removeEventListener('pointercancel', onCancel);
            window.removeEventListener('keydown', onKey, true);
            if (handle.hasPointerCapture(pointerId)) handle.releasePointerCapture(pointerId);
        };
    }

    onBeforeUnmount(end);

    return { drag: readonly(drag), press };
}
