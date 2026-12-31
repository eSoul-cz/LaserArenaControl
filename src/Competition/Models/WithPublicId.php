<?php

declare(strict_types=1);

namespace App\Competition\Models;

trait WithPublicId
{
    public ?int $idPublic = null;

    /**
     * Asked from the database every time, past the query cache too: what a map in a static property held would outlive
     * the request in a worker, also after the record was deleted or changed by another process.
     *
     * @param int $publicId
     * @return static|null
     */
    public static function getByPublicId(int $publicId): ?static {
        return static::query()->where('[id_public] = %i', $publicId)->first(cache: false);
    }
}
