<script type="text/ecmascript-6">
    import moment from 'moment-timezone';

    const STATES = {
        held: { label: 'Held', badge: 'badge-secondary', help: 'Held while its job waits or runs.' },
        stranded: { label: 'Stranded', badge: 'badge-danger', help: 'Its job is done or already started, but the lock is still held.' },
        job_missing: { label: 'Job missing', badge: 'badge-danger', help: 'Horizon no longer stores the job holding this lock.' },
        unlinked: { label: 'Never queued', badge: 'badge-warning', help: 'No queued job was seen for this lock within 10 minutes.' },
        foreign_owner: { label: 'Other owner', badge: 'badge-warning', help: 'Another owner holds the lock now.' },
        unverified: { label: 'Unverified', badge: 'badge-warning', help: 'The lock could not be checked against the cache.' },
    };

    export default {
        /**
         * The component's data.
         */
        data() {
            return {
                ready: false,
                enabled: true,
                locks: [],
                counts: { held: 0, flagged: 0 },
                skipped: [],
                limits: [],
                discardGroups: [],
                debounces: [],
                debounceSupported: false,
                summary: { skipped: 0, held_back: 0, dropped: 0, throttled_exceptions: 0 },
                onlyFlagged: false,
                showRecentSkips: false,
                selectedIds: [],
                releasing: false,
            };
        },


        /**
         * Prepare the component.
         */
        mounted() {
            document.title = 'Horizon - Locks & Limits';
        },


        watch: {
            onlyFlagged() {
                this.loadLocks();
            },
        },


        methods: {
            /**
             * Load the locks and the limits.
             */
            refresh() {
                return Promise.all([this.loadLocks(), this.loadLimits()]).then(() => {
                    this.ready = true;
                });
            },


            /**
             * Load the held locks and the recently skipped dispatches.
             */
            loadLocks() {
                return this.$http.get(Horizon.basePath + '/api/locks/unique', { params: { flagged: this.onlyFlagged ? 1 : 0, limit: 500 } })
                    .then(response => {
                        this.enabled = response.data.enabled;
                        this.locks = response.data.locks;
                        this.counts = response.data.counts;
                        this.skipped = response.data.skipped;
                    });
            },


            /**
             * Load the rate limits, skipped dispatches, and debounced jobs.
             */
            loadLimits() {
                return this.$http.get(Horizon.basePath + '/api/locks/limits')
                    .then(response => {
                        this.limits = response.data.limits;
                        this.discardGroups = response.data.discard_groups;
                        this.debounces = response.data.debounces;
                        this.debounceSupported = response.data.debounce_supported;
                        this.summary = response.data.summary;
                    });
            },


            /**
             * Release the given lock after confirmation.
             */
            release(lock) {
                this.confirmAction('Are you sure you want to release the lock of ' + (lock.job || lock.key) + '? A new dispatch of the job can then take it.', () => {
                    this.$http.delete(Horizon.basePath + '/api/locks/unique', { data: { key: lock.key, owner: lock.owner } })
                        .then(response => {
                            this.showAlert('success', response.data.released ? 'The lock was released.' : 'The lock was no longer held.');

                            this.loadLocks();
                        })
                        .catch(error => this.showRequestError(error));
                });
            },


            /**
             * Release the selected locks after confirmation.
             */
            releaseSelected() {
                const locks = this.selectedLocks.map(({ key, owner }) => ({ key, owner }));
                const inUse = this.selectedLocks.filter(lock => lock.state === 'held').length;

                const message = 'Are you sure you want to release ' + this.countLocks(locks.length) + '? New dispatches of the same jobs can then go through.'
                    + (inUse ? ' ' + inUse + (inUse === 1 ? ' is' : ' are') + ' still in use by a waiting or running job, which could then run twice at the same time.' : '');

                this.confirmAction(message, () => {
                    this.releasing = true;

                    this.$http.post(Horizon.basePath + '/api/locks/release', { locks })
                        .then(response => {
                            this.selectedIds = [];

                            this.showAlert('success', 'Released ' + this.countLocks(response.data.released)
                                + (response.data.skipped ? ', skipped ' + response.data.skipped + ' (no longer held by the same job).' : '.'));

                            this.loadLocks();
                        })
                        .catch(error => this.showRequestError(error))
                        .finally(() => this.releasing = false);
                });
            },


            /**
             * Release the stranded locks after confirmation.
             */
            releaseStranded() {
                this.confirmAction('Are you sure you want to release every lock whose job is done or no longer stored by Horizon?', () => {
                    this.releasing = true;

                    this.$http.post(Horizon.basePath + '/api/locks/release-stranded')
                        .then(response => {
                            this.showAlert('success', 'Released ' + response.data.released + ' stranded locks' + (response.data.skipped ? ', skipped ' + response.data.skipped + '.' : '.'));

                            this.loadLocks();
                        })
                        .catch(error => this.showRequestError(error))
                        .finally(() => this.releasing = false);
                });
            },


            /**
             * Get an ID for the given lock that changes once another owner takes it.
             */
            lockId(lock) {
                return lock.key + '|' + lock.owner;
            },


            /**
             * Determine if the given lock can be released.
             */
            canRelease(lock) {
                return lock.owner && lock.state !== 'foreign_owner';
            },


            /**
             * Get the given number of locks in words.
             */
            countLocks(count) {
                return count + (count === 1 ? ' lock' : ' locks');
            },


            /**
             * Get the display details of the given lock state.
             */
            state(name) {
                return STATES[name] || { label: name, badge: 'badge-secondary', help: '' };
            },


            /**
             * Get the time elapsed since the given timestamp.
             */
            since(timestamp) {
                return moment(timestamp * 1000).fromNow(true);
            },


            /**
             * Get a short description of the configuration of the given limit.
             */
            describeConfig(limit) {
                const config = limit.config || {};
                const parts = [];

                if (config.limit) {
                    parts.push(config.limit + ' per ' + config.window + 's');
                }

                if (config.release_after) {
                    parts.push('release after ' + config.release_after + 's');
                }

                if (config.expire_after) {
                    parts.push('expire after ' + config.expire_after + 's');
                }

                return parts.join(', ') || '-';
            },
        },


        computed: {
            /**
             * The listed locks that can be released.
             */
            releasableLocks() {
                return this.locks.filter(lock => this.canRelease(lock));
            },


            /**
             * The selected locks that are still listed with the owner they were selected with.
             */
            selectedLocks() {
                return this.releasableLocks.filter(lock => this.selectedIds.includes(this.lockId(lock)));
            },


            /**
             * Whether every listed lock that can be released is selected.
             */
            allSelected: {
                get() {
                    return this.releasableLocks.length > 0 && this.selectedLocks.length === this.releasableLocks.length;
                },

                set(selected) {
                    this.selectedIds = selected ? this.releasableLocks.map(this.lockId) : [];
                },
            },


            /**
             * Determine if any stranded locks can be released.
             */
            hasStrandedLocks() {
                return this.locks.some(lock => ['stranded', 'job_missing'].includes(lock.state));
            },


            /**
             * Determine if the debounced jobs card should be shown.
             */
            showDebounces() {
                return this.debounces.length > 0 || this.debounceSupported;
            },
        },
    }
</script>

<template>
    <div>
        <poll @poll="refresh" :interval="5" />

        <div class="card overflow-hidden">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Locks &amp; Limits</h2>
            </div>

            <div class="card-bg-secondary">
                <div class="row g-0 stats">
                    <div class="col-6 col-md-3">
                        <div class="p-4">
                            <small class="text-muted fw-bold">Locks Held</small>

                            <p class="h4 mt-2 mb-0">
                                {{ counts.held.toLocaleString() }}
                                <small v-if="counts.flagged" class="text-danger h6">({{ counts.flagged }} flagged)</small>
                            </p>
                        </div>
                    </div>

                    <div class="col-6 col-md-3">
                        <div class="p-4">
                            <small class="text-muted fw-bold">Dispatches Skipped (24h)</small>

                            <p class="h4 mt-2 mb-0">{{ summary.skipped.toLocaleString() }}</p>
                        </div>
                    </div>

                    <div class="col-6 col-md-3">
                        <div class="p-4">
                            <small class="text-muted fw-bold">Jobs Held Back (24h)</small>

                            <p class="h4 mt-2 mb-0">{{ summary.held_back.toLocaleString() }}</p>
                        </div>
                    </div>

                    <div class="col-6 col-md-3">
                        <div class="p-4">
                            <small class="text-muted fw-bold">Throttled Exceptions (24h)</small>

                            <p class="h4 mt-2 mb-0">{{ summary.throttled_exceptions.toLocaleString() }}</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div v-if="ready && !enabled" class="alert alert-info mt-4 mb-0">
            Lock insights are disabled. Set <code>HORIZON_LOCK_INSIGHTS=true</code> to track held locks and skipped dispatches.
        </div>

        <div class="card overflow-hidden mt-4">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Held Locks</h2>

                <div class="d-flex align-items-center">
                    <div class="form-check form-switch mb-0 me-3">
                        <input class="form-check-input" type="checkbox" role="switch" id="onlyFlaggedLocks" v-model="onlyFlagged">
                        <label class="form-check-label" for="onlyFlaggedLocks">Only flagged</label>
                    </div>

                    <button class="btn btn-outline-danger btn-sm me-2 text-nowrap" @click="releaseSelected" :disabled="releasing || !selectedLocks.length">
                        Release Selected<span v-if="selectedLocks.length"> ({{ selectedLocks.length }})</span>
                    </button>

                    <button class="btn btn-primary btn-sm" @click="releaseStranded" :disabled="releasing || !hasStrandedLocks">
                        Release Stranded
                    </button>
                </div>
            </div>

            <div v-if="!ready" class="d-flex align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <span>Loading...</span>
            </div>

            <div v-if="ready && locks.length == 0" class="d-flex flex-column align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <span>{{ onlyFlagged ? 'There are no flagged locks.' : 'There are no held locks.' }}</span>
            </div>

            <div class="table-responsive" v-if="ready && locks.length > 0">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th class="table-fit">
                            <input type="checkbox" class="form-check-input" v-model="allSelected" :indeterminate="selectedLocks.length > 0 && !allSelected" :disabled="!releasableLocks.length" aria-label="Select all locks">
                        </th>
                        <th>Job</th>
                        <th>State</th>
                        <th>Held For</th>
                        <th>Expires</th>
                        <th class="text-end"></th>
                    </tr>
                    </thead>

                    <tbody>
                    <tr v-for="lock in locks" :key="lock.key">
                        <td class="table-fit">
                            <input type="checkbox" class="form-check-input" :value="lockId(lock)" v-model="selectedIds" v-if="canRelease(lock)" :aria-label="'Select the lock of ' + (lock.job || lock.key)">
                        </td>
                        <td class="wrap-cell">
                            <span :title="lock.job">{{ lock.job ? jobBaseName(lock.job) : lock.key }}</span>
                            <small class="ms-1 badge badge-secondary badge-sm">{{ lock.kind }}</small>

                            <br>

                            <small class="text-muted" :title="lock.key">
                                <template v-if="lock.unique_id">ID: {{ lock.unique_id }} | </template>
                                <router-link v-if="lock.job_id && lock.state != 'job_missing' && lock.state != 'unlinked'" :to="{ name: 'job-preview', params: { type: 'pending', jobId: lock.job_id } }">
                                    Job
                                </router-link>
                                <template v-else>Job {{ lock.job_id || '-' }}</template>
                            </small>
                        </td>
                        <td>
                            <span class="badge badge-sm" :class="state(lock.state).badge" :title="state(lock.state).help">
                                {{ state(lock.state).label }}
                            </span>
                        </td>
                        <td class="text-muted">{{ since(lock.held_since) }}</td>
                        <td class="text-muted">{{ lock.expires_at ? readableTimestamp(lock.expires_at) : 'Never' }}</td>
                        <td class="text-end">
                            <button v-if="canRelease(lock)" class="btn btn-outline-danger btn-sm" @click="release(lock)">
                                Release
                            </button>
                        </td>
                    </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card overflow-hidden mt-4">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Skipped Dispatches (24h)</h2>

                <button v-if="skipped.length" class="btn btn-outline-primary btn-sm" @click="showRecentSkips = !showRecentSkips">
                    {{ showRecentSkips ? 'Show by job' : 'Show recent' }}
                </button>
            </div>

            <div v-if="ready && discardGroups.length == 0 && !showRecentSkips" class="d-flex flex-column align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <span>No dispatches were skipped because their unique lock was held.</span>
            </div>

            <div class="table-responsive" v-if="!showRecentSkips && discardGroups.length > 0">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th>Job</th>
                        <th class="text-end">Skipped</th>
                    </tr>
                    </thead>

                    <tbody>
                    <tr v-for="group in discardGroups" :key="group.job">
                        <td class="wrap-cell" :title="group.job">{{ jobBaseName(group.job) }}</td>
                        <td class="text-end text-muted">{{ group.count.toLocaleString() }}</td>
                    </tr>
                    </tbody>
                </table>
            </div>

            <div class="table-responsive" v-if="showRecentSkips">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th>Job</th>
                        <th>Unique ID</th>
                        <th class="text-end">Skipped At</th>
                    </tr>
                    </thead>

                    <tbody>
                    <tr v-for="(skip, index) in skipped" :key="index">
                        <td class="wrap-cell" :title="skip.job">{{ jobBaseName(skip.job) }}</td>
                        <td class="text-muted">{{ skip.unique_id }}</td>
                        <td class="text-end text-muted">{{ readableTimestamp(skip.at) }}</td>
                    </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div v-if="showDebounces" class="card overflow-hidden mt-4">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Debounced Jobs (24h)</h2>
            </div>

            <div v-if="debounces.length == 0" class="d-flex flex-column align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <span>No debounced jobs were dispatched.</span>
            </div>

            <div class="table-responsive" v-else>
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th>Job</th>
                        <th class="text-end">Queued</th>
                        <th class="text-end">Superseded</th>
                        <th class="text-end">Forced By Max Wait</th>
                    </tr>
                    </thead>

                    <tbody>
                    <tr v-for="debounce in debounces" :key="debounce.job">
                        <td class="wrap-cell" :title="debounce.job">{{ jobBaseName(debounce.job) }}</td>
                        <td class="text-end text-muted">{{ debounce.counts.queued.toLocaleString() }}</td>
                        <td class="text-end text-muted">{{ debounce.counts.superseded.toLocaleString() }}</td>
                        <td class="text-end text-muted">{{ debounce.counts.forced.toLocaleString() }}</td>
                    </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card overflow-hidden mt-4">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Rate Limits, Throttles &amp; Overlaps (24h)</h2>
            </div>

            <div v-if="ready && limits.length == 0" class="d-flex flex-column align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <span>No job was held back by Horizon's job middleware.</span>
            </div>

            <div class="table-responsive" v-if="limits.length > 0">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th>Limit</th>
                        <th>Job</th>
                        <th>Config</th>
                        <th class="text-end">Held Back</th>
                        <th class="text-end">Dropped</th>
                        <th class="text-end">Exceptions</th>
                    </tr>
                    </thead>

                    <tbody>
                    <tr v-for="limit in limits" :key="limit.type + limit.name + limit.job">
                        <td class="wrap-cell">
                            {{ limit.name }}
                            <small class="ms-1 badge badge-secondary badge-sm">{{ limit.type.replace('_', ' ') }}</small>
                        </td>
                        <td class="wrap-cell" :title="limit.job">{{ jobBaseName(limit.job) }}</td>
                        <td class="text-muted">{{ describeConfig(limit) }}</td>
                        <td class="text-end text-muted">{{ limit.released.toLocaleString() }}</td>
                        <td class="text-end" :class="limit.dropped ? 'text-danger' : 'text-muted'">{{ limit.dropped.toLocaleString() }}</td>
                        <td class="text-end text-muted" :title="limit.last_exception ? limit.last_exception.class + ': ' + limit.last_exception.message + ' (' + limit.last_exception.location + ')' : ''">
                            {{ limit.exceptions.toLocaleString() }}
                        </td>
                    </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>
