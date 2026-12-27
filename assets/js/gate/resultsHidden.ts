import GateScreen from './gateScreen';
import {PlayerData} from '../components/gate/types';
import ResultsAnimation, {AnimationState} from '../components/gate/animateResults';
import {dropHighlights} from '../components/gate';

const gameResultsExp = /results-game-(\d+)/;
const styleExp = /hidden-(reveal|message|podium|classified)/;

export default class ResultsHiddenScreen implements GateScreen {
	content: HTMLDivElement;
	private removePreviousContent: () => void;
	private animation: HiddenResultsAnimation | null = null;
	private reveal: ReturnType<typeof setTimeout> | null = null;

	init(content: HTMLDivElement, removePreviousContent: () => void): void {
		this.content = content;
		this.removePreviousContent = removePreviousContent;
	}

	animateIn(): void {
		this.content.classList.add('content', 'in');
		// The tips under the screen may still be highlights of the results shown before it.
		dropHighlights();

		setTimeout(() => {
			this.removePreviousContent();
			this.content.classList.remove('in');
		}, 2000);

		const overlay = this.content.querySelector<HTMLElement>('.hidden-overlay');
		if (overlay) {
			const content = this.content;
			this.reveal = setTimeout(() => {
				content.classList.add('revealed');
			}, Number(overlay.dataset.after) * 1000);
		}

		if (this.content.querySelector('.player') && /hidden-(reveal|message)/.test(this.content.className)) {
			this.animation = new HiddenResultsAnimation(this.content);
			if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
				this.animation.still();
			} else {
				this.animation.start();
			}
			// Only now: before this the rows hold the real numbers.
			this.content.classList.add('animated');
		}
	}

	animateOut(): void {
		this.content.classList.add('out');
		this.stop();
	}

	isSame(active: GateScreen): boolean {
		if (!(active instanceof ResultsHiddenScreen)) {
			return false;
		}
		return [gameResultsExp, styleExp].every(exp => {
			const matchNew = this.content.className.match(exp);
			const matchActive = active.content.className.match(exp);
			return matchNew !== null && matchActive !== null && matchNew[1] === matchActive[1];
		});
	}

	showTimer(): boolean {
		return false;
	}

	clear() {
		this.stop();
		this.content = undefined;
	}

	private stop(): void {
		this.animation?.stop();
		if (this.reveal !== null) {
			clearTimeout(this.reveal);
			this.reveal = null;
		}
	}
}

/** The animation of the results with made-up numbers: they never settle. */
class HiddenResultsAnimation extends ResultsAnimation {

    start() {
        super.start();
        this.showInfo();
    }

    hideInfo() {
        this.info?.classList.add('hide');
    }

    /** Stopped, the rows stay as they are: the final numbers are never drawn. */
    protected animationDone() {
    }

    /** One made-up value of everything, for a screen that must not move. */
    still(): void {
        for (const playerData of this.playersData) {
            this.updatePlayerIteration(playerData, undefined);
        }
        for (const team of this.teamsData.values()) {
            team.scoreValueEl.innerText = Math.round(team.currentScore).toLocaleString();
        }
    }

    protected updatePlayerIteration(playerData: PlayerData, state: AnimationState) {
        // Add a random realistic value to a player
        // The "realistic" value is achieved by limittin the score between min and max scores
        // It the current score approaches the min score, the probability to increase the score should be higher and vice versa
        playerData.currentScore += this.randomIncrement(playerData.currentScore, this.scoreRange.min, this.scoreRange.max);
        playerData.scoreValueEl.innerText = Math.round(playerData.currentScore).toLocaleString();

        // Add player's score to its team
        if (this.teamsData.has(playerData.team)) {
            this.teamsData.get(playerData.team).currentScore += playerData.currentScore;
        }

        // Update lives if necessary
        if (playerData.lives) {
            playerData.lives.current += this.randomIncrement(playerData.lives.current, 0, playerData.lives.start);
            playerData.lives.current = Math.min(playerData.lives.start, Math.max(0, playerData.lives.current));
            playerData.lives.el.innerText = Math.round(playerData.lives.current).toLocaleString();
        }

        // Update ammo if necessary
        if (playerData.ammo) {
            playerData.ammo.current += this.randomIncrement(playerData.ammo.current, 0, playerData.ammo.start);
            playerData.ammo.current = Math.min(playerData.ammo.start, Math.max(0, playerData.ammo.current));
            playerData.ammo.el.innerText = Math.round(playerData.ammo.current).toLocaleString();
        }

        // Update accuracy if necessary
        if (playerData.accuracy) {
            playerData.accuracy.current += this.randomIncrement(playerData.accuracy.current, 0, 100, 10);
            playerData.accuracy.current = Math.min(100, Math.max(0, playerData.accuracy.current));
            updateAccuracySVG(playerData);
        }
    }

    private randomIncrement(current: number, min: number, max: number, maxStep: number = 250): number {
        // Players with the same score: any range serves, the numbers are made up.
        if (max <= min) {
            max = min + 1000;
        }
        const ratio = (current - min) / (max - min);
        const isNegative = Math.random() < ratio;
        const magnitude = Math.random() * maxStep;
        return Math.round(isNegative ? -magnitude : magnitude);
    }

}
