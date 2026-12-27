<?php

declare(strict_types=1);

namespace App\Groups\Infrastructure;

/** A person of a group: `roster_members` with `session_people` */
final readonly class MemberRow
{
    public function __construct(
        public int     $id,
        public int     $groupId,
        public string  $name,
        public ?string $label,
        public ?string $code,
        public ?int    $stars,
        public ?int    $preferredVest,
        public bool    $paused,
        public bool    $free,
        public string  $addedBy,
    ) {
    }

    public function displayName(): string {
        return self::display($this->name, $this->label);
    }

    public static function display(string $name, ?string $label): string {
        return $label === null || $label === '' ? $name : $name . ' ' . $label;
    }
}
