<?php

namespace Laravel\Horizon\Alerts;

use Illuminate\Contracts\Redis\Factory as RedisFactory;

class CounterHistory
{
    /**
     * The Redis connection instance.
     *
     * @var \Illuminate\Contracts\Redis\Factory
     */
    public $redis;

    /**
     * Create a new counter history instance.
     *
     * @param  \Illuminate\Contracts\Redis\Factory  $redis
     * @return void
     */
    public function __construct(RedisFactory $redis)
    {
        $this->redis = $redis;
    }

    /**
     * Sample the given running totals and get how much each grew over the window.
     *
     * The growth is measured from the newest sample at least a window old. Unless the window
     * must be full, the oldest sample stands in when none is that old yet, so a burst is seen
     * right after a start. It is null while there is nothing to compare with. A total that
     * went down was reset, such as by clearing the metrics, so all of it counts.
     *
     * @param  string  $series
     * @param  array<string, int|float>  $totals
     * @param  int  $window
     * @param  int  $now
     * @param  bool  $full
     * @return array<string, int|float|null>
     */
    public function growth($series, array $totals, $window, $now, $full = false)
    {
        $baseline = $this->baseline($series, $window, $now, $full);

        $this->record($series, $totals, $window, $now);

        return collect($totals)->map(function ($total, $key) use ($baseline) {
            if (is_null($baseline)) {
                return null;
            }

            $before = $baseline[$key] ?? 0;

            return $total >= $before ? $total - $before : $total;
        })->all();
    }

    /**
     * Sample the given values and get the values of the sample a full window old, if there is one.
     *
     * @param  string  $series
     * @param  array<string, int|float>  $values
     * @param  int  $window
     * @param  int  $now
     * @return array<string, int|float>|null
     */
    public function compare($series, array $values, $window, $now)
    {
        $baseline = $this->baseline($series, $window, $now, true);

        $this->record($series, $values, $window, $now);

        return $baseline;
    }

    /**
     * Get the values of the newest sample taken at least a window ago.
     *
     * Unless the window must be full, the oldest sample taken before now stands in when no sample is that old.
     *
     * @param  string  $series
     * @param  int  $window
     * @param  int  $now
     * @param  bool  $full
     * @return array<string, int|float>|null
     */
    protected function baseline($series, $window, $now, $full)
    {
        $samples = $this->connection()->zrevrangebyscore($this->key($series), $now - $window, '-inf', ['limit' => [0, 1]]);

        if (empty($samples) && ! $full) {
            $samples = $this->connection()->zrangebyscore($this->key($series), '-inf', '('.$now, ['limit' => [0, 1]]);
        }

        $sample = json_decode((string) ($samples[0] ?? ''), true);

        return is_array($sample) ? (array) ($sample['values'] ?? []) : null;
    }

    /**
     * Store a sample and prune the samples no longer needed.
     *
     * @param  string  $series
     * @param  array<string, int|float>  $values
     * @param  int  $window
     * @param  int  $now
     * @return void
     */
    protected function record($series, array $values, $window, $now)
    {
        $key = $this->key($series);

        $this->connection()->zadd($key, $now, json_encode(['at' => $now, 'values' => (object) $values]));

        // Keep one sample older than the window, plus a few runs to spare...
        $this->connection()->zremrangebyscore($key, '-inf', '('.($now - $window - max(600, $window)));
        $this->connection()->expire($key, $window + max(600, $window) + 3600);
    }

    /**
     * Get the key of the given series.
     *
     * @param  string  $series
     * @return string
     */
    protected function key($series)
    {
        return 'alerts:samples:'.$series;
    }

    /**
     * Get the Redis connection instance.
     *
     * @return \Illuminate\Redis\Connections\Connection
     */
    protected function connection()
    {
        return $this->redis->connection('horizon');
    }
}
