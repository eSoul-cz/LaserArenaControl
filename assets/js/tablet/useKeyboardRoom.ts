/**
 * The on-screen keyboard shrinks only what is visible, not the page (iPad, Android): the page gets as much room below, the
 * parts' bar and the dialogs keep out of its way (tablet.css), and the field typed into is brought above it.
 */
import { onBeforeUnmount } from 'vue';

/** More than a browser's own bars take: a keyboard is out. */
const KEYBOARD_PX = 120;

export function useKeyboardRoom(): void {
    const view = window.visualViewport;
    if (!view) return;
    const root = document.documentElement;
    let later = 0;

    function reveal(): void {
        const field = document.activeElement;
        if (!root.hasAttribute('data-keyboard') || !(field instanceof HTMLInputElement || field instanceof HTMLTextAreaElement)) return;
        const box = field.getBoundingClientRect();
        const top = view!.offsetTop;
        if (box.top >= top && box.bottom <= top + view!.height) return;
        window.scrollBy({ top: box.top - top - view!.height / 3 });
    }

    function measure(): void {
        // A zoom with fingers shows less of the page too: at its scale the visible part is as tall as before
        const hidden = Math.max(0, Math.round(window.innerHeight - view!.height * view!.scale));
        root.style.setProperty('--tablet-keyboard', `${hidden}px`);
        root.toggleAttribute('data-keyboard', hidden > KEYBOARD_PX);
        reveal();
    }

    // The keyboard comes after the focus does.
    const focused = () => {
        window.clearTimeout(later);
        later = window.setTimeout(reveal, 350);
    };
    view.addEventListener('resize', measure);
    document.addEventListener('focusin', focused);
    onBeforeUnmount(() => {
        window.clearTimeout(later);
        view.removeEventListener('resize', measure);
        document.removeEventListener('focusin', focused);
        root.removeAttribute('data-keyboard');
        root.style.removeProperty('--tablet-keyboard');
    });
}
