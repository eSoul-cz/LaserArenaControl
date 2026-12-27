<script setup lang="ts">
import { langText } from '@/copy';
import type { TeamDef } from '@/design-system';
import NotificationStack from '@/layouts/NotificationStack.vue';
import type { ShellProps } from '@/payload/types';
import TabletGroup from '@/tablet/TabletGroup.vue';
import TabletName from '@/tablet/TabletName.vue';
import '@/tablet/tablet.css';
import { useKeyboardRoom } from '@/tablet/useKeyboardRoom';
import { useTabletDevice } from '@/tablet/useTabletDevice';
import { Head, usePage } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted } from 'vue';

/**
 * The customers' tablet (/public/tablet): today's public page until the operator sends a group to it, then that group only,
 * until it is taken back, archived or replaced.
 */
defineProps<{ vests: number[]; teams: TeamDef[] }>();

const shell = usePage<{ shell: ShellProps }>().props.shell;
const device = useTabletDevice(shell.eventsUrl);
useKeyboardRoom();
// The dialogs and lists open outside the page's own element: what holds for the tablet holds for the whole document.
onMounted(() => document.body.classList.add('app-tablet-mode'));
onBeforeUnmount(() => document.body.classList.remove('app-tablet-mode'));
</script>

<template>
    <Head :title="langText('tablet.title')" />
    <TabletName v-if="!device.identity.value" @name="device.register" />
    <p v-else-if="device.sent.value === undefined" class="app-tablet__waiting" role="status">{{ langText('tablet.loading') }}</p>
    <iframe v-else-if="device.sent.value === null" src="/public" class="app-tablet__public" :title="langText('tablet.public')"></iframe>
    <div v-else class="app-tablet">
        <header class="app-tablet__bar">
            <span class="app-tablet__logo">{{ shell.appName }}</span>
            <span v-if="device.offline.value" class="app-tablet__offline" role="status">{{ langText('tablet.offline') }}</span>
            <span class="app-tablet__device">{{ device.identity.value.name }}</span>
        </header>
        <TabletGroup
            :key="device.sent.value.token"
            :sent="device.sent.value"
            :teams="teams"
            :vests="vests"
            :events-url="shell.eventsUrl"
            :wake="device.wake.value"
            @lost="device.refresh"
        />
    </div>
    <NotificationStack />
</template>
