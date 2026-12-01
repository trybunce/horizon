<?php

namespace Laravel\Horizon;

use Illuminate\Support\Str;

class JobSearch
{
    /**
     * The search terms, each with an optional argument name and a value.
     *
     * @var array
     */
    public $terms = [];

    /**
     * Create a new job search instance.
     *
     * @param  string  $query
     * @return void
     */
    public function __construct($query)
    {
        preg_match_all(
            '/(?:([^\s:"]+)\s*:\s*)?(?:"([^"]*)"|([^\s"]+))/', (string) $query,
            $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL
        );

        foreach ($matches as $match) {
            $term = ['key' => $match[1], 'value' => $match[2] ?? $match[3]];

            if (! is_null($term['key']) || $term['value'] !== '') {
                $this->terms[] = $term;
            }
        }
    }

    /**
     * Determine if the job with the given class name and arguments matches every term.
     *
     * @param  string  $name
     * @param  array|null  $arguments
     * @return bool
     */
    public function matches($name, $arguments)
    {
        $leaves = is_array($arguments) ? $this->leaves($arguments) : [];

        foreach ($this->terms as $term) {
            if (! $this->matchesTerm($term, (string) $name, $leaves)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if the given term matches the job's class name or arguments.
     *
     * @param  array  $term
     * @param  string  $name
     * @param  array  $leaves
     * @return bool
     */
    protected function matchesTerm(array $term, $name, array $leaves)
    {
        if (is_null($term['key'])) {
            $word = JobArguments::normalizeName($term['value']);

            return Str::contains($name, $term['value'], true) ||
                collect($leaves)->contains(fn ($leaf) => ($word !== '' && in_array($word, $leaf[0], true)) ||
                    $this->matchesValue($leaf[1], $term['value']));
        }

        $key = JobArguments::normalizeName($term['key']);

        return collect($leaves)->contains(fn ($leaf) => in_array($key, $leaf[0], true) &&
            $this->matchesValue($leaf[1], $term['value']));
    }

    /**
     * Determine if the given argument value matches the searched value.
     *
     * Numbers must match exactly, any other value is matched as a case-insensitive substring.
     *
     * @param  mixed  $value
     * @param  string  $search
     * @return bool
     */
    protected function matchesValue($value, $search)
    {
        if ($search === '') {
            return true;
        }

        if (is_array($value)) {
            return false;
        }

        if (is_numeric($search)) {
            return is_numeric($value) && $value == $search;
        }

        return Str::contains(match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_null($value) => 'null',
            default => (string) $value,
        }, $search, true);
    }

    /**
     * Flatten the given arguments into leaf values with every name they can be searched by.
     *
     * A leaf at "order.checkout.id" can be searched by any contiguous part of its path,
     * such as "id", "checkout.id" or "order", compared without case or separators.
     *
     * @param  array  $arguments
     * @param  array  $path
     * @return array
     */
    protected function leaves(array $arguments, array $path = [])
    {
        $leaves = [];

        foreach ($arguments as $key => $value) {
            $segments = is_int($key) ? $path : [...$path, JobArguments::normalizeName($key) ?? ''];

            if (is_array($value) && $value !== []) {
                array_push($leaves, ...$this->leaves($value, $segments));
            } else {
                $leaves[] = [$this->names($segments), $value];
            }
        }

        return $leaves;
    }

    /**
     * Get every contiguous part of the given path segments.
     *
     * @param  array  $segments
     * @return array
     */
    protected function names(array $segments)
    {
        $names = [];

        for ($start = 0; $start < count($segments); $start++) {
            for ($end = $start; $end < count($segments); $end++) {
                $names[] = implode('', array_slice($segments, $start, $end - $start + 1));
            }
        }

        return $names;
    }
}
