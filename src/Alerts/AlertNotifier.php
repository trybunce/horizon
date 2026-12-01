<?php

namespace Laravel\Horizon\Alerts;

class AlertNotifier
{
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
        return ['sent' => [], 'failed' => []];
    }
}
