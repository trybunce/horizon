# Custom Checks

## Where to Find It

Custom checks extend `Laravel\Horizon\Alerts\Checks\Check` and are registered with `Horizon::alertCheck()`. The built-in checks in `vendor/laravel/horizon/src/Alerts/Checks` are the best examples.

## Writing a Check

A check has a `slug()`, which is its key under `alerts.checks`, and a `run()` method that returns an alert for every subject whose condition holds right now. A subject that is no longer returned recovers. The check is resolved from the container, so its constructor may ask for dependencies.

```php
namespace App\Alerts;

use App\Models\Export;
use Laravel\Horizon\Alerts\Checks\Check;

class StaleExports extends Check
{
    public function slug()
    {
        return 'stale_exports';
    }

    public function defaultSeverity()
    {
        return 'critical';
    }

    public function defaults()
    {
        return ['for' => 300, 'threshold' => 50];
    }

    public function run()
    {
        $pending = Export::where('status', 'pending')->count();

        if ($pending < $this->setting('threshold')) {
            return [];
        }

        return [
            $this->alert(
                'pending',
                "{$pending} exports are pending",
                "{$pending} exports are pending, at or over the threshold of {$this->setting('threshold')}.",
                ['pending' => $pending],
                $this->dashboardUrl('dashboard'),
            ),
        ];
    }
}
```

Register it in the `boot` method of a service provider:

```php
use App\Alerts\StaleExports;
use Laravel\Horizon\Horizon;

Horizon::alertCheck(StaleExports::class);
```

## What to Watch For

### Settings merge the defaults, `defaults()` and the config

`$this->setting($key, $default)` reads `alerts.checks.{slug}` from the config first, then the check's `defaults()`, then the shared defaults, so `'stale_exports' => ['threshold' => 100]` overrides the threshold without code changes. `for`, `cooldown`, `severity` and `enabled` are applied by Horizon; the check only decides what is firing now.

### `alert()` builds the key from the slug and subject

`$this->alert($subject, $title, $summary, $context, $url)` makes an alert keyed `{slug}:{subject}`, such as `stale_exports:pending`, with the configured severity. Use one subject per thing that can fail on its own, such as a queue or a job class, so each one fires and recovers separately. Keep `context` small and free of secrets, as it is sent to every channel and the webhook.

### Optional hooks

- `unavailable()` returns a reason the check cannot run, shown on the Checks tab, or `null`.
- `runsInFleet()` returns `false` to run the check only from `horizon:check`, as `horizon_down` does for checks that must work while Horizon is down.

### A failing check keeps its alerts

If `run()` throws, the alerts it reported before are kept and the error is shown on the Alerts screen and makes `horizon:check` exit with 1, so a broken check does not send false recoveries.
