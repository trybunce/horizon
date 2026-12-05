<?php

namespace Laravel\Horizon\RedisInsight;

class RedisInfo
{
    /**
     * The INFO fields that are kept, with their type.
     *
     * Nothing else of INFO is kept, so file paths, the operating system and the hosts of other
     * nodes never leave the server.
     *
     * @var array<string, string>
     */
    const FIELDS = [
        'redis_version' => 'string',
        'used_memory' => 'int',
        'used_memory_peak' => 'int',
        'maxmemory' => 'int',
        'maxmemory_policy' => 'string',
        'mem_fragmentation_ratio' => 'float',
        'evicted_keys' => 'int',
        'expired_keys' => 'int',
        'connected_clients' => 'int',
    ];

    /**
     * Get the kept fields of the given INFO response, null when the server did not report one.
     *
     * The response may be the raw text of INFO, the flat array PhpRedis returns or the array of
     * sections Predis returns.
     *
     * @param  mixed  $info
     * @return array<string, int|float|string|null>
     */
    public static function parse($info)
    {
        $fields = static::flatten($info);

        $parsed = [];

        foreach (static::FIELDS as $field => $type) {
            $value = $fields[$field] ?? null;

            $parsed[$field] = match (true) {
                ! is_scalar($value) || $value === '' => null,
                $type === 'string' => (string) $value,
                ! is_numeric($value) => null,
                $type === 'int' => (int) $value,
                default => (float) $value,
            };
        }

        return $parsed;
    }

    /**
     * Get the fields of the given INFO response as one flat array of scalar values.
     *
     * @param  mixed  $info
     * @return array<string, scalar>
     */
    protected static function flatten($info)
    {
        if (is_string($info)) {
            return static::parseText($info);
        }

        if (! is_array($info)) {
            return [];
        }

        $fields = [];

        foreach ($info as $key => $value) {
            if (is_scalar($value)) {
                $fields[$key] = $value;
            } elseif (is_array($value) && ! preg_match('/^db\d+$/', (string) $key)) {
                // A section of the Predis response, such as "Memory"...
                $fields += array_filter($value, 'is_scalar');
            }
        }

        return $fields;
    }

    /**
     * Get the fields of the raw text of an INFO response.
     *
     * @param  string  $text
     * @return array<string, string>
     */
    protected static function parseText($text)
    {
        $fields = [];

        foreach (preg_split('/\r?\n/', $text) as $line) {
            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, ':')) {
                continue;
            }

            [$key, $value] = explode(':', $line, 2);

            $fields[$key] = trim($value);
        }

        return $fields;
    }
}
