<script setup lang="ts" generic="T extends string">
import { useId, useTemplateRef } from 'vue';
import './AppTabs.css';

/**
 * Parts of one thing as tabs (the APG tabs pattern): the arrows, Home and End move and choose; the panel is the default
 * slot. A tab may carry a count with what it counts, for those who do not see it.
 */
const props = defineProps<{
    label: string;
    tabs: readonly { id: T; label: string; count?: number; countLabel?: string }[];
}>();
const model = defineModel<T>({ required: true });
defineSlots<{ default?: (scope: { tab: T }) => unknown }>();

const id = useId();
const list = useTemplateRef<HTMLDivElement>('list');

function onKeydown(event: KeyboardEvent) {
    const at = props.tabs.findIndex((tab) => tab.id === model.value);
    const count = props.tabs.length;
    const next = { ArrowRight: at + 1, ArrowLeft: at - 1 + count, Home: 0, End: count - 1 }[event.key];
    if (next === undefined) return;
    event.preventDefault();
    model.value = props.tabs[next % count]!.id;
    list.value?.querySelectorAll<HTMLElement>('[role="tab"]')[next % count]?.focus();
}
</script>

<template>
    <div class="app-tabs">
        <div ref="list" class="app-tabs__list" role="tablist" :aria-label="label" @keydown="onKeydown">
            <button
                v-for="tab in tabs"
                :id="`${id}-${tab.id}`"
                :key="tab.id"
                type="button"
                role="tab"
                class="app-tabs__tab"
                :aria-selected="tab.id === model"
                :aria-controls="`${id}-panel`"
                :tabindex="tab.id === model ? 0 : -1"
                @click="model = tab.id"
            >
                {{ tab.label }}
                <span v-if="tab.count" class="app-tabs__count" aria-hidden="true">{{ tab.count }}</span>
                <span v-if="tab.count && tab.countLabel" class="visually-hidden">{{ tab.countLabel }}</span>
            </button>
        </div>
        <div :id="`${id}-panel`" class="app-tabs__panel" role="tabpanel" :aria-labelledby="`${id}-${model}`">
            <slot :tab="model" />
        </div>
    </div>
</template>
