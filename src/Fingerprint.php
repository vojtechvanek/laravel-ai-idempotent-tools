<?php

namespace VojtechVanek\IdempotentTools;

final class Fingerprint
{
    /**
     * @param  array<array-key, mixed>  $fields
     */
    public static function of(array $fields): string
    {
        return hash('sha256', json_encode(self::sorted($fields), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @return array<array-key, mixed>
     */
    private static function sorted(array $fields): array
    {
        if (! array_is_list($fields)) {
            ksort($fields);
        }

        return array_map(fn (mixed $value): mixed => is_array($value) ? self::sorted($value) : $value, $fields);
    }
}
