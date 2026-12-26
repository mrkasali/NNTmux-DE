<?php

declare(strict_types=1);

namespace App\Support;

final class NzbSourceGroups
{
    /** @return list<string>|null Only an unset option enables legacy discovery. */
    public static function names(): ?array
    {
        $raw = getenv('NNTMUX_DE_SOURCE_GROUPS');
        if ($raw === false) {
            return null;
        }

        $groups = [];
        foreach (explode(',', strtolower($raw)) as $item) {
            $name = trim($item);
            if (! preg_match('/^alt\.binaries\.[a-z0-9_-]+(?:\.[a-z0-9_-]+)*$/D', $name)
                || strlen($name) > 113 || GermanVideo::excludedGroup($name)) {
                return [];
            }
            $groups[$name] = true;
        }

        return array_keys($groups);
    }

    public static function allows(string $group): bool
    {
        $groups = self::names();

        return $groups === null || in_array(strtolower($group), $groups, true);
    }
}
