<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { langText, langTextPlural } from '../../../copy';
import { announce } from '../announce';
import '../AppField/AppField.css';
import AppModal from '../AppModal/AppModal.vue';
import AppTextField from '../AppTextField/AppTextField.vue';
import type { PlayerRecord } from '../gameTypes';
import './AppUserSearch.css';

/**
 * Looks a registered player up by name, code or whole e-mail. The page searches (local and public together, after a pause
 * in the typing) and hands the answers in; the query starts as the row's name, selected so that typing replaces it. ↓ goes
 * from the field into the list, ↑ ↓ move in it, Enter or a press picks; Enter in the field picks the only result of a
 * finished search. A tap beside the dialog does not close it.
 */
const props = defineProps<{ results: readonly PlayerRecord[]; loading: boolean }>();
const emit = defineEmits<{ pick: [result: PlayerRecord]; close: [] }>();
const open = defineModel<boolean>('open', { default: false });
const query = defineModel<string>('query', { default: '' });

const none = computed(() => !props.loading && query.value.trim() !== '' && props.results.length === 0);
// What the search found, said once it is complete.
watch(
    () => props.loading,
    (loading) => {
        if (loading || !open.value || !query.value.trim()) return;
        const count = props.results.length;
        announce(
            count ? langTextPlural('dialogs.search.found.one', 'dialogs.search.found.plural', count, { count }) : langText('dialogs.search.none'),
        );
    },
);

/** The field takes the focus first after each opening: only then is the row's name selected. */
let opened = true;
watch(open, (value) => (opened ||= value), { flush: 'sync' });
function selectName(event: FocusEvent) {
    if (!opened) return;
    opened = false;
    const field = event.target as HTMLInputElement;
    // WebKit puts its caret after the focus event: the selection made inside it would be lost.
    void nextTick(() => field.select());
}
function enter() {
    const [only, ...more] = props.results;
    if (only && !more.length && !props.loading) pick(only);
}

const root = ref<HTMLElement>();
const buttons = () => [...(root.value?.querySelectorAll<HTMLButtonElement>('.app-user-search__result') ?? [])];
function down() {
    buttons()[0]?.focus();
}
function move(event: KeyboardEvent) {
    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
    event.preventDefault();
    const list = buttons();
    const next = list.indexOf(event.currentTarget as HTMLButtonElement) + (event.key === 'ArrowDown' ? 1 : -1);
    if (next < 0) root.value?.querySelector('input')?.focus();
    else list[Math.min(next, list.length - 1)]?.focus();
}
function pick(result: PlayerRecord) {
    emit('pick', result);
    open.value = false;
}
</script>

<template>
    <AppModal v-model:open="open" class="app-user-search" :title="langText('dialogs.search.title')" @close="emit('close')">
        <div ref="root" class="app-user-search__body">
            <AppTextField
                v-model="query"
                class="app-field"
                type="search"
                autofocus
                autocomplete="off"
                enterkeyhint="search"
                :label="langText('dialogs.search.label')"
                :placeholder="langText('dialogs.search.placeholder')"
                @keydown.down.prevent="down"
                @focus="selectName"
                @keydown.enter.prevent="enter"
            />
            <ul v-if="results.length" class="app-user-search__results" :aria-label="langText('dialogs.search.results')">
                <li v-for="result in results" :key="result.code">
                    <button type="button" class="app-user-search__result" @click="pick(result)" @keydown="move">
                        {{ result.code }}: {{ result.nickname }}
                    </button>
                </li>
            </ul>
            <p v-if="loading" class="app-user-search__state">
                <i class="fa-solid fa-spinner app-user-search__spinner" aria-hidden="true"></i>
                {{ langText('dialogs.search.searching') }}
            </p>
            <p v-else-if="none" class="app-user-search__state">{{ langText('dialogs.search.none') }}</p>
        </div>
    </AppModal>
</template>
