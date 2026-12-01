<script type="text/ecmascript-6">
    import moment from 'moment-timezone';

    const SEVERITIES = {
        critical: 'badge-danger',
        warning: 'badge-warning',
        info: 'badge-info',
    };

    const STATUSES = {
        pending: { badge: 'badge-secondary', help: 'The condition has not held for the check\'s "for" window yet, or its notification could not be delivered yet.' },
        held: { badge: 'badge-warning', help: 'A quiet window or a snooze holds its notification back. It is sent when that ends, if still firing.' },
        sent: { badge: 'badge-danger', help: 'Sent. Reminders say "Still firing" once per cooldown.' },
        resolving: { badge: 'badge-success', help: 'Recovered. Its recovery is being delivered.' },
    };

    const ENDINGS = {
        resolved: 'Resolved',
        cleared: 'Cleared',
        check_stopped: 'Check stopped',
        recovery_undelivered: 'Recovery undelivered',
    };

    const SNOOZES = [
        { minutes: 15, label: '15 minutes' },
        { minutes: 60, label: '1 hour' },
        { minutes: 240, label: '4 hours' },
        { minutes: 1440, label: '1 day' },
    ];

    export default {
        /**
         * The component's data.
         */
        data() {
            return {
                ready: false,
                enabled: true,
                tab: 'firing',
                now: null,
                alerts: [],
                quietWindow: null,
                history: [],
                historyFilters: { check: '', severity: '' },
                checks: [],
                routes: {},
                warnings: [],
                interval: 60,
                testSeverity: 'critical',
                sendingTest: false,
                suppressing: false,
                suppression: { minutes: 30, reason: '' },
                snoozes: SNOOZES,
            };
        },


        /**
         * Prepare the component.
         */
        mounted() {
            document.title = 'Horizon - Alerts';
        },


        watch: {
            tab() {
                this.refresh();
            },

            historyFilters: {
                deep: true,
                handler() {
                    this.loadHistory();
                },
            },
        },


        methods: {
            /**
             * Load the firing alerts and the data of the open tab.
             */
            refresh() {
                const requests = [this.loadFiring()];

                if (this.tab === 'history') {
                    requests.push(this.loadHistory());
                }

                if (this.tab === 'checks' || this.checks.length === 0) {
                    requests.push(this.loadChecks());
                }

                return Promise.all(requests)
                    .then(() => this.ready = true)
                    .catch(error => {
                        if (error.response && error.response.status === 404) {
                            this.enabled = false;
                            this.ready = true;
                        }
                    });
            },


            /**
             * Load the alerts that are pending, held, sent or resolving.
             */
            loadFiring() {
                return this.$http.get(Horizon.basePath + '/api/alerts').then(response => {
                    this.enabled = true;
                    this.now = response.data.now;
                    this.alerts = response.data.alerts;
                    this.quietWindow = response.data.quiet_window;
                });
            },


            /**
             * Load the past firings.
             */
            loadHistory() {
                const params = {};

                if (this.historyFilters.check) params.check = this.historyFilters.check;
                if (this.historyFilters.severity) params.severity = this.historyFilters.severity;

                return this.$http.get(Horizon.basePath + '/api/alerts/history', { params }).then(response => {
                    this.history = response.data.history;
                });
            },


            /**
             * Load the checks, the routes and the warnings.
             */
            loadChecks() {
                return this.$http.get(Horizon.basePath + '/api/alerts/checks').then(response => {
                    this.checks = response.data.checks;
                    this.routes = response.data.routes;
                    this.warnings = response.data.warnings;
                    this.interval = response.data.interval;
                });
            },


            /**
             * Send a request that changes the alerts, then reload them.
             */
            send(method, path, data, success) {
                return this.$http[method](Horizon.basePath + path, method === 'delete' ? { data } : data)
                    .then(response => {
                        if (success) {
                            this.showAlert('success', typeof success === 'function' ? success(response.data) : success);
                        }

                        return this.refresh();
                    })
                    .catch(error => this.showRequestError(error));
            },


            /**
             * Acknowledge the given alert.
             */
            acknowledge(alert) {
                this.send('post', '/api/alerts/acknowledge', { key: alert.alert.key }, 'Acknowledged. No more reminders until it recovers.');
            },


            /**
             * Snooze the given alert, or its whole check, for the chosen number of minutes.
             */
            snooze(alert, event, wholeCheck = false) {
                const minutes = parseInt(event.target.value);

                event.target.value = '';

                if (!minutes) {
                    return;
                }

                const data = wholeCheck ? { check: alert.alert.check, minutes } : { key: alert.alert.key, minutes };

                this.send('post', '/api/alerts/snooze', data, response => 'Snoozed until ' + this.readableTimestamp(response.snoozed_until) + '.');
            },


            /**
             * Snooze the given check for the chosen number of minutes.
             */
            snoozeCheck(check, event) {
                const minutes = parseInt(event.target.value);

                event.target.value = '';

                if (minutes) {
                    this.send('post', '/api/alerts/snooze', { check: check.slug, minutes }, response => 'Snoozed until ' + this.readableTimestamp(response.snoozed_until) + '.');
                }
            },


            /**
             * Forget the given alert without a recovery, after confirmation.
             */
            clear(alert) {
                this.confirmAction('Forget "' + alert.alert.title + '" without sending a recovery? If the condition is still there, it starts over as a new alert.', () => {
                    this.send('post', '/api/alerts/clear', { key: alert.alert.key }, 'The alert was cleared.');
                });
            },


            /**
             * Send a test alert down the route of the chosen severity.
             */
            sendTest() {
                this.sendingTest = true;

                this.$http.post(Horizon.basePath + '/api/alerts/test', { severity: this.testSeverity })
                    .then(response => {
                        const result = response.data;

                        if (result.channels.length === 0) {
                            this.showAlert('error', 'No channel has a destination for ' + this.testSeverity + ' alerts.');
                        } else if (Object.keys(result.failed).length > 0) {
                            this.showAlert('error', 'Could not send to: ' + Object.entries(result.failed).map(([channel, error]) => channel + ' (' + error + ')').join(', ')
                                + (result.sent.length ? '. Sent to: ' + result.sent.join(', ') + '.' : '.'));
                        } else {
                            this.showAlert('success', 'Sent a test alert to: ' + result.sent.join(', ') + '.');
                        }
                    })
                    .catch(error => this.showRequestError(error))
                    .finally(() => this.sendingTest = false);
            },


            /**
             * Start a quiet window with a reason.
             */
            suppress() {
                this.send('post', '/api/alerts/quiet', this.suppression, 'Notifications are held back.').then(() => {
                    this.suppressing = false;
                    this.suppression.reason = '';
                });
            },


            /**
             * End the quiet window now.
             */
            endQuietWindow() {
                this.send('delete', '/api/alerts/quiet', {}, 'The quiet window ended. What still fires is sent on the next run.');
            },


            /**
             * Get the badge class of the given severity.
             */
            severityBadge(severity) {
                return SEVERITIES[severity] || 'badge-secondary';
            },


            /**
             * Get the display details of the given status.
             */
            status(name) {
                return STATUSES[name] || { badge: 'badge-secondary', help: '' };
            },


            /**
             * Describe how a past firing ended.
             */
            ending(entry) {
                let ending = ENDINGS[entry.ended] || entry.ended;

                if (entry.by) {
                    ending += ' by ' + entry.by;
                }

                if (entry.ended === 'resolved' && !entry.notifications) {
                    ending += ' before it was sent';
                }

                return ending;
            },


            /**
             * Get the given number of seconds as a short duration.
             */
            duration(seconds) {
                const time = moment.duration(Math.max(seconds, 0), 'seconds');

                if (seconds < 60) return Math.round(seconds) + 's';
                if (seconds < 3600) return time.minutes() + 'm ' + time.seconds() + 's';
                if (seconds < 86400) return time.hours() + 'h ' + time.minutes() + 'm';

                return Math.floor(time.asDays()) + 'd ' + time.hours() + 'h';
            },


            /**
             * Describe the given settings of a check.
             */
            describeSettings(settings) {
                return Object.entries(settings)
                    .filter(([key, value]) => value !== null && !(Array.isArray(value) && value.length === 0) && !(typeof value === 'object' && !Array.isArray(value) && Object.keys(value).length === 0))
                    .map(([key, value]) => key + ': ' + (typeof value === 'object' ? JSON.stringify(value) : value))
                    .join(', ');
            },
        },


        computed: {
            /**
             * Count the alerts of each status.
             */
            counts() {
                return ['pending', 'held', 'sent', 'resolving'].reduce((counts, status) => {
                    counts[status] = this.alerts.filter(alert => alert.status === status).length;

                    return counts;
                }, {});
            },


            /**
             * Get the slugs of the checks, for the history filter.
             */
            checkSlugs() {
                return this.checks.map(check => check.slug);
            },
        },
    }
</script>

<template>
    <div>
        <poll @poll="refresh" :interval="5" />

        <div v-if="ready && !enabled" class="alert alert-info mb-0">
            Alerts are disabled. Set <code>HORIZON_ALERTS=true</code> to run the checks and send alerts.
        </div>

        <template v-if="enabled">
            <div class="card overflow-hidden">
                <div class="card-header d-flex align-items-center justify-content-between">
                    <h2 class="h6 m-0">Alerts</h2>

                    <div class="d-flex align-items-center">
                        <select class="form-select form-select-sm me-2" style="width: auto;" v-model="testSeverity" aria-label="Severity of the test alert">
                            <option value="critical">Critical</option>
                            <option value="warning">Warning</option>
                            <option value="info">Info</option>
                        </select>

                        <button class="btn btn-outline-primary btn-sm me-2" @click="sendTest" :disabled="sendingTest">
                            Send Test
                        </button>

                        <button class="btn btn-outline-secondary btn-sm" @click="suppressing = !suppressing">
                            Suppress For&hellip;
                        </button>
                    </div>
                </div>

                <form v-if="suppressing" class="card-bg-secondary d-flex flex-wrap flex-md-nowrap gap-2 gap-md-0 align-items-center p-3" @submit.prevent="suppress">
                    <select class="form-select form-select-sm me-2" style="width: auto;" v-model.number="suppression.minutes" aria-label="Length of the quiet window">
                        <option :value="15">15 minutes</option>
                        <option :value="30">30 minutes</option>
                        <option :value="60">1 hour</option>
                        <option :value="240">4 hours</option>
                        <option :value="1440">1 day</option>
                    </select>

                    <input type="text" class="form-control form-control-sm me-2" maxlength="255" required placeholder="Reason, such as a planned migration" v-model="suppression.reason">

                    <button type="submit" class="btn btn-primary btn-sm text-nowrap">Hold Notifications</button>
                </form>

                <div class="card-bg-secondary">
                    <div class="row g-0 stats">
                        <div class="col-6 col-md-3" v-for="name in ['sent', 'pending', 'held', 'resolving']" :key="name">
                            <div class="p-4">
                                <small class="text-muted fw-bold" :title="status(name).help">{{ upperFirst(name) }}</small>

                                <p class="h4 mt-2 mb-0">{{ counts[name] || 0 }}</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div v-if="quietWindow" class="alert alert-warning d-flex align-items-center justify-content-between mt-4 mb-0">
                <span>
                    Notifications are held back until {{ readableTimestamp(quietWindow.until) }}<template v-if="quietWindow.reason">: {{ quietWindow.reason }}</template><template v-if="quietWindow.by"> ({{ quietWindow.by }})</template>.
                    Recoveries are still sent.
                </span>

                <button class="btn btn-outline-secondary btn-sm" @click="endQuietWindow">End Now</button>
            </div>

            <div class="card overflow-hidden mt-4">
                <ul class="nav nav-pills card-bg-secondary">
                    <li class="nav-item" v-for="name in ['firing', 'history', 'checks']" :key="name">
                        <a class="nav-link text-decoration-none" :class="{ active: tab === name }" href="#" @click.prevent="tab = name">
                            {{ upperFirst(name) }}
                        </a>
                    </li>
                </ul>

                <template v-if="tab === 'firing'">
                    <div v-if="!ready" class="d-flex align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                        <span>Loading...</span>
                    </div>

                    <div v-if="ready && alerts.length == 0" class="d-flex flex-column align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                        <span>Nothing is firing.</span>
                    </div>

                    <div class="table-responsive" v-if="ready && alerts.length > 0">
                        <table class="table table-hover mb-0">
                            <thead>
                            <tr>
                                <th>Alert</th>
                                <th>Status</th>
                                <th>Firing For</th>
                                <th>Notified</th>
                                <th class="text-end"></th>
                            </tr>
                            </thead>

                            <tbody>
                            <tr v-for="alert in alerts" :key="alert.alert.key">
                                <td class="wrap-cell">
                                    <span class="badge badge-sm me-1" :class="severityBadge(alert.alert.severity)">{{ alert.alert.severity }}</span>
                                    <a v-if="alert.alert.url" :href="alert.alert.url">{{ alert.alert.title }}</a>
                                    <span v-else>{{ alert.alert.title }}</span>

                                    <br>

                                    <small class="text-muted">{{ alert.alert.summary }}</small>
                                    <br>
                                    <small class="text-muted">{{ alert.alert.check }}</small>
                                </td>
                                <td class="wrap-cell">
                                    <span class="badge badge-sm" :class="status(alert.status).badge" :title="status(alert.status).help">{{ alert.status }}</span>

                                    <small v-if="alert.held === 'quiet'" class="d-block text-muted">Quiet window</small>
                                    <small v-if="alert.snoozed_until" class="d-block text-muted">Snoozed until {{ readableTimestamp(alert.snoozed_until) }}</small>
                                    <small v-if="alert.acknowledged_by" class="d-block text-muted">Acknowledged by {{ alert.acknowledged_by }}</small>
                                    <small v-if="Object.keys(alert.failed_channels).length" class="d-block text-danger">Failed: {{ Object.keys(alert.failed_channels).join(', ') }}</small>
                                </td>
                                <td class="text-muted">{{ duration(alert.duration) }}</td>
                                <td class="text-muted">
                                    <template v-if="alert.notifications">
                                        {{ alert.notifications }}&times;, last {{ readableTimestamp(alert.notified_at) }}
                                        <small class="d-block" v-if="alert.channels.length">{{ alert.channels.join(', ') }}</small>
                                    </template>
                                    <template v-else>-</template>
                                </td>
                                <td class="text-end text-nowrap">
                                    <button v-if="!alert.acknowledged_by && alert.status !== 'resolving'" class="btn btn-outline-primary btn-sm me-1" @click="acknowledge(alert)">Ack</button>

                                    <select class="form-select form-select-sm d-inline-block me-1" style="width: auto;" @change="snooze(alert, $event)" aria-label="Snooze the alert">
                                        <option value="">Snooze&hellip;</option>
                                        <option v-for="option in snoozes" :key="option.minutes" :value="option.minutes">{{ option.label }}</option>
                                    </select>

                                    <select class="form-select form-select-sm d-inline-block me-1" style="width: auto;" @change="snooze(alert, $event, true)" aria-label="Snooze the check">
                                        <option value="">Snooze check&hellip;</option>
                                        <option v-for="option in snoozes" :key="option.minutes" :value="option.minutes">{{ option.label }}</option>
                                    </select>

                                    <button class="btn btn-outline-danger btn-sm" @click="clear(alert)">Clear</button>
                                </td>
                            </tr>
                            </tbody>
                        </table>
                    </div>
                </template>

                <template v-if="tab === 'history'">
                    <div class="card-bg-secondary d-flex flex-wrap flex-md-nowrap gap-2 gap-md-0 align-items-center p-3">
                        <select class="form-select form-select-sm me-2" style="width: auto;" v-model="historyFilters.check" aria-label="Filter by check">
                            <option value="">All checks</option>
                            <option v-for="slug in checkSlugs" :key="slug" :value="slug">{{ slug }}</option>
                        </select>

                        <select class="form-select form-select-sm" style="width: auto;" v-model="historyFilters.severity" aria-label="Filter by severity">
                            <option value="">All severities</option>
                            <option value="critical">Critical</option>
                            <option value="warning">Warning</option>
                            <option value="info">Info</option>
                        </select>
                    </div>

                    <div v-if="history.length == 0" class="d-flex flex-column align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                        <span>No alert has ended yet.</span>
                    </div>

                    <div class="table-responsive" v-else>
                        <table class="table table-hover mb-0">
                            <thead>
                            <tr>
                                <th>Alert</th>
                                <th>Started</th>
                                <th>Lasted</th>
                                <th>Ended</th>
                                <th class="text-end">Notifications</th>
                            </tr>
                            </thead>

                            <tbody>
                            <tr v-for="(entry, index) in history" :key="index">
                                <td class="wrap-cell">
                                    <span class="badge badge-sm me-1" :class="severityBadge(entry.severity)">{{ entry.severity }}</span>
                                    {{ entry.title }}
                                    <br>
                                    <small class="text-muted">{{ entry.check }}</small>
                                </td>
                                <td class="text-muted">{{ readableTimestamp(entry.started_at) }}</td>
                                <td class="text-muted">{{ duration(entry.duration) }}</td>
                                <td>
                                    {{ ending(entry) }}
                                    <small v-if="entry.acknowledged_by" class="d-block text-muted">Acknowledged by {{ entry.acknowledged_by }}</small>
                                </td>
                                <td class="text-end text-muted">{{ entry.notifications }}</td>
                            </tr>
                            </tbody>
                        </table>
                    </div>
                </template>

                <template v-if="tab === 'checks'">
                    <div v-if="warnings.length" class="card-bg-secondary p-3">
                        <div class="alert alert-warning mb-0">
                            <p class="fw-bold mb-1">These settings do nothing or not what they seem to:</p>
                            <ul class="mb-0">
                                <li v-for="(warning, index) in warnings" :key="index">{{ warning }}</li>
                            </ul>
                        </div>
                    </div>

                    <div class="card-bg-secondary d-flex flex-wrap px-3 pt-3">
                        <div class="me-4 mb-3" v-for="(channels, severity) in routes" :key="severity">
                            <span class="badge badge-sm me-1" :class="severityBadge(severity)">{{ severity }}</span>
                            <small class="text-muted">{{ channels.length ? channels.join(', ') : 'goes nowhere' }}</small>
                        </div>

                        <small class="text-muted mb-3">The checks run every {{ interval }}s.</small>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                            <tr>
                                <th>Check</th>
                                <th>Settings</th>
                                <th>Status</th>
                                <th>Last Run</th>
                                <th class="text-end"></th>
                            </tr>
                            </thead>

                            <tbody>
                            <tr v-for="check in checks" :key="check.slug">
                                <td class="wrap-cell">
                                    <span class="badge badge-sm me-1" :class="severityBadge(check.severity)">{{ check.severity }}</span>
                                    {{ check.slug }}
                                    <small v-if="check.runs_in !== 'fleet'" class="d-block text-muted">Runs from {{ check.runs_in }} only</small>
                                </td>
                                <td class="wrap-cell"><small class="text-muted">{{ describeSettings(check.settings) }}</small></td>
                                <td class="wrap-cell">
                                    <span v-if="check.not_running" class="badge badge-sm badge-secondary">Not running</span>
                                    <span v-else-if="check.last_run && check.last_run.error" class="badge badge-sm badge-danger">Failing</span>
                                    <span v-else class="badge badge-sm badge-success">Running</span>

                                    <small v-if="check.not_running" class="d-block text-muted">{{ check.not_running }}</small>
                                    <small v-if="check.last_run && check.last_run.error" class="d-block text-danger">{{ check.last_run.error }}</small>
                                    <small v-if="check.snoozed_until" class="d-block text-muted">Snoozed until {{ readableTimestamp(check.snoozed_until) }}</small>
                                </td>
                                <td class="text-muted">
                                    <template v-if="check.last_run && check.last_run.ran_at">
                                        {{ readableTimestamp(check.last_run.ran_at) }}
                                        <small class="d-block">{{ check.last_run.duration }}ms, {{ check.last_run.alerts }} firing</small>
                                    </template>
                                    <template v-else>-</template>
                                </td>
                                <td class="text-end">
                                    <select v-if="!check.not_running" class="form-select form-select-sm d-inline-block" style="width: auto;" @change="snoozeCheck(check, $event)" aria-label="Snooze the check">
                                        <option value="">Snooze&hellip;</option>
                                        <option v-for="option in snoozes" :key="option.minutes" :value="option.minutes">{{ option.label }}</option>
                                    </select>
                                </td>
                            </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </div>
        </template>
    </div>
</template>
