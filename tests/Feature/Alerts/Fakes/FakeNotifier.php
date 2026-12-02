<?php

namespace Laravel\Horizon\Tests\Feature\Alerts\Fakes;

use Laravel\Horizon\Alerts\Alert;
use Laravel\Horizon\Alerts\AlertNotifier;

class FakeNotifier extends AlertNotifier
{
    /**
     * The notifications sent, as [key, state, repeat, seconds].
     *
     * @var array<int, array>
     */
    public $sent = [];

    /**
     * Indicates if every channel fails.
     *
     * @var bool
     */
    public $failing = false;

    /**
     * Create a new fake notifier.
     *
     * @return void
     */
    public function __construct()
    {
        //
    }

    /**
     * Send the given alert down its channels.
     *
     * @param  \Laravel\Horizon\Alerts\Alert  $alert
     * @param  string  $state
     * @param  bool  $repeat
     * @param  int  $seconds
     * @param  bool  $test
     * @return array{sent: array<int, string>, failed: array<string, string>}
     */
    public function send(Alert $alert, $state, $repeat = false, $seconds = 0, $test = false)
    {
        $this->sent[] = [$alert->key, $state, $repeat, $seconds];

        return $this->failing
            ? ['sent' => [], 'failed' => ['mail' => 'RuntimeException']]
            : ['sent' => ['mail'], 'failed' => []];
    }

    /**
     * Get the states of the notifications sent for the given key.
     *
     * @param  string  $key
     * @return array<int, string>
     */
    public function sentFor($key)
    {
        return array_values(array_map(
            fn ($sent) => $sent[2] ? 'repeat' : $sent[1],
            array_filter($this->sent, fn ($sent) => $sent[0] === $key)
        ));
    }
}
