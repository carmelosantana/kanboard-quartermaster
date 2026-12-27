<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use InvalidArgumentException;

/** A save that started from a version that is no longer the newest. Nothing was stored. */
final class Stale extends InvalidArgumentException
{
    public function __construct(public readonly int $base, public readonly int $newest)
    {
        parent::__construct("Not saved: you started from version $base, and version $newest is the newest now. Read what changed and save again from version $newest.");
    }
}
