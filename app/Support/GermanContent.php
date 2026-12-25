<?php

declare(strict_types=1);

namespace App\Support;

final class GermanContent
{
    // DL and MULTi alone do not identify the audio languages.
    public static function matches(string $name): bool
    {
        return preg_match('~(?<![\pL\pN])(?:german|deutsch|ger|deu)(?:dl|dubbed|dub|dldubbed)?(?![\pL\pN]|[ ._-]*(?:sub(?:s|bed|titles?)?|ut|untertitel)(?![\pL\pN]))~iu', $name) === 1;
    }

    /**
     * TVDB search returns language maps, extended records return translation rows.
     * Keep English for matching and fall back per field, including for partial translations.
     *
     * @return array<string, string>
     */
    public static function translations(mixed $rows, string $field): array
    {
        $values = [];
        foreach (is_array($rows) ? $rows : [] as $key => $row) {
            if (is_array($row)) {
                if (! empty($row['isAlias'])) {
                    continue;
                }
                $key = $row['language'] ?? '';
                $value = $row[$field] ?? null;
                if (! empty($row['isPrimary']) && is_string($value) && trim($value) !== '') {
                    $values['primary'] ??= trim($value);
                }
            } else {
                $value = $row;
            }
            if (is_string($value) && trim($value) !== '' && is_string($key)) {
                $values[$key] ??= trim($value);
            }
        }

        return array_filter([
            'deu' => $values['deu'] ?? $values['ger'] ?? $values['de'] ?? null,
            'eng' => $values['eng'] ?? null,
            'primary' => $values['primary'] ?? null,
        ], 'is_string');
    }
}
