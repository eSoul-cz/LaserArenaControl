<?php

declare(strict_types=1);

namespace App\Game\Application\Edit;

use Lsr\Core\Requests\Enums\ErrorType;

/**
 * Why a change of a stored game or of its tournament match is not made. The staff reads the translated text; the case
 * is what code decides by.
 */
enum EditRefusal: string
{
    case GameNotFound = 'game_not_found';
    case InvalidMode = 'invalid_mode';
    case ModeNotFound = 'mode_not_found';
    case ModeOfOtherSystem = 'mode_of_other_system';
    case ModeOfOtherType = 'mode_of_other_type';
    case ModeAlreadySet = 'mode_already_set';
    case TournamentNotSolo = 'tournament_not_solo';
    case NoTeams = 'no_teams';
    case NoScoring = 'no_scoring';
    case NoHitPoints = 'no_hit_points';
    case NoOwnHitPoints = 'no_own_hit_points';
    case NoDeathPoints = 'no_death_points';
    case NoOwnDeathPoints = 'no_own_death_points';
    case NoShotPoints = 'no_shot_points';
    case NoLives = 'no_lives';
    case NoAmmo = 'no_ammo';
    case ScoresDiffer = 'scores_differ';
    case InvalidGroup = 'invalid_group';
    case GroupNotFound = 'group_not_found';
    case NotFinished = 'not_finished';
    case ImportedGameNotFound = 'imported_game_not_found';
    case MatchOfOtherTournament = 'match_of_other_tournament';
    case MatchHasResults = 'match_has_results';
    /** Another write holds the games */
    case Busy = 'busy';

    public function type(): ErrorType {
        return match ($this) {
            self::GameNotFound, self::ModeNotFound, self::GroupNotFound => ErrorType::NOT_FOUND,
            default                                                    => ErrorType::VALIDATION,
        };
    }

    /**
     * @param list<int|string> $params What the text names
     */
    public function message(array $params = []): string {
        return sprintf(
            match ($this) {
                self::GameNotFound           => lang('Hra nebyla nalezena', domain: 'results'),
                self::InvalidMode            => lang('Neplatný herní mód', domain: 'results'),
                self::ModeNotFound           => lang('Herní mód nebyl nalezen', domain: 'results'),
                self::ModeOfOtherSystem      => lang('Herní mód nepodporuje systém hry (%s)', domain: 'results'),
                self::ModeOfOtherType        => lang('Herní mód není stejného typu jako hra', domain: 'results'),
                self::ModeAlreadySet         => lang('Hra už herní mód má', domain: 'results'),
                self::TournamentNotSolo      => lang('Turnajový zápas se hraje v týmech, hru nelze změnit na sólo', domain: 'results'),
                self::NoTeams                => lang('Hra se hrála bez týmů, nelze ji změnit na týmový mód', domain: 'results'),
                self::NoScoring              => lang('Skóre nelze spočítat: u hry chybí bodování', domain: 'results'),
                self::NoHitPoints            => lang('Skóre nelze spočítat: u hry chybí body za zásah', domain: 'results'),
                self::NoOwnHitPoints         => lang('Skóre nelze spočítat: u hry chybí body za zásah spoluhráče', domain: 'results'),
                self::NoDeathPoints          => lang('Skóre nelze spočítat: u hry chybí body za smrt', domain: 'results'),
                self::NoOwnDeathPoints       => lang('Skóre nelze spočítat: u hry chybí body za smrt od spoluhráče', domain: 'results'),
                self::NoShotPoints           => lang('Skóre nelze spočítat: u hry chybí body za výstřel', domain: 'results'),
                self::NoLives                => lang('Bonus za přežití nelze spočítat: u hry chybí počet životů', domain: 'results'),
                self::NoAmmo                 => lang('Bonus za přežití nelze spočítat: u hry chybí počet nábojů', domain: 'results'),
                self::ScoresDiffer           => lang('Skóre nelze přepočítat: data hry dávají u %d hráčů jiné skóre, než hra má', domain: 'results'),
                self::InvalidGroup           => lang('Neplatná skupina', domain: 'results'),
                self::GroupNotFound          => lang('Skupina nebyla nalezena', domain: 'results'),
                self::NotFinished            => lang('Hra ještě neskončila', domain: 'results'),
                self::ImportedGameNotFound   => lang('Importovaná hra nebyla nalezena', domain: 'tournament'),
                self::MatchOfOtherTournament => lang('Hra nepatří do tohoto turnaje', domain: 'tournament'),
                self::MatchHasResults        => lang('Cílová turnajová hra už má výsledky', domain: 'tournament'),
                self::Busy                   => lang('Hry právě zapisuje jiná akce, zkuste to prosím znovu', domain: 'results'),
            },
            ...$params,
        );
    }
}
