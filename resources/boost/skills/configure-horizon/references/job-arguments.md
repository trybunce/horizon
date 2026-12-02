# Job Arguments & Search

## Where to Find It

Captured job arguments and the argument search are specific to this Horizon build. They are configured in the `job_arguments` and `auto_tags` options of `config/horizon.php`.

## What to Watch For

### Arguments are captured when the job is dispatched

Horizon stores a short summary of each job's properties with the job, shown in an Arguments card and in the job lists. Every property of the job itself is read, except the queue's own properties such as `tries`, `timeout`, `queue` and `delay`. Of objects nested inside the job, only public properties are read. Mailables, notifications, queued listeners and broadcast events are unwrapped. Models are stored as their class and key, and enums as their value.

Jobs that implement `ShouldBeEncrypted` are never captured. Jobs dispatched before capturing was enabled have no arguments.

### Sensitive arguments are masked by name, and your list replaces the defaults

Any argument whose name contains a `job_arguments.hidden` entry is stored as `[hidden]`, at any depth. Names are compared in lower case without separators, so `credit_card` also hides `creditCard` and `customer_credit_card_number`. Setting `hidden` replaces the default list (`password`, `secret`, `token`, `api_key`, `authorization`, `cookie`, `session`, `auth` and more), so copy the defaults when adding to it. Use `ignored` to skip properties by name.

### The limits keep the stored summary small

`max_depth` (4), `max_items` (25 per array), `max_string` (200 characters) and `max_length` (4096 bytes in total) cut long values. Zero means no limit. Turn capturing off with `HORIZON_JOB_ARGUMENTS=false`.

### The job search matches class names and arguments

The search box on the job lists and the `name` parameter of the job list API accept:

- a bare word, which matches the class name, an argument name or an argument value: `SendInvoice`
- `key: value`, which matches an argument at any depth by any part of its path: `checkout_id: 3`, `order.id: 3` or `id: 3`
- quoted values for spaces: `customer: "Ada Lovelace"`

Every term must match. Numbers match exactly, other values as case-insensitive substrings. On the Failed screen, search either by tag or by this phrase.

### `auto_tags` controls the automatic model tags

Horizon tags jobs with the Eloquent models they hold, such as `App\Models\User:42`. Set `HORIZON_AUTO_TAGS=false` to keep only the tags a job returns from its `tags()` method and skip the reflection on dispatch.
