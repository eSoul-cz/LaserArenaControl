<script setup lang="ts">
import { useNotifications } from '@/composables/useNotifications';
import { langText } from '@/copy';
import { AppCheckbox, AppColorButton, AppModal, AppPlayerPills, type SessionGroup, type TeamDef } from '@/design-system';
import { computed, shallowRef, useId } from 'vue';
import { useResultBoard } from '../useResultBoard';
import './RankingSection.css';
import { pill } from './sides';
import type { GroupStore } from './useGroupStore';
import type { VestPeople } from './useVestPeople';

/** "Pořadí", first in "Hry": announcing and printing it, hiding the group's results, and the ranking itself. */
const props = defineProps<{
    group: SessionGroup;
    store: GroupStore;
    people: VestPeople;
    teams: TeamDef[];
}>();

/** People shown before "Celé pořadí". */
const SHOWN = 5;

const id = useId();
const all = shallowRef(false);
const ranked = computed(() => props.group.ranking.people);
const shown = computed(() => (all.value ? ranked.value : ranked.value.slice(0, SHOWN)));

/** The level the operator sees instead of the number: the stars a vest of this person would get. */
const levels = computed(() => new Map(props.group.persons.map((person) => [person.id, Number(props.people.skillOf(props.group, person) ?? 0)])));

const hidden = computed({
    get: () => props.group.resultsHidden,
    set: (value) => void props.store.write(props.group.id, (api) => api.hideResults(props.group.id, value)),
});

const asking = shallowRef(false);
/** Read with each question: the gate's switch may have been used meanwhile, here or in another window. */
const gateHides = shallowRef(false);
async function ask() {
    gateHides.value = await props.store.api.gateHiding().then(
        (status) => status.hidden,
        () => false,
    );
    asking.value = true;
}
const question = computed(() => {
    if (gateHides.value) return langText('sessionGroups.rank.announceGate');
    return props.group.resultsHidden ? langText('sessionGroups.rank.announceHidden') : langText('sessionGroups.rank.announceShown');
});
async function announce() {
    asking.value = false;
    const done = await props.store.write(props.group.id, (api) => api.announce(props.group.id));
    if (done) useNotifications().notify({ type: 'success', content: langText('sessionGroups.rank.announced') });
}

const board = useResultBoard();
</script>

<template>
    <section class="app-group-ranking" :aria-labelledby="`${id}-title`">
        <h3 :id="`${id}-title`">{{ langText('sessionGroups.rank.title') }}</h3>
        <div class="app-group-ranking__actions">
            <AppColorButton color="warning" icon="bullhorn" :disabled="!ranked.length" @click="ask">{{
                langText('sessionGroups.rank.announce')
            }}</AppColorButton>
            <AppColorButton color="info" icon="print" :disabled="!ranked.length" @click="board.print(`/groups/${group.id}/print`)">{{
                langText('sessionGroups.rank.print')
            }}</AppColorButton>
        </div>
        <AppCheckbox
            v-model="hidden"
            :label="langText('sessionGroups.rank.hide')"
            :hint="`${langText('sessionGroups.rank.hideHint')} ${langText('setup.hiding.note')}`"
        />

        <template v-if="ranked.length">
            <div
                v-if="group.ranking.teams.length"
                class="app-group-ranking__scroll"
                role="region"
                tabindex="0"
                :aria-label="langText('sessionGroups.rank.teams')"
            >
                <table>
                    <caption>
                        {{
                            langText('sessionGroups.rank.teams')
                        }}
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">#</th>
                            <th scope="col">{{ langText('sessionGroups.rank.team') }}</th>
                            <th scope="col">
                                <abbr :title="langText('sessionGroups.rank.games')">{{ langText('sessionGroups.rank.gamesShort') }}</abbr>
                            </th>
                            <th scope="col">
                                <abbr :title="langText('sessionGroups.rank.wins')">{{ langText('sessionGroups.rank.winsShort') }}</abbr>
                            </th>
                            <th scope="col">
                                <abbr :title="langText('sessionGroups.rank.draws')">{{ langText('sessionGroups.rank.drawsShort') }}</abbr>
                            </th>
                            <th scope="col">
                                <abbr :title="langText('sessionGroups.rank.losses')">{{ langText('sessionGroups.rank.lossesShort') }}</abbr>
                            </th>
                            <th scope="col" class="app-group-ranking__number">{{ langText('sessionGroups.rank.points') }}</th>
                            <th scope="col" class="app-group-ranking__number">{{ langText('sessionGroups.rank.score') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="team in group.ranking.teams" :key="team.place">
                            <td>{{ team.place }}.</td>
                            <th scope="row"><AppPlayerPills :players="[pill(teams, team.name, team.color)]" /></th>
                            <td>{{ team.games }}</td>
                            <td>{{ team.wins }}</td>
                            <td>{{ team.draws }}</td>
                            <td>{{ team.losses }}</td>
                            <td class="app-group-ranking__number">
                                <strong>{{ team.points }}</strong>
                            </td>
                            <td class="app-group-ranking__number">{{ team.score.toLocaleString('cs') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <table :id="`${id}-people`">
                <caption>
                    {{
                        langText('sessionGroups.rank.people')
                    }}
                    <span class="app-group-ranking__note">– {{ langText('sessionGroups.rank.peopleNote') }}</span>
                </caption>
                <thead>
                    <tr>
                        <th scope="col">#</th>
                        <th scope="col">{{ langText('sessionGroups.rank.name') }}</th>
                        <th scope="col">{{ langText('sessionGroups.rank.level') }}</th>
                        <th scope="col" class="app-group-ranking__number">{{ langText('sessionGroups.rank.played') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="person in shown" :key="person.place">
                        <td>{{ person.place }}.</td>
                        <th scope="row">{{ person.name }}</th>
                        <td>
                            <span
                                v-if="person.personId !== null && levels.get(person.personId)"
                                class="app-group-ranking__stars"
                                role="img"
                                :aria-label="langText('sessionGroups.rank.levelOf', { level: String(levels.get(person.personId)) })"
                            >
                                <i v-for="star in levels.get(person.personId)" :key="star" class="fa-solid fa-star" aria-hidden="true"></i>
                            </span>
                            <span v-else>–</span>
                        </td>
                        <td class="app-group-ranking__number">{{ person.games }}</td>
                    </tr>
                </tbody>
            </table>
            <AppColorButton
                v-if="ranked.length > SHOWN"
                class="app-group-ranking__all"
                outline
                size="s"
                :aria-expanded="all"
                :aria-controls="`${id}-people`"
                @click="all = !all"
                >{{
                    all ? langText('sessionGroups.rank.less') : langText('sessionGroups.rank.all', { count: String(ranked.length) })
                }}</AppColorButton
            >
        </template>
        <p v-else class="app-group-ranking__note">{{ langText('sessionGroups.rank.empty') }}</p>

        <Teleport to="body">
            <AppModal :open="asking" :title="langText('sessionGroups.rank.announce')" @update:open="asking = $event">
                <p>{{ question }}</p>
                <template #footer>
                    <AppColorButton color="secondary" @click="asking = false">{{ langText('sessionGroups.cancel') }}</AppColorButton>
                    <AppColorButton color="warning" icon="bullhorn" @click="announce">{{
                        langText('sessionGroups.rank.announceOnGate')
                    }}</AppColorButton>
                </template>
            </AppModal>
        </Teleport>
    </section>
</template>
