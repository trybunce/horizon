<script type="text/ecmascript-6">
    import moment from 'moment';

    export default {
        components: {},


        /**
         * The component's data.
         */
        data() {
            return {
                stats: {},
                workers: [],
                workload: [],
                ready: false,
                sendingPauseRequest: false,
            };
        },


        /**
         * Prepare the component.
         */
        mounted() {
            document.title = "Horizon - Dashboard";
        },


        computed: {
            /**
             * Count the running master supervisors.
             */
            mastersCount() {
                return Object.keys(this.workers).length;
            },


            /**
             * Determine if the pause controls of single queues should be shown.
             */
            showsQueuePauseControls() {
                return this.stats.queuePausingSupported && !this.stats.allQueuesPaused;
            },


            /**
             * Determine the recent job period label.
             */
            recentJobsPeriod() {
                return !this.ready
                    ? 'Jobs Past Hour'
                    : `Jobs Past ${this.determinePeriod(this.stats.periods.recentJobs)}`;
            },


            /**
             * Determine the recently failed job period label.
             */
            failedJobsPeriod() {
                return !this.ready
                    ? 'Failed Jobs Past 7 Days'
                    : `Failed Jobs Past ${this.determinePeriod(this.stats.periods.failedJobs)}`;
            },
        },


        methods: {
            /**
             * Load the general stats.
             */
            loadStats() {
                return this.$http.get(Horizon.basePath + '/api/stats')
                    .then(response => {
                        this.stats = response.data;

                        if (Object.values(response.data.wait)[0]) {
                            this.stats.max_wait_time = Object.values(response.data.wait)[0];
                            this.stats.max_wait_queue = Object.keys(response.data.wait)[0].split(':')[1];
                        }
                    });
            },


            /**
             * Load the workers stats.
             */
            loadWorkers() {
                return this.$http.get(Horizon.basePath + '/api/masters')
                    .then(response => {
                        this.workers = response.data;
                    });
            },


            /**
             * Load the workload stats.
             */
            loadWorkload() {
                return this.$http.get(Horizon.basePath + '/api/workload')
                    .then(response => {
                        this.workload = response.data;
                    });
            },


            /**
             * Poll handler to refresh the stats at regular intervals.
             */
            refreshStatsPeriodically() {
                Promise.all([
                    this.loadStats(),
                    this.loadWorkers(),
                    this.loadWorkload(),
                ]).then(() => {
                    this.ready = true;
                });
            },


            /**
             * Ask for confirmation, then pause or resume every master supervisor.
             */
            confirmHorizonPause(pause) {
                this.$root.alert.type = 'confirmation';
                this.$root.alert.message = pause
                    ? 'Are you sure you want to pause Horizon? The workers on every server will stop processing jobs.'
                    : 'Are you sure you want to resume Horizon? The workers on every server will continue processing jobs.';
                this.$root.alert.confirmationProceed = () => {
                    this.sendPauseRequest(pause ? 'post' : 'delete', '/api/pause');
                };
            },


            /**
             * Pause or resume the given queue.
             */
            toggleQueuePause(connection, queue, paused) {
                this.sendPauseRequest(
                    paused ? 'delete' : 'post',
                    '/api/queues/' + encodeURIComponent(connection) + '/' + encodeURIComponent(queue) + '/pause'
                );
            },


            /**
             * Lift the pause of all queues.
             */
            resumeAllQueues() {
                this.sendPauseRequest('delete', '/api/queues/pause');
            },


            /**
             * Send a pause request and refresh the dashboard.
             */
            sendPauseRequest(method, path) {
                if (this.sendingPauseRequest) {
                    return;
                }

                this.sendingPauseRequest = true;

                this.$http[method](Horizon.basePath + path)
                    .then(() => {
                        this.refreshStatsPeriodically();
                    })
                    .catch(error => {
                        this.$root.alert.type = 'error';
                        this.$root.alert.autoClose = false;
                        this.$root.alert.message = error.response && error.response.data && error.response.data.message
                            ? error.response.data.message
                            : 'The request could not be completed.';
                    })
                    .finally(() => {
                        this.sendingPauseRequest = false;
                    });
            },


            /**
             * Get the route of the failed jobs for the given workload queue.
             */
            failedJobsRoute(queue) {
                return queue.split_queues
                    ? { name: 'failed-jobs' }
                    : { name: 'queue-jobs', params: { queue: queue.name, type: 'failed' } };
            },


            /**
             *  Count processes for the given supervisor.
             */
            countProcesses(processes) {
                return Object.values(processes).reduce((total, value) => total + value, 0).toLocaleString();
            },


            /**
             *  Format the memory of a supervisor or master and its limit, both in bytes.
             */
            formatMemory(memory, limit) {
                if (memory === null || memory === undefined) return '-';

                return limit ? `${this.formatBytes(memory)} / ${this.formatBytes(limit)}` : this.formatBytes(memory);
            },


            /**
             *  Format the Supervisor display name.
             */
            superVisorDisplayName(supervisor, worker) {
                return supervisor.replace(worker + ':', '');
            },


            /**
             *
             * @returns {string}
             */
            humanTime(time) {
                return moment.duration(time, "seconds").humanize().replace(/^(.)/g, function ($1) {
                    return $1.toUpperCase();
                });
            },


            /**
             * Determine the unit for the given timeframe.
             */
            determinePeriod(minutes) {
                return moment.duration(moment().diff(moment().subtract(minutes, "minutes"))).humanize().replace(/^An?\s/i, '').replace(/^(.)|\s(.)/g, function ($1) {
                    return $1.toUpperCase();
                });
            }
        }
    }
</script>

<template>
    <div>
        <poll @poll="refreshStatsPeriodically" :interval="5" />

        <div class="alert alert-warning d-flex align-items-center justify-content-between" v-if="stats.allQueuesPaused">
            <span>All queues are paused. No jobs will be processed until they are resumed.</span>

            <button class="btn btn-primary btn-sm" :disabled="sendingPauseRequest" @click.prevent="resumeAllQueues">
                Resume All
            </button>
        </div>

        <div class="card overflow-hidden">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Overview</h2>
            </div>

            <div class="card-bg-secondary">
                <div class="row g-0 stats">
                    <div class="col-6 col-md-3">
                        <div class="p-4">
                            <small class="text-muted fw-bold">Jobs Per Minute</small>

                            <p class="h4 mt-2 mb-0">
                                {{ stats.jobsPerMinute ? stats.jobsPerMinute.toLocaleString() : 0 }}
                            </p>
                        </div>
                    </div>

                    <div class="col-6 col-md-3">
                        <div class="p-4">
                            <small class="text-muted fw-bold" v-text="recentJobsPeriod"></small>

                            <p class="h4 mt-2 mb-0">
                                {{ stats.recentJobs ? stats.recentJobs.toLocaleString() : 0 }}
                            </p>
                        </div>
                    </div>

                    <div class="col-6 col-md-3">
                        <div class="p-4">
                            <small class="text-muted fw-bold" v-text="failedJobsPeriod"></small>

                            <p class="h4 mt-2 mb-0">
                                {{ stats.failedJobs ? stats.failedJobs.toLocaleString() : 0 }}
                            </p>
                        </div>
                    </div>

                    <div class="col-6 col-md-3">
                        <div class="p-4">
                            <small class="text-muted fw-bold">Status</small>

                            <div class="d-flex flex-wrap align-items-center mt-2">
                                <svg v-if="stats.status == 'running'" xmlns="http://www.w3.org/2000/svg" class="text-success" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" style="width: 1.5rem; height: 1.5rem;">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>

                                <svg v-if="stats.status == 'paused'" xmlns="http://www.w3.org/2000/svg" class="text-warning" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" style="width: 1.5rem; height: 1.5rem;">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M14.25 9v6m-4.5 0V9M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>

                                <svg v-if="stats.status == 'inactive'" xmlns="http://www.w3.org/2000/svg" class="text-danger" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" style="width: 1.5rem; height: 1.5rem;">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z" />
                                </svg>

                                <p class="h4 mb-0 ms-2">{{ {running: 'Active', paused: 'Paused', inactive: 'Inactive'}[stats.status] }}</p>

                                <button v-if="stats.status == 'running'" class="btn btn-secondary btn-sm ms-auto" :disabled="sendingPauseRequest" @click.prevent="confirmHorizonPause(true)">
                                    Pause
                                </button>

                                <button v-if="stats.status == 'paused'" class="btn btn-secondary btn-sm ms-auto" :disabled="sendingPauseRequest" @click.prevent="confirmHorizonPause(false)">
                                    Resume
                                </button>
                            </div>

                            <small v-if="stats.status == 'paused' && stats.pausedMasters < mastersCount" class="text-muted">
                                {{ stats.pausedMasters }} of {{ mastersCount }} masters paused
                            </small>
                        </div>
                    </div>
                </div>

                <div class="row g-0 stats">
                    <div class="col-6 col-md-3">
                        <div class="p-4 mb-0">
                            <small class="text-muted fw-bold">Total Processes</small>

                            <p class="h4 mt-2">
                                {{ stats.processes ? stats.processes.toLocaleString() : 0 }}
                            </p>
                        </div>
                    </div>

                    <div class="col-6 col-md-3">
                        <div class="p-4 mb-0">
                            <small class="text-muted fw-bold">Max Wait Time</small>

                            <p class="mt-2 mb-0">
                                {{ stats.max_wait_time ? humanTime(stats.max_wait_time) : '-' }}
                            </p>

                            <small class="mt-1" v-if="stats.max_wait_queue">({{ stats.max_wait_queue }})</small>
                        </div>
                    </div>

                    <div class="col-6 col-md-3">
                        <div class="p-4 mb-0">
                            <small class="text-muted fw-bold">Max Runtime</small>

                            <p class="h4 mt-2">
                                {{ stats.queueWithMaxRuntime ? stats.queueWithMaxRuntime : '-' }}
                            </p>
                        </div>
                    </div>

                    <div class="col-6 col-md-3">
                        <div class="p-4 mb-0">
                            <small class="text-muted fw-bold">Max Throughput</small>

                            <p class="h4 mt-2">
                                {{ stats.queueWithMaxThroughput ? stats.queueWithMaxThroughput : '-' }}
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card overflow-hidden mt-4" v-if="workload.length">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Current Workload</h2>
            </div>

            <div class="alert alert-secondary rounded-0 border-0 mb-0" v-if="ready && !stats.queuePausingSupported">
                Pausing single queues requires Laravel 12.40 or later and a default cache store shared with the workers (not "array" or "null").
            </div>

            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th>Queue</th>
                        <th class="text-end" style="width: 220px;">Pending / Delayed / Failed</th>
                        <th class="text-end" style="width: 120px;">Processes</th>
                        <th class="text-end" style="width: 180px;">Wait</th>
                        <th class="text-end" style="width: 110px;" v-if="showsQueuePauseControls"></th>
                    </tr>
                    </thead>

                    <tbody>
                        <template v-for="queue in workload">
                            <tr>
                                <td class="wrap-cell" :class="{ 'fw-bold': queue.split_queues }">
                                    <span v-if="queue.split_queues">{{ queue.name.replace(/,/g, ', ') }}</span>
                                    <router-link v-else :to="{ name: 'queue-jobs', params: { queue: queue.name, type: 'pending' }}">{{ queue.name }}</router-link>
                                    <span class="ms-1 badge badge-warning badge-sm" v-if="queue.paused">Paused</span>
                                </td>
                                <td class="text-end text-muted" :class="{ 'fw-bold': queue.split_queues }">
                                    {{ queue.length ? queue.length.toLocaleString() : 0 }}
                                    / {{ queue.delayed ? queue.delayed.toLocaleString() : 0 }}
                                    / <router-link v-if="queue.failed > 0" class="text-danger" :to="failedJobsRoute(queue)">{{ queue.failed.toLocaleString() }}</router-link><span v-else>{{ queue.failed === 0 ? 0 : '-' }}</span>
                                </td>
                                <td class="text-end text-muted" :class="{ 'fw-bold': queue.split_queues }">{{ queue.processes ? queue.processes.toLocaleString() : 0 }}</td>
                                <td class="text-end text-muted" :class="{ 'fw-bold': queue.split_queues }">{{ humanTime(queue.wait) }}</td>
                                <td class="text-end" v-if="showsQueuePauseControls">
                                    <button class="btn btn-secondary btn-sm" :disabled="sendingPauseRequest" @click.prevent="toggleQueuePause(queue.connection, queue.name, queue.paused)">
                                        {{ queue.paused ? 'Resume' : 'Pause' }}
                                    </button>
                                </td>
                            </tr>

                            <tr v-for="split_queue in queue.split_queues">
                                <td class="wrap-cell">
                                    <svg class="icon info-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd" />
                                    </svg>

                                    <router-link :to="{ name: 'queue-jobs', params: { queue: split_queue.name, type: 'pending' }}">{{ split_queue.name }}</router-link>
                                    <span class="ms-1 badge badge-warning badge-sm" v-if="split_queue.paused">Paused</span>
                                </td>
                                <td class="text-end text-muted">
                                    {{ split_queue.length ? split_queue.length.toLocaleString() : 0 }}
                                    / {{ split_queue.delayed ? split_queue.delayed.toLocaleString() : 0 }}
                                    / <router-link v-if="split_queue.failed > 0" class="text-danger" :to="failedJobsRoute(split_queue)">{{ split_queue.failed.toLocaleString() }}</router-link><span v-else>{{ split_queue.failed === 0 ? 0 : '-' }}</span>
                                </td>
                                <td class="text-end text-muted">-</td>
                                <td class="text-end text-muted">{{ humanTime(split_queue.wait) }}</td>
                                <td class="text-end" v-if="showsQueuePauseControls">
                                    <button class="btn btn-secondary btn-sm" :disabled="sendingPauseRequest" @click.prevent="toggleQueuePause(queue.connection, split_queue.name, split_queue.paused)">
                                        {{ split_queue.paused ? 'Resume' : 'Pause' }}
                                    </button>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </div>


        <div class="card overflow-hidden mt-4" v-for="worker in workers" :key="worker.name">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">
                    {{ worker.name }}
                    <small class="text-muted fw-normal ms-2" v-if="worker.memory" title="Memory of the master supervisor">{{ formatMemory(worker.memory, worker.memory_limit) }}</small>
                </h2>

                <svg v-if="worker.status == 'running'" xmlns="http://www.w3.org/2000/svg" class="text-success" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" style="width: 1.5rem; height: 1.5rem;">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>

                <svg v-if="worker.status == 'paused'" xmlns="http://www.w3.org/2000/svg" class="text-warning" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" style="width: 1.5rem; height: 1.5rem;">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M14.25 9v6m-4.5 0V9M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
            </div>

            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th>Supervisor</th>
                        <th>Connection</th>
                        <th>Queues</th>
                        <th class="text-end" style="width: 120px;">Processes</th>
                        <th class="text-end" style="width: 180px;">Memory</th>
                        <th class="text-end" style="width: 180px;">Balancing</th>
                    </tr>
                    </thead>

                    <tbody>
                    <tr v-for="supervisor in worker.supervisors">
                        <td>
                            <svg v-if="supervisor.status == 'paused'" class="fill-warning me-1" viewBox="0 0 20 20" style="width: 1rem; height: 1rem;">
                                <path d="M2.93 17.07A10 10 0 1 1 17.07 2.93 10 10 0 0 1 2.93 17.07zm12.73-1.41A8 8 0 1 0 4.34 4.34a8 8 0 0 0 11.32 11.32zM7 6h2v8H7V6zm4 0h2v8h-2V6z" />
                            </svg>
                            <svg v-if="supervisor.status == 'inactive'" class="fill-danger me-1" viewBox="0 0 20 20" style="width: 1rem; height: 1rem;">
                                <path d="M2.93 17.07A10 10 0 1 1 17.07 2.93 10 10 0 0 1 2.93 17.07zm1.41-1.41A8 8 0 1 0 15.66 4.34 8 8 0 0 0 4.34 15.66zm9.9-8.49L11.41 10l2.83 2.83-1.41 1.41L10 11.41l-2.83 2.83-1.41-1.41L8.59 10 5.76 7.17l1.41-1.41L10 8.59l2.83-2.83 1.41 1.41z" />
                            </svg>
                            {{ superVisorDisplayName(supervisor.name, worker.name) }}
                        </td>
                        <td class="text-muted">{{ supervisor.options.connection }}</td>
                        <td class="text-muted wrap-cell">{{ supervisor.options.queue.replace(/,/g, ', ') }}</td>
                        <td class="text-end text-muted">{{ countProcesses(supervisor.processes) }}</td>
                        <td class="text-end text-muted">{{ formatMemory(supervisor.memory, supervisor.memory_limit) }}</td>
                        <td class="text-end text-muted" v-if="supervisor.options.balance">
                            {{ upperFirst(supervisor.options.balance) }}
                        </td>
                        <td class="text-end text-muted" v-else>
                            Disabled
                        </td>
                    </tr>
                    </tbody>
                </table>
            </div>
        </div>


    </div>
</template>
