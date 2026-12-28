<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/** How taking a merge of two people back ended. */
enum MergeRevert
{
    case Done;
    /** It is not the last merge of the group, or it was taken back already */
    case Gone;
    /** Something the merge touched is not as it left it */
    case Changed;
}
