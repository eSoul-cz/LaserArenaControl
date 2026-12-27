import GateScreen from './gateScreen';
import {PlayerData} from '../components/gate/types';
import ResultsAnimation, {AnimationState, updateAccuracySVG} from '../components/gate/animateResults';
import {dropHighlights} from '../components/gate';

const gameResultsExp = /results-game-(\d+)/;
const styleExp = /hidden-(reveal|message|podium|classified)/;

export default class ResultsHiddenScreen implements GateScreen {
	content: HTMLDivElement;
	private removePreviousContent: () => void;
	private animation: HiddenResultsAnimation | null = null;
	private reveal: ReturnType<typeof setTimeout> | null = null;
	private blackout: Blackout | null = null;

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

		if (/hidden-classified/.test(this.content.className)) {
			const game = this.content.className.match(gameResultsExp)?.[1] ?? '';
			this.blackout = new Blackout(this.content, game);
			this.blackout.start();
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
		this.blackout?.stop();
		if (this.reveal !== null) {
			clearTimeout(this.reveal);
			this.reveal = null;
		}
	}
}

/** The game whose opening this gate has played, so that a reload of the page does not play it again. */
const OPENED_KEY = 'lac-hidden-opened';
/** When the counting of the regular results would start. */
const DRAW_AFTER = 1300;
const ROW_STEP = 70;
const DRAW_TIME = 180;

/**
 * The opening of the blacked-out screen: the players come in as on the results, black boxes are drawn over everything row
 * by row, the stamp smashes in. Then what the boxes cover is taken out of the page.
 */
class Blackout {
	private timers: ReturnType<typeof setTimeout>[] = [];

	constructor(private readonly content: HTMLDivElement, private readonly game: string) {
	}

	start(): void {
		const instant = window.matchMedia('(prefers-reduced-motion: reduce)').matches
			|| window.sessionStorage.getItem(OPENED_KEY) === this.game;
		window.sessionStorage.setItem(OPENED_KEY, this.game);
		if (instant) {
			this.content.classList.add('instant', 'stamped');
			this.draw(0);
			this.remove();
			return;
		}
		this.content.querySelectorAll<HTMLElement>('.player').forEach((player, row) => {
			player.style.animationDelay = `${30 * row}ms`;
			player.classList.add('animate-in');
		});
		this.timers.push(setTimeout(() => {
			const drawn = this.draw(ROW_STEP);
			this.timers.push(setTimeout(() => this.content.classList.add('stamped'), drawn + 150));
			this.timers.push(setTimeout(() => this.remove(), drawn + 800));
		}, DRAW_AFTER));
	}

	stop(): void {
		this.timers.forEach(clearTimeout);
		this.timers = [];
	}

	/** @return How long the drawing takes */
	private draw(step: number): number {
		const groups = [
			this.content.querySelectorAll<HTMLElement>('.info'),
			this.content.querySelectorAll<HTMLElement>('.player'),
			this.content.querySelectorAll<HTMLElement>('.team'),
		];
		const bars: [HTMLElement, HTMLElement][] = [];
		let row = 0;
		// Everything is measured first and drawn after, so that the page is laid out once.
		for (const group of groups) {
			for (const element of group) {
				// When the bar of a team turns into a light card.
				element.style.setProperty('--at', `${row * step}ms`);
				const targets = element.querySelectorAll<HTMLElement>(
					'h3, .qr-box, .name, .position, .score, .lives, .ammo, .hits, .deaths, .base, .mines, .player-avatar, .title',
				);
				for (const target of targets) {
					// A team's own, not those of the players under it.
					if (element.classList.contains('team') && target.closest('.player')) {
						continue;
					}
					const bar = this.bar(target, row * step);
					if (bar) {
						bars.push(bar);
					}
				}
				row++;
			}
		}
		for (const [host, bar] of bars) {
			host.appendChild(bar);
		}
		this.content.classList.add('drawn');
		return row * step + DRAW_TIME;
	}

	private bar(target: HTMLElement, delay: number): [HTMLElement, HTMLElement] | null {
		const host = target instanceof HTMLImageElement ? target.parentElement : target;
		let box = target.getBoundingClientRect();
		// The bar covers what is written, not the empty places of the winner's crown beside it.
		const written = Array.from(target.childNodes).filter(
			node => node.textContent?.trim() || (node instanceof Element && (node.matches('svg, i') || node.querySelector('svg, i'))),
		);
		if (written.length > 0) {
			const range = document.createRange();
			range.setStartBefore(written[0]);
			range.setEndAfter(written[written.length - 1]);
			box = range.getBoundingClientRect();
		}
		if (!host || box.width === 0 || box.height === 0) {
			return null;
		}
		const origin = host.getBoundingClientRect();
		const bar = document.createElement('span');
		bar.className = 'marker';
		bar.style.left = `${box.left - origin.left}px`;
		bar.style.top = `${box.top - origin.top + box.height * .05}px`;
		bar.style.width = `${box.width}px`;
		bar.style.height = `${box.height * .9}px`;
		bar.style.animationDelay = `${delay}ms`;
		// An image's box lies on its parent, which keeps what else it holds.
		host.classList.add(target === host ? 'marked' : 'marker-host');
		return [host, bar];
	}

	/** Takes out of the page what lies under the boxes, each element keeping its size. */
	private remove(): void {
		const targets = Array.from(this.content.querySelectorAll<HTMLElement>('.marked'));
		const images = Array.from(this.content.querySelectorAll('img'));
		const sizes = [...targets, ...images].map(element => [element.offsetWidth, element.offsetHeight]);
		[...targets, ...images].forEach((element, index) => {
			element.style.boxSizing = 'border-box';
			element.style.width = `${sizes[index][0]}px`;
			element.style.height = `${sizes[index][1]}px`;
			element.style.flex = '0 0 auto';
		});
		for (const image of images) {
			image.removeAttribute('src');
			image.style.visibility = 'hidden';
		}
		targets.forEach(target => this.empty(target));
	}

	/** Removes what is written, leaving the boxes and the elements that carry one. */
	private empty(element: Element): void {
		for (const node of Array.from(element.childNodes)) {
			if (!(node instanceof Element)) {
				node.remove();
			} else if (!node.matches('.marker, .marked, img')) {
				if (node.querySelector('.marker, .marked, img')) {
					this.empty(node);
				} else {
					node.remove();
				}
			}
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
            // The rows wait unseen for an animation that does not come.
            playerData.player.classList.remove('animate-in');
            playerData.player.classList.add('animating');
            this.updatePlayerIteration(playerData, undefined);
        }
        for (const team of this.teamsData.values()) {
            team.scoreValueEl.innerText = Math.round(team.currentScore).toLocaleString();
        }
        // Order and bar heights by the made-up numbers, not by the game's.
        this.reorderPlayers();
        this.reorderTeams();
        this.showInfo();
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
