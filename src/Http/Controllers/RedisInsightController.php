<?php

namespace Laravel\Horizon\Http\Controllers;

use Laravel\Horizon\Contracts\RedisInsightRepository;
use Laravel\Horizon\RedisInsight\Report;
use Laravel\Horizon\RedisInsight\Sampler;

class RedisInsightController extends Controller
{
    /**
     * The Redis insight repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\RedisInsightRepository
     */
    public $insights;

    /**
     * Create a new controller instance.
     *
     * @param  \Laravel\Horizon\Contracts\RedisInsightRepository  $insights
     * @return void
     */
    public function __construct(RedisInsightRepository $insights)
    {
        parent::__construct();

        $this->insights = $insights;
    }

    /**
     * Get the latest sample of the Redis servers Horizon uses.
     *
     * Each server comes with its memory against its limit and the assessment of its eviction
     * policy, followed by the families of Horizon's keys, the bytes of each queue and the
     * memory and evictions of each server over the trends window.
     *
     * @return array
     */
    public function index()
    {
        if (! Sampler::enabled()) {
            return ['enabled' => false, 'interval' => Sampler::interval(), 'sampled_at' => null, 'connections' => [], 'keyspace' => null, 'queues' => [], 'trends' => null];
        }

        $latest = $this->insights->latest();

        return [
            'enabled' => true,
            'interval' => Sampler::interval(),
            'sampled_at' => $latest['sampled_at'] ?? null,
            'connections' => array_map(fn ($connection) => Report::connection($connection), $latest['connections'] ?? []),
            'keyspace' => $latest['keyspace'] ?? null,
            'queues' => $latest['queues'] ?? [],
            'trends' => $this->insights->trends(),
        ];
    }
}
