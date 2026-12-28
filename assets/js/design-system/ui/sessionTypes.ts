/** The session groups as LAC's `/groups` endpoints answer (App\Groups). */
import type { TeamKey } from './gameTypes';

export interface SessionGroupSummary {
    id: number;
    name: string;
    state: 'active' | 'archived';
    people: number;
    games: number;
    unpaidPeople: number;
    playing: boolean;
    lastActivity: string | null;
    resultsHidden: boolean;
}

export interface SessionGroup extends SessionGroupSummary {
    /** Raised by every write. */
    revision: number;
    persons: Person[];
    teams: SessionTeam[];
    gamesPlayed: SessionGame[];
    queue: QueuedGame[];
    payments: Payment[];
    suggestion: Suggestion | null;
    rotation: { round: number };
    /** Customers can join by phone: "QR kód" is offered. */
    phone: boolean;
    ranking: Ranking;
}

/** The people and teams of a group as LaserLiga ranks them, the best first. */
export interface Ranking {
    people: RankedPerson[];
    teams: RankedTeam[];
}

export interface RankedPerson {
    place: number;
    /** Null: a player of a group's game who is nobody's person yet, ranked by name. */
    personId: number | null;
    name: string;
    /** The mean skill of their games. */
    skill: number;
    games: number;
}

export interface RankedTeam {
    place: number;
    /** Null: people who played together and are no team of the group. */
    teamId: number | null;
    name: string;
    color: TeamKey;
    people: string[];
    points: number;
    wins: number;
    draws: number;
    losses: number;
    score: number;
    games: number;
}

export interface Person {
    id: number;
    name: string;
    label: string | null;
    displayName: string;
    code: string | null;
    /** Null: not set. */
    stars: number | null;
    preferredVest: number | null;
    paused: boolean;
    free: boolean;
    teamId: number | null;
    addedBy: 'staff' | 'tablet' | 'phone';
    played: number;
    queued: number;
    playing: boolean;
    averageSkill: number | null;
    /** For calculations; never shown beside a person. */
    strength: number;
    /** Next by turns, prepared games counted too. */
    onTurn: boolean;
    /** The round of their turns, of the played and running games. */
    round: number | null;
    /** Start of their last played or running game. */
    last: string | null;
    owed: number;
    prepaid: number;
    similarTo: number[];
}

export interface SessionTeam {
    id: number;
    name: string;
    color: TeamKey;
    people: number[];
    paused: boolean;
    /** It has played: another composition is another team. */
    fixed: boolean;
    retired: boolean;
    continues: number | null;
    games: number;
    strength: number;
    /** Somebody in it has stars, a game or a rating. */
    rated: boolean;
    sort: number;
    /** Start of its last played or running game. */
    last: string | null;
}

export interface SessionGame {
    code: string;
    number: number;
    start: string | null;
    state: 'loaded' | 'playing' | 'finished';
    mode: string;
    solo: boolean;
    sides: GameSide[];
    players: GamePlayer[];
    otherGroups: number[];
}

export interface GameSide {
    color: TeamKey;
    name: string;
    teamId: number | null;
    score: number | null;
    position: number | null;
}

export interface GamePlayer {
    vest: number;
    name: string;
    personId: number | null;
    color: TeamKey;
    score: number | null;
    skill: number | null;
    position: number | null;
}

export type QueueOrigin = 'teams' | 'people' | 'rotation';

export interface QueuedSide {
    color: TeamKey;
    teamId: number | null;
    people: number[];
}

export interface QueuedGame {
    id: number;
    sort: number;
    origin: QueueOrigin;
    addedBy: 'staff' | 'tablet' | 'phone';
    solo: boolean;
    sides: QueuedSide[];
}

export interface Payment {
    personId: number;
    /** Null: prepaid. */
    code: string | null;
}

export interface Suggestion {
    teamIds: [number, number];
    reason: { waitingMinutes: [number, number]; met: number };
}

/** A quiet line under a vest's row. */
export interface VestNote {
    text: string;
    action?: { label: string; run(): void };
    /** Short, shown inside the name field instead of a line under the row ("Tereza?"): one click runs the action. */
    sign?: string;
}

/** The longest name LAC takes. */
export const NAME_MAX = 20;

/** Letters without a decomposition, as PHP's Latin-ASCII writes them. */
const LATIN: Record<string, string> = { ł: 'l', ø: 'o', đ: 'd', ð: 'd', ß: 'ss', æ: 'ae', œ: 'oe', þ: 'th', ħ: 'h', ŧ: 't', ı: 'i' };

/**
 * Names that are the same person: without accents, case, signs, emoji and extra spaces. The rule of LAC's server
 * (`App\Groups\Domain\NameKey`); a name without a letter keeps its signs.
 */
export function nameKey(name: string): string {
    const clean = name
        .replace(/\p{Cf}+/gu, '')
        .replace(/[\p{P}\p{S}]+/gu, ' ')
        .normalize('NFKD')
        // Only accents and Hebrew points go; the Japanese voicing marks make another name.
        .replace(/(?![\u3099\u309A])(?=\p{M})[\p{sc=Inherited}\p{sc=Hebrew}]/gu, '')
        .toLowerCase()
        .replace(/[łøđðßæœþħŧı]/g, (letter) => LATIN[letter]!)
        .replace(/[\p{P}\p{S}]+/gu, ' ')
        .replace(/[\s\p{Z}]+/gu, ' ')
        .trim();
    return /\p{L}/u.test(clean) ? clean : name.replace(/[\p{M}\p{Cf}\p{Z}\s]+/gu, '');
}

/** One letter more, less or different, or two neighbours swapped. */
function oneApart(short: string[], long: string[]): boolean {
    if (long.length - short.length > 1) return false;
    let i = 0;
    while (i < short.length && short[i] === long[i]) i++;
    const rest = (from: number, at: number) => short.slice(from).join('') === long.slice(at).join('');
    if (long.length > short.length) return rest(i, i + 1);
    return rest(i + 1, i + 1) || (short[i] === long[i + 1] && short[i + 1] === long[i] && rest(i + 2, i + 2));
}

/**
 * Names that may be one person under two spellings, as LAC's server decides it (`App\Groups\Domain\SimilarNames`): one
 * letter apart from four letters on, or one the beginning of the other from three. Never equal names, names with a number
 * ("Honza 2") or names that differ only in an initial.
 */
export function similarNames(a: string, b: string): boolean {
    const [x, y] = [nameKey(a), nameKey(b)];
    if (x === y || /\p{N}$/u.test(x) || /\p{N}$/u.test(y)) return false;
    const initial = /^(.+ )\p{L}$/u;
    const before = initial.exec(x)?.[1];
    if (before !== undefined && before === initial.exec(y)?.[1]) return false;
    const [short, long] = [[...x], [...y]].sort((m, n) => m.length - n.length) as [string[], string[]];
    if (short.length >= 3 && long.join('').startsWith(short.join(''))) return true;
    return short.length >= 4 && oneApart(short, long);
}

/** A person of the chosen group offered in a vest row's name field. */
export interface NameOption {
    id: number;
    name: string;
    /** "na vestě 3", "ve skupině". */
    note: string;
}

/** The teams that still play, in their order. */
export const activeTeams = (group: Pick<SessionGroup, 'teams'>): SessionTeam[] =>
    group.teams.filter((team) => !team.retired).sort((a, b) => a.sort - b.sort || a.id - b.id);
