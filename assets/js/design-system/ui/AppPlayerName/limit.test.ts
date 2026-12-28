// @vitest-environment happy-dom
import { loadTexts } from '@/copy';
import { expect, it, vi } from 'vitest';
import { createApp, h, nextTick, ref } from 'vue';
import AppPlayerName from './AppPlayerName.vue';

vi.mock('@/design-system/ui/announce', async (original) => ({ ...(await original()), announce: vi.fn() }));
await loadTexts(['setup']);

it('stops typing at the limit and keeps a longer paste whole and marked, never cut', async () => {
    const value = ref('Bartoloměj Vavřinec ');
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({
        render: () =>
            h(AppPlayerName, {
                label: 'Jméno',
                maxlength: 20,
                softLimit: true,
                modelValue: value.value,
                'onUpdate:modelValue': (text: string) => (value.value = text),
            }),
    });
    app.mount(host);
    const input = host.querySelector('input')!;
    const typed = new InputEvent('beforeinput', { inputType: 'insertText', data: 'N', cancelable: true });
    input.setSelectionRange(20, 20);
    input.dispatchEvent(typed);
    expect(typed.defaultPrevented).toBe(true);
    expect(input.getAttribute('maxlength')).toBeNull();

    input.value = 'Bartoloměj Vavřinec Novotný';
    input.dispatchEvent(new InputEvent('input', { inputType: 'insertFromPaste' }));
    await nextTick();
    expect(value.value).toBe('Bartoloměj Vavřinec Novotný');
    expect(input.getAttribute('aria-invalid')).toBe('true');
    expect(host.textContent).toContain('27/20');
    app.unmount();
    host.remove();
});

it('cuts what an Android keyboard composed past the limit, which no beforeinput can stop', async () => {
    const value = ref('Bartoloměj Vavřin');
    const host = document.body.appendChild(document.createElement('div'));
    const app = createApp({
        render: () =>
            h(AppPlayerName, {
                label: 'Jméno',
                maxlength: 20,
                softLimit: true,
                modelValue: value.value,
                'onUpdate:modelValue': (text: string) => (value.value = text),
            }),
    });
    app.mount(host);
    const input = host.querySelector('input')!;
    input.dispatchEvent(new CompositionEvent('compositionstart'));
    input.value = 'Bartoloměj Vavřinovič';
    input.dispatchEvent(new InputEvent('input', { inputType: 'insertCompositionText' }));
    input.dispatchEvent(new CompositionEvent('compositionend'));
    await nextTick();

    expect([value.value, input.value]).toEqual(['Bartoloměj Vavřinovi', 'Bartoloměj Vavřinovi']);
    app.unmount();
    host.remove();
});
