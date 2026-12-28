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
    onTurn: boolean;
    round: number | null;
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
    sort: number;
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
}

/** The longest name LAC takes. */
export const NAME_MAX = 20;

/** Names that are the same person: without accents, case, signs and extra spaces. */
export const nameKey = (name: string): string =>
    name
        .normalize('NFD')
        .replace(/[\p{M}\p{S}\p{Cf}]/gu, '')
        .replace(/\s+/g, ' ')
        .trim()
        .toLowerCase();

/** The teams that still play, in their order. */
export const activeTeams = (group: Pick<SessionGroup, 'teams'>): SessionTeam[] =>
    group.teams.filter((team) => !team.retired).sort((a, b) => a.sort - b.sort || a.id - b.id);
