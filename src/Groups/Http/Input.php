<?php

declare(strict_types=1);

namespace App\Groups\Http;

use App\Groups\Application\GroupError;
use App\Groups\Domain\NameKey;
use Closure;

/**
 * The body of a request, read field by field: anything of another shape is refused with 422.
 */
final readonly class Input
{
    /**
     * @param array<array-key,mixed> $data
     */
    public function __construct(private array $data) {
    }

    public function has(string $key): bool {
        return array_key_exists($key, $this->data);
    }

    /** @return array<string,true> The keys that were sent */
    public function keys(): array {
        return array_fill_keys(array_map(strval(...), array_keys($this->data)), true);
    }

    /** The object at $key, empty when not sent */
    public function object(string $key): self {
        $value = $this->data[$key] ?? [];

        return new self(match (true) {
            is_array($value)  => $value,
            is_object($value) => get_object_vars($value),
            default           => throw $this->invalid($key),
        });
    }

    /** A trimmed text of at most $max characters, null when empty or not sent */
    public function text(string $key, int $max): ?string {
        $value = $this->data[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if ( ! is_string($value) || mb_strlen($value = trim($value)) > $max) {
            throw $this->invalid($key);
        }

        return $value === '' ? null : $value;
    }

    /**
     * The name of a person: at most {@see NameKey::MAX_LENGTH} characters, a longer one only as the nickname of a
     * LaserLiga account.
     */
    public function name(string $key, bool $account): string {
        $name = $this->text($key, $account ? 50 : NameKey::MAX_LENGTH);
        if ($name === null || NameKey::of($name) === '') {
            throw GroupError::invalid(lang('Zadejte jméno (nejvýše %d znaků).', context: 'groups', format: [NameKey::MAX_LENGTH]));
        }

        return $name;
    }

    public function int(string $key, int $min = 1, int $max = PHP_INT_MAX): ?int {
        $value = $this->data[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        // A number too big for an integer would become the biggest one
        if (
            ! is_int($value)
            && ! (is_string($value) && ctype_digit($value) && ltrim($value, '0') === ltrim((string) (int) $value, '0'))
        ) {
            throw $this->invalid($key);
        }
        $value = (int) $value;
        if ($value < $min || $value > $max) {
            throw $this->invalid($key);
        }

        return $value;
    }

    public function requiredInt(string $key, int $min = 1, int $max = PHP_INT_MAX): int {
        return $this->int($key, $min, $max) ?? throw $this->invalid($key);
    }

    public function bool(string $key, bool $default = false): bool {
        $value = $this->data[$key] ?? null;
        if ($value === null) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? throw $this->invalid($key);
    }

    /**
     * @param list<string> $allowed The first is the default
     */
    public function choice(string $key, array $allowed): string {
        $value = $this->data[$key] ?? $allowed[0];
        if ( ! in_array($value, $allowed, true)) {
            throw $this->invalid($key);
        }

        return $value;
    }

    /** @return list<int> Ids without repeats */
    public function ids(string $key): array {
        $value = $this->data[$key] ?? [];
        if ( ! is_array($value)) {
            throw $this->invalid($key);
        }
        $ids = [];
        foreach ($value as $id) {
            $ids[] = new self(['id' => $id])->requiredInt('id');
        }

        return array_values(array_unique($ids));
    }

    /** @return list<self> */
    public function items(string $key, int $max = 500): array {
        $value = $this->data[$key] ?? null;
        if ( ! is_array($value) || ! array_is_list($value) || count($value) > $max) {
            throw $this->invalid($key);
        }

        return array_map(
            fn (mixed $item): self => new self(is_array($item) ? $item : throw $this->invalid($key)),
            $value,
        );
    }

    /**
     * The people to add, at `people`.
     *
     * @param (Closure(self $person): (string|null))|null $account The account of a person, where the sender does not know
     *                                                              LaserLiga's codes; without it, the code at `code`
     *
     * @return list<array{name:string,code:string|null,label:string|null,stars:int|null,preferredVest:int|null,teamId:int|null,addedBy:string}>
     */
    public function people(?Closure $account = null): array {
        return array_map(
            static function (self $person) use ($account): array {
                $code = $account === null ? $person->text('code', 20) : $account($person);
                return [
                    'name'          => $person->name('name', $code !== null),
                    'code'          => $code,
                    'label'         => $person->text('label', 20),
                    'stars'         => $person->int('stars', 1, 6),
                    'preferredVest' => $person->int('preferredVest', 1, 255),
                    'teamId'        => $person->int('teamId'),
                    'addedBy'       => $person->choice('addedBy', ['staff', 'tablet', 'phone']),
                ];
            },
            $this->items('people', 200),
        );
    }

    /**
     * The sides of a prepared game, at `sides`.
     *
     * @return list<array{color:int,teamId:int|null,people:list<int>}>
     */
    public function sides(): array {
        return array_map(
            static fn (self $side) => [
                'color'  => $side->int('color', 0, 15) ?? 0,
                'teamId' => $side->int('teamId'),
                'people' => $side->ids('people'),
            ],
            $this->items('sides', 16),
        );
    }

    private function invalid(string $key): GroupError {
        return GroupError::invalid(lang('Neplatná hodnota: %s', context: 'groups', format: [$key]));
    }
}
