<?php

namespace Laravel\Horizon\Alerts\Checks;

use Laravel\Horizon\QueuePauser;

class QueuePaused extends Check
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'queue_paused';
    }

    /**
     * Get the default settings of the check.
     *
     * @return array
     */
    public function defaults()
    {
        return ['for' => 900];
    }

    /**
     * Fire for each master, supervisor or queue that is paused, and when all queues are.
     *
     * The supervisors of a paused master are paused with it, so only the master is reported.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $alerts = [];

        $pausedMasters = collect($this->fleet()->masters())->filter(fn ($master) => ($master->status ?? null) === 'paused');

        foreach ($pausedMasters as $master) {
            $alerts[] = $this->alert(
                'master:'.$master->name, "Horizon is paused on {$master->name}",
                "The master supervisor [{$master->name}] is paused, so its workers process no jobs until it is continued.",
                ['master' => $master->name], $this->dashboardUrl('dashboard')
            );
        }

        foreach ($this->fleet()->supervisors() as $supervisor) {
            if (($supervisor->status ?? null) === 'paused' && ! $pausedMasters->contains('name', $supervisor->master ?? null)) {
                $alerts[] = $this->alert(
                    'supervisor:'.$supervisor->name, "Supervisor {$supervisor->name} is paused",
                    "The supervisor [{$supervisor->name}] is paused, so its workers process no jobs until it is continued.",
                    ['supervisor' => $supervisor->name], $this->dashboardUrl('dashboard')
                );
            }
        }

        $pauser = app(QueuePauser::class);

        if ($pauser->allPaused()) {
            $alerts[] = $this->alert(
                'all', 'All queues are paused',
                'Every queue was paused at once, so no jobs are processed until the queues are resumed.',
                [], $this->dashboardUrl('dashboard')
            );

            return $alerts;
        }

        foreach ($this->fleet()->queues() as $key => $queue) {
            if ($pauser->isPaused($queue['connection'], $queue['queue'])) {
                $alerts[] = $this->alert(
                    'queue:'.$key, "Queue {$key} is paused",
                    "The [{$queue['queue']}] queue on the [{$queue['connection']}] connection is paused, so its jobs wait until it is resumed.",
                    ['connection' => $queue['connection'], 'queue' => $queue['queue']], $this->dashboardUrl('dashboard')
                );
            }
        }

        return $alerts;
    }
}
