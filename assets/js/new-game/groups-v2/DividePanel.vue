<script setup lang="ts">
import { useNotifications } from '@/composables/useNotifications';
import { langText } from '@/copy';
import { activeTeams, announce, AppCollapse, AppColorButton, AppRadioChips, AppTextField, type SessionGroup } from '@/design-system';
import { computed, reactive, ref, shallowRef, watch } from 'vue';
import type { Divide, DividePlan } from './api';
import './DividePanel.css';
import { useDivide } from './useDivide';
import type { GroupStore } from './useGroupStore';

/**
 * Dividing into teams: whom, how many in a team, into which teams, at random or by strength. With the drawer's `store`
 * the panel divides itself: what it will do is said beforehand, in numbers (the same whoever is drawn where), and the
 * last division can be taken back. Without it (the tablet) `divide` asks for the division.
 */
const props = defineProps<{ group: SessionGroup; store?: GroupStore }>();
const emit = defineEmits<{ divide: [data: Divide] }>();

const open = ref(false);
const who = ref<'free' | 'all'>('free');
const where = ref<'fill' | 'new' | 'both'>('both');
const sizes = reactive({ typed: '' });
/** Two teams of everybody, unless the operator says otherwise. */
const fallback = computed(() => Math.max(1, Math.min(8, Math.ceil(props.group.persons.length / 2))));
const size = computed(() => Math.min(100, Math.max(1, Math.trunc(Number(sizes.typed)) || fallback.value)));
const request = computed<Divide>(() => ({
    who: who.value,
    size: size.value,
    fill: where.value !== 'new',
    create: where.value !== 'fill',
    fair: false,
}));

const plan = shallowRef<DividePlan | null>(null);
let asked = 0;
watch(
    () => props.store && open.value && [JSON.stringify(request.value), props.group.revision].join(),
    async (shown) => {
        const number = ++asked;
        if (!shown) return void (plan.value = null);
        try {
            const answer = await props.store!.api.dividePlan(props.group.id, request.value);
            if (number === asked) plan.value = answer;
        } catch (error) {
            if (number !== asked) return;
            plan.value = null;
            useNotifications().notifyError(error);
        }
    },
);

const preview = computed(() => {
    const answer = plan.value;
    if (!answer) return null;
    const teams = activeTeams(props.group);
    const paused = new Set([
        ...props.group.persons.filter((person) => person.paused).map((person) => person.id),
        ...teams.filter((team) => team.paused).flatMap((team) => team.people),
    ]);
    const all = who.value === 'all';
    if (!props.group.persons.some((person) => !paused.has(person.id) && (all || person.teamId === null))) {
        return { lines: [all ? langText('sessionGroups.divide.plan.nobody') : langText('sessionGroups.divide.plan.allIn')], possible: false };
    }

    const playing = teams.filter((team) => !team.paused);
    let filled = 0;
    let fresh = 0;
    let freshTeams = 0;
    const joined = [];
    for (const planned of answer.teams) {
        if (planned.teamId === null) {
            freshTeams++;
            fresh += planned.people.length;
            continue;
        }
        const team = playing.find((item) => item.id === planned.teamId);
        if (!team) continue;
        const joining = planned.people.filter((id) => !paused.has(id) && (all || !team.people.includes(id))).length;
        filled += joining;
        if (joining) joined.push(team);
    }
    // Everybody anew into new teams only: the teams of now end.
    const gone = all && where.value === 'new' ? playing.filter((team) => !team.people.some((id) => paused.has(id))) : [];
    const changed = gone.length ? [] : (all ? playing : joined).filter((team) => team.fixed || team.games > 0);
    const names = (list: typeof playing) => list.map((team) => team.name).join(', ');

    const lines = [];
    if (filled) lines.push(langText('sessionGroups.divide.plan.filled', { count: String(filled) }));
    if (fresh) lines.push(langText('sessionGroups.divide.plan.fresh', { teams: String(freshTeams), count: String(fresh) }));
    if (answer.left.length) lines.push(langText('sessionGroups.divide.plan.left', { count: String(answer.left.length) }));
    if (changed.length) lines.push(langText('sessionGroups.divide.plan.played', { teams: names(changed) }));
    if (gone.length) lines.push(langText('sessionGroups.divide.plan.gone', { teams: names(gone) }));
    return { lines, possible: filled + fresh > 0 };
});

const drawer = props.store && useDivide(props.store, () => props.group);
const divided = computed(() => drawer?.divided.value);
const possible = computed(() => (props.store ? !!preview.value?.possible : props.group.persons.length > 1));

function run(fair: boolean) {
    const data = { ...request.value, fair };
    if (drawer) void drawer.divide(data);
    else emit('divide', data);
    // The teams are what to look at now
    open.value = false;
}

async function takeBack() {
    if (await drawer!.undo()) announce(langText('sessionGroups.divide.undone'));
}
</script>

<template>
    <AppCollapse
        v-model:open="open"
        :label="langText('sessionGroups.divide.title')"
        color="purple"
        open-icon="angle-up"
        closed-icon="angle-down"
        lazy
    >
        <div class="app-divide">
            <AppRadioChips
                v-model="who"
                :label="langText('sessionGroups.divide.who')"
                :options="[
                    { value: 'free', label: langText('sessionGroups.divide.free') },
                    { value: 'all', label: langText('sessionGroups.divide.all') },
                ]"
            />
            <AppTextField
                v-model="sizes.typed"
                class="app-divide__size"
                type="number"
                min="1"
                :placeholder="String(fallback)"
                :label="langText('sessionGroups.divide.size')"
            />
            <AppRadioChips
                v-model="where"
                :label="langText('sessionGroups.divide.where')"
                :options="[
                    { value: 'fill', label: langText('sessionGroups.divide.fill') },
                    { value: 'new', label: langText('sessionGroups.divide.new') },
                    { value: 'both', label: langText('sessionGroups.divide.both') },
                ]"
            />
            <div v-if="store" class="app-divide__plan" role="status">
                <p v-for="line in preview?.lines" :key="line">{{ line }}</p>
            </div>
            <div class="app-divide__go">
                <AppColorButton color="purple" icon="shuffle" :disabled="!possible" @click="run(false)">{{
                    langText('sessionGroups.divide.random')
                }}</AppColorButton>
                <AppColorButton color="success" icon="star" :disabled="!possible" @click="run(true)">{{
                    langText('sessionGroups.divide.fair')
                }}</AppColorButton>
            </div>
        </div>
    </AppCollapse>
    <div v-if="divided" class="app-divide__done" role="status">
        <span>{{ langText('sessionGroups.divide.done', { count: String(divided.people) }) }}</span>
        <AppColorButton outline color="secondary" size="s" icon="rotate-left" @click="takeBack">{{
            langText('sessionGroups.divide.undo')
        }}</AppColorButton>
    </div>
</template>
