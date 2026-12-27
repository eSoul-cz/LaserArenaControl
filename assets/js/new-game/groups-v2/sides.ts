/** How the sides of a group's game are named and coloured. */
import { langText } from '@/copy';
import type { QueuedSide, SessionGroup, SessionTeam, TeamDef, TeamKey } from '@/design-system';

export function sideName(group: SessionGroup, teams: readonly TeamDef[], side: { color: TeamKey; teamId: number | null }, solo: boolean): string {
    const team = side.teamId === null ? undefined : group.teams.find((item) => item.id === side.teamId);
    if (team) return team.name;
    return solo ? langText('sessionGroups.play.solo') : (teams.find((item) => item.key === side.color)?.defaultName ?? '');
}

export function pill(teams: readonly TeamDef[], name: string, color: TeamKey | null) {
    const team = teams.find((item) => item.key === color);
    return { name, color: team?.color, textColor: team?.textColor };
}

/** Two teams against each other, each in its own colour; the second takes another when they share one. */
export function teamSides(first: SessionTeam, second: SessionTeam, teams: readonly TeamDef[]): QueuedSide[] {
    const other = second.color === first.color ? (teams.find((team) => team.key !== first.color)?.key ?? second.color) : second.color;
    return [
        { color: first.color, teamId: first.id, people: [...first.people] },
        { color: other, teamId: second.id, people: [...second.people] },
    ];
}
