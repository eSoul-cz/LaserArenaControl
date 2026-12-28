<script setup lang="ts">
import { langText } from '@/copy';
import { AppAlert, AppButton, AppModal } from '@/design-system';
import { onBeforeUnmount, shallowRef, watch } from 'vue';
import type { GroupsApi, PhoneCodeAnswer } from './api';
import './PhoneCode.css';

/** "QR kód" of a group, in the drawer and on the tablet (G-35, G-61): the code customers join with by phone. */
const props = defineProps<{ group: { id: number; name: string }; api: GroupsApi }>();

const open = shallowRef(false);
const code = shallowRef<PhoneCodeAnswer | null>(null);
/** LAC itself did not answer: what is shown may be old. */
const failed = shallowRef(false);

async function read() {
    const id = props.group.id;
    try {
        const answer = await props.api.phoneCode(id);
        if (id !== props.group.id) return;
        code.value = answer;
        failed.value = false;
    } catch (error) {
        console.warn('The code for phones cannot be read', error);
        failed.value = true;
    }
}

let timer: ReturnType<typeof setTimeout> | undefined;
/* Asked again while shown: the code appears once LaserLiga answers, and the warning follows the connection. */
async function poll() {
    await read();
    clearTimeout(timer);
    if (open.value) timer = setTimeout(poll, 5_000);
}
watch(open, (shown) => (shown ? void poll() : clearTimeout(timer)));
watch(
    () => props.group.id,
    () => ((code.value = null), (open.value = false)),
);
onBeforeUnmount(() => {
    open.value = false;
    clearTimeout(timer);
});
</script>

<template>
    <AppButton variant="ghost" size="s" @click="open = true">
        <i class="fa-solid fa-qrcode" aria-hidden="true"></i>
        {{ langText('sessionGroups.phone.button') }}
    </AppButton>
    <Teleport to="body">
        <AppModal v-model:open="open" :title="group.name">
            <div class="app-phone-code">
                <AppAlert v-if="failed || (code && !code.working)" tone="danger">{{ langText('sessionGroups.phone.broken') }}</AppAlert>
                <template v-if="code?.qr">
                    <!-- eslint-disable-next-line vue/no-v-html -- an SVG LAC drew of the address -->
                    <div class="app-phone-code__qr" role="img" :aria-label="langText('sessionGroups.phone.qr')" v-html="code.qr"></div>
                    <p>{{ langText('sessionGroups.phone.scan') }}</p>
                </template>
                <p v-else-if="!code && !failed" role="status">{{ langText('sessionGroups.phone.loading') }}</p>
            </div>
        </AppModal>
    </Teleport>
</template>
