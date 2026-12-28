<script setup lang="ts">
import { langText } from '@/copy';
import { AppCheckbox, AppColorButton, AppPlayerPills, type GamePlayer, type SessionGame, type TeamDef } from '@/design-system';
import { computed, ref, shallowReactive, useId } from 'vue';
import './PlayedGame.css';
import { pill } from './sides';

/** A played game of the group, unfolding into its results, where they can be given to who really played. */
const props = defineProps<{ game: SessionGame; teams: TeamDef[] }>();
const emit = defineEmits<{ who: [player: GamePlayer]; swap: [first: GamePlayer, second: GamePlayer] }>();

const id = useId();
const open = ref(false);
/** By vest. */
const selected = shallowReactive(new Set<number>());
const pair = computed(() => props.game.players.filter((player) => selected.has(player.vest)));
const time = computed(() =>
    props.game.start === null
        ? ''
        : new Date(props.game.start).toLocaleTimeString(document.documentElement.lang || 'cs', { hour: '2-digit', minute: '2-digit' }),
);
const score = computed(() =>
    props.game.solo ? '' : props.game.sides.map((side) => [side.name, side.score].filter((part) => part !== null).join(' ')).join(' × '),
);

/**
 * A result belongs to a person of the group, so two of them can change places. A guest of another group or a player who
 * is nobody has none here: LAC would leave one row without its person and give their result away.
 */
const swappable = computed(() => pair.value.length === 2 && pair.value.every((player) => player.personId !== null));

function swap() {
    const [first, second] = pair.value;
    if (!first || !second || !swappable.value) return;
    selected.clear();
    emit('swap', first, second);
}
</script>

<template>
    <li class="app-played-game">
        <h4 class="app-played-game__heading">
            <button type="button" class="app-played-game__head" :aria-expanded="open" :aria-controls="id" @click="open = !open">
                <span class="app-played-game__number">{{ langText('sessionGroups.play.number', { number: String(game.number) }) }}</span>
                <span class="app-played-game__meta">{{ [time, game.mode].filter(Boolean).join(' · ') }}</span>
                <i class="fa-solid" :class="open ? 'fa-angle-up' : 'fa-angle-down'" aria-hidden="true"></i>
            </button>
        </h4>
        <p v-if="score" class="app-played-game__score">{{ score }}</p>
        <AppPlayerPills :players="game.players.map((player) => pill(teams, player.name, player.color))" />
        <div v-show="open" :id="id" class="app-played-game__body">
            <table>
                <thead>
                    <tr>
                        <th scope="col">{{ langText('sessionGroups.play.select') }}</th>
                        <th scope="col">{{ langText('sessionGroups.add.name') }}</th>
                        <th scope="col">{{ langText('sessionGroups.add.vest') }}</th>
                        <th scope="col">{{ langText('sessionGroups.play.score') }}</th>
                        <th scope="col">
                            <span class="visually-hidden">{{ langText('sessionGroups.pay.actions') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="player in game.players" :key="player.vest">
                        <td>
                            <AppCheckbox
                                :model-value="selected.has(player.vest)"
                                @update:model-value="$event ? selected.add(player.vest) : selected.delete(player.vest)"
                            >
                                <template #label>
                                    <span class="visually-hidden">{{ langText('sessionGroups.play.selectNamed', { name: player.name }) }}</span>
                                </template>
                            </AppCheckbox>
                        </td>
                        <th scope="row">{{ player.name }}</th>
                        <td>{{ player.vest }}</td>
                        <td>{{ player.score }}</td>
                        <td>
                            <AppColorButton
                                size="s"
                                outline
                                color="secondary"
                                :aria-label="langText('sessionGroups.play.whoNamed', { name: player.name })"
                                @click="emit('who', player)"
                                >{{ langText('sessionGroups.play.who') }}</AppColorButton
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
            <AppColorButton size="s" icon="shuffle" :disabled="!swappable" @click="swap">{{ langText('sessionGroups.play.swap') }}</AppColorButton>
            <p v-if="pair.length === 2 && !swappable" class="app-played-game__note">{{ langText('sessionGroups.play.swapOnly') }}</p>
        </div>
    </li>
</template>
