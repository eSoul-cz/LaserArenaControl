<script setup lang="ts">
import { langText } from '@/copy';
import { AppButton, AppColorButton, AppModal } from '@/design-system';
import { computed, onBeforeUnmount, onMounted, shallowRef } from 'vue';
import type { CustomerTablet, GroupsApi } from './api';
import './TabletSend.css';
import type { GroupStore } from './useGroupStore';

/** "Na tablet" in a group's header (G-34): which tablets there are, what they show now, sending and taking back. */
const props = defineProps<{ group: { id: number }; store: GroupStore }>();

const tablets = shallowRef<CustomerTablet[]>([]);
const open = shallowRef(false);
/** The tablet asked about before it is forgotten. */
const forgetting = shallowRef<number | null>(null);
const showing = computed(() => tablets.value.filter((tablet) => tablet.groupId === props.group.id));
/** The arena's only tablet shows the group: there is nowhere else to send it, and its name says nothing. */
const only = computed(() => tablets.value.length === 1 && showing.value.length === 1);
const address = `${window.location.origin}/public/tablet`;

async function read() {
    try {
        tablets.value = (await props.store.api.tablets()).tablets;
    } catch (error) {
        console.warn('The tablets cannot be read', error);
    }
}
async function write(task: (api: GroupsApi) => Promise<{ tablets: CustomerTablet[] }>) {
    const answer = await props.store.write(props.group.id, task);
    if (answer) tablets.value = answer.tablets;
    else void read();
}
function show() {
    open.value = true;
    forgetting.value = null;
    void read();
}

let stop: (() => void) | undefined;
onMounted(() => {
    stop = props.store.onTablets(() => void read());
    void read();
});
onBeforeUnmount(() => stop?.());

const shows = (tablet: CustomerTablet) => {
    if (tablet.groupId === props.group.id) return langText('sessionGroups.tablet.here');
    return tablet.groupId === null
        ? langText('sessionGroups.tablet.public')
        : langText('sessionGroups.tablet.other', { name: tablet.groupName ?? '' });
};
const seen = (tablet: CustomerTablet) =>
    tablet.online
        ? langText('sessionGroups.tablet.online')
        : langText('sessionGroups.tablet.offline', {
              time: new Date(tablet.lastSeen).toLocaleString(document.documentElement.lang || 'cs', {
                  dateStyle: 'short',
                  timeStyle: 'short',
              }),
          });
</script>

<template>
    <AppColorButton
        v-for="tablet in showing"
        :key="tablet.id"
        size="s"
        outline
        color="secondary"
        icon="tablet-screen-button"
        :aria-label="langText('sessionGroups.tablet.takeBack', { name: tablet.name })"
        @click="write((api) => api.takeBackTablet(tablet.id))"
        >{{
            only ? langText('sessionGroups.tablet.takeBackShort') : langText('sessionGroups.tablet.takeBack', { name: tablet.name })
        }}</AppColorButton
    >
    <AppButton v-if="!only" variant="ghost" size="s" @click="show">
        <i class="fa-solid fa-tablet-screen-button" aria-hidden="true"></i>
        {{ langText('sessionGroups.tablet.send') }}
    </AppButton>
    <Teleport to="body">
        <AppModal v-model:open="open" :title="langText('sessionGroups.tablet.send')">
            <ul v-if="tablets.length" class="app-tablet-send">
                <li v-for="tablet in tablets" :key="tablet.id">
                    <span class="app-tablet-send__who">
                        <strong>{{ tablet.name }}</strong>
                        <small>{{ shows(tablet) }} · {{ seen(tablet) }}</small>
                    </span>
                    <!-- A forgotten tablet has to be named again on the device: asked first. -->
                    <template v-if="forgetting === tablet.id">
                        <span class="app-tablet-send__ask" role="alert">{{ langText('sessionGroups.tablet.forgetAsk', { name: tablet.name }) }}</span>
                        <AppColorButton color="danger" @click="write((api) => api.forgetTablet(tablet.id))">{{
                            langText('sessionGroups.tablet.forgetYes')
                        }}</AppColorButton>
                        <AppColorButton outline color="secondary" @click="forgetting = null">{{
                            langText('sessionGroups.tablet.keep')
                        }}</AppColorButton>
                    </template>
                    <template v-else>
                        <AppColorButton
                            v-if="tablet.groupId === group.id"
                            outline
                            color="secondary"
                            @click="write((api) => api.takeBackTablet(tablet.id))"
                            >{{ langText('sessionGroups.tablet.back') }}</AppColorButton
                        >
                        <AppColorButton
                            v-else
                            :aria-label="langText('sessionGroups.tablet.sendNamed', { name: tablet.name })"
                            @click="write((api) => api.sendToTablet(group.id, tablet.id)).then(() => (open = false))"
                            >{{ langText('sessionGroups.tablet.sendShort') }}</AppColorButton
                        >
                        <AppColorButton
                            outline
                            color="danger"
                            icon="trash"
                            :label="langText('sessionGroups.tablet.forget', { name: tablet.name })"
                            @click="forgetting = tablet.id"
                        />
                    </template>
                </li>
            </ul>
            <p v-else>{{ langText('sessionGroups.tablet.none', { url: address }) }}</p>
        </AppModal>
    </Teleport>
</template>
