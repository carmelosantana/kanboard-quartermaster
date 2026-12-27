<?php

namespace Kanboard\Plugin\Quartermaster\Model;

/** Where a package that Git owns comes from. */
final class Sources
{
    /** For example: github.com/ada/skills, folder plugins/apples, branch main */
    public static function label(array $source): string
    {
        return $source === [] ? '' : trim(($source['repo'] ?? '').(($source['path'] ?? '') === '' ? '' : ', folder '.$source['path']).(($source['ref'] ?? '') === '' ? '' : ', branch '.$source['ref']), ', ');
    }
}
