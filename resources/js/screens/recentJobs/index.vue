<script type="text/ecmascript-6">
    import JobRow from './job-row.vue';
    import MoveJobs from './move-jobs.vue';
    import RescheduleJob from './reschedule-job.vue';

    export default {
        /**
         * The component's data.
         */
        data() {
            return {
                ready: false,
                loadingNewEntries: false,
                hasNewEntries: false,
                page: 1,
                perPage: 50,
                total: null,
                cursors: [-1],
                jobs: [],
                nameSearchPhrase: '',
                searchTimeout: null,
                lastRequest: 0,
                now: Date.now() / 1000,
                clock: null,
                busyJobs: [],
                stoppingJobs: [],
                emptying: false,
                clearingStale: false,
            };
        },


        /**
         * Components
         */
        components: {
            JobRow,
            MoveJobs,
            RescheduleJob,
        },


        /**
         * Prepare the component.
         */
        mounted() {
            this.updatePageTitle();

            this.loadJobs();

            this.clock = setInterval(() => {
                this.now = Date.now() / 1000;
            }, 1000);
        },


        /**
         * Clean up the component.
         */
        beforeUnmount() {
            clearInterval(this.clock);

            clearTimeout(this.searchTimeout);
        },


        computed: {
            /**
             * The type of jobs being listed.
             */
            type() {
                return this.$route.params.type;
            },


            /**
             * The queue the jobs are scoped to, if any.
             */
            queue() {
                return this.$route.params.queue;
            },


            /**
             * The job state tabs.
             */
            tabs() {
                return [
                    { type: 'reserved', label: 'In Progress' },
                    { type: 'pending', label: 'Pending' },
                    { type: 'scheduled', label: 'Scheduled' },
                    { type: 'retries', label: 'Retries' },
                    { type: 'completed', label: 'Completed' },
                    { type: 'failed', label: 'Failed' },
                ];
            },


            /**
             * The label of the current tab.
             */
            label() {
                const tab = this.tabs.find(tab => tab.type === this.type);

                return tab ? tab.label : this.upperFirst(this.type || '');
            },


            /**
             * Determine if the jobs of the current type have actions.
             */
            hasActions() {
                return ['reserved', 'pending', 'scheduled', 'retries'].includes(this.type);
            },


            /**
             * Determine if any of the listed jobs in progress are stale.
             */
            hasStaleJobs() {
                return this.type === 'reserved' && this.jobs.some(job => job.stale);
            },


            /**
             * The connection of the queue the jobs are scoped to.
             */
            queueConnection() {
                return this.$route.query.connection || Horizon.default_connection;
            },


            /**
             * Determine if there is a page after the current one.
             */
            hasNextPage() {
                return this.total === null || this.total === undefined
                    ? this.jobs.length >= this.perPage
                    : this.page < Math.ceil(this.total / this.perPage);
            },
        },


        /**
         * Watch these properties for changes.
         */
        watch: {
            '$route'() {
                this.updatePageTitle();

                this.resetPagination();

                this.loadJobs();
            },

            nameSearchPhrase() {
                clearTimeout(this.searchTimeout);

                this.searchTimeout = setTimeout(() => {
                    this.resetPagination();

                    this.loadJobs();
                }, 500);
            },

            '$root.autoLoadsNewEntries'(autoLoadsNewEntries) {
                if (autoLoadsNewEntries && this.hasNewEntries) {
                    this.hasNewEntries = false;
                }
            }
        },


        methods: {
            /**
             * Load the jobs of the current type.
             */
            loadJobs(starting = -1, refreshing = false) {
                if (!refreshing) {
                    this.ready = false;
                }

                const request = ++this.lastRequest;

                this.$http.get(Horizon.basePath + this.endpoint(), { params: this.queryParameters(starting) })
                    .then(response => {
                        if (request !== this.lastRequest) {
                            return;
                        }

                        if (!this.$root.autoLoadsNewEntries && refreshing && this.jobs.length && response.data.jobs[0]?.id !== this.jobs[0]?.id) {
                            this.hasNewEntries = true;
                        } else {
                            this.jobs = response.data.jobs;

                            this.total = response.data.total;
                        }

                        this.ready = true;
                    });
            },


            /**
             * Get the API endpoint for the current type.
             */
            endpoint() {
                if (this.type === 'reserved') {
                    return '/api/jobs/reserved';
                }

                if (this.type === 'scheduled' || this.type === 'retries') {
                    return '/api/jobs/delayed';
                }

                if (this.type === 'pending' && this.queue) {
                    return '/api/jobs/queues/' + encodeURIComponent(this.queue);
                }

                return '/api/jobs/' + this.type;
            },


            /**
             * Get the query parameters for the current type, queue and search.
             */
            queryParameters(starting) {
                const params = { starting_at: starting };

                if (this.type === 'scheduled' || this.type === 'retries') {
                    params.filter = this.type === 'scheduled' ? 'scheduled' : 'retry';
                }

                if (this.queue && this.type !== 'pending') {
                    params.queue = this.queue;
                }

                if (this.nameSearchPhrase) {
                    params.name = this.nameSearchPhrase;
                }

                return params;
            },


            /**
             * Get the route of the given tab.
             */
            tabRoute(type) {
                if (this.queue) {
                    return { name: 'queue-jobs', params: { queue: this.queue, type } };
                }

                return type === 'failed' ? { name: 'failed-jobs' } : { name: 'jobs', params: { type } };
            },


            loadNewEntries() {
                this.jobs = [];

                this.loadJobs(-1, false);

                this.hasNewEntries = false;
            },


            /**
             * Poll handler to refresh the jobs at regular intervals.
             */
            refreshJobsPeriodically() {
                if (this.page != 1) {
                    return;
                }

                this.loadJobs(-1, true);
            },


            /**
             * Load the jobs for the previous page.
             */
            previous() {
                this.page -= 1;

                this.loadJobs(this.cursors[this.page - 1]);

                this.hasNewEntries = false;
            },


            /**
             * Load the jobs for the next page.
             */
            next() {
                this.cursors[this.page] = this.jobs[this.jobs.length - 1].index;

                this.page += 1;

                this.loadJobs(this.cursors[this.page - 1]);

                this.hasNewEntries = false;
            },


            /**
             * Go back to the first page.
             */
            resetPagination() {
                this.page = 1;

                this.cursors = [-1];

                this.hasNewEntries = false;
            },


            /**
             * Delete the given pending or delayed job.
             */
            deleteJob(job) {
                this.confirmAction('Are you sure you want to delete this job?', () => {
                    this.runJobAction(job, () => this.$http.delete(Horizon.basePath + '/api/jobs/' + encodeURIComponent(job.id)), () => this.removeJob(job));
                });
            },


            /**
             * Move the given delayed job onto its queue right away.
             */
            performJob(job) {
                this.runJobAction(job, () => this.$http.post(Horizon.basePath + '/api/jobs/perform/' + encodeURIComponent(job.id)), () => this.removeJob(job));
            },


            /**
             * Open the dialog for changing the time the given delayed job runs at.
             */
            rescheduleJob(job) {
                this.$refs.rescheduleJob.open(job);
            },


            /**
             * Show the new time of the given rescheduled job, or drop it from the list when it runs now.
             *
             * The list may have been refreshed while the dialog was open, so the job is found by its ID.
             */
            jobRescheduled(job, result) {
                if (result.performed) {
                    this.removeJob(job);

                    return;
                }

                this.jobs = this.jobs
                    .map(entry => entry.id === job.id ? { ...entry, available_at: result.available_at } : entry)
                    .sort((a, b) => a.available_at - b.available_at);
            },


            /**
             * Stop the given running job.
             */
            stopJob(job) {
                this.confirmAction('Are you sure you want to stop this job? Its worker will be killed and the job will be marked as failed.', () => {
                    this.runJobAction(job, () => this.$http.post(Horizon.basePath + '/api/jobs/stop/' + encodeURIComponent(job.id)), () => this.stoppingJobs.push(job.id), error => {
                        if (error.response?.data?.stale) {
                            this.jobs = this.jobs.map(entry => entry.id === job.id ? { ...entry, stale: true } : entry);
                        }
                    });
                });
            },


            /**
             * Remove the stale jobs from the jobs in progress.
             */
            clearStaleJobs() {
                this.confirmAction('Are you sure you want to clear the stale jobs? They will be removed from the jobs in progress, without changing their queues.', () => {
                    this.clearingStale = true;

                    this.$http.delete(Horizon.basePath + '/api/jobs/reserved/stale')
                        .then(response => {
                            this.showAlert('success', 'Cleared ' + response.data.cleared + (response.data.cleared === 1 ? ' stale job.' : ' stale jobs.'));

                            this.resetPagination();

                            this.loadJobs();
                        })
                        .catch(error => this.showRequestError(error))
                        .finally(() => {
                            this.clearingStale = false;
                        });
                });
            },


            /**
             * Send the given request for the given job and run the callback when it succeeds or fails.
             */
            runJobAction(job, request, succeeded, failed = null) {
                this.busyJobs.push(job.id);

                request()
                    .then(() => succeeded())
                    .catch(error => {
                        this.showRequestError(error);

                        if (failed) {
                            failed(error);
                        }
                    })
                    .finally(() => {
                        this.busyJobs = this.busyJobs.filter(id => id !== job.id);
                    });
            },


            /**
             * Remove the given job from the list.
             */
            removeJob(job) {
                this.jobs = this.jobs.filter(entry => entry.id !== job.id);

                if (this.total) {
                    this.total -= 1;
                }
            },


            /**
             * Delete all of the pending and delayed jobs of the queue.
             */
            emptyQueue() {
                this.confirmAction('Are you sure you want to delete all pending and delayed jobs on the "' + this.queue + '" queue?', () => {
                    this.emptying = true;

                    this.$http.delete(Horizon.basePath + '/api/queues/' + encodeURIComponent(this.queueConnection) + '/' + encodeURIComponent(this.queue))
                        .then(response => {
                            this.showAlert('success', 'Deleted ' + response.data.deleted + ' jobs from the "' + this.queue + '" queue.');

                            this.resetPagination();

                            this.loadJobs();
                        })
                        .catch(error => this.showRequestError(error))
                        .finally(() => {
                            this.emptying = false;
                        });
                });
            },


            /**
             * Open the dialog for moving the jobs of the queue onto another queue.
             */
            openMoveJobs() {
                this.$refs.moveJobs.open(this.nameSearchPhrase);
            },


            /**
             * Show the outcome of a move and reload the jobs.
             */
            jobsMoved(result) {
                this.showAlert('success', 'Moved ' + result.moved + (result.moved === 1 ? ' job' : ' jobs') + ' to the "' + result.to_queue + '" queue.'
                    + (result.skipped ? ' ' + result.skipped + ' were skipped, as they were no longer waiting.' : ''));

                this.resetPagination();

                this.loadJobs();
            },


            /**
             * Update the page title.
             */
            updatePageTitle() {
                document.title = 'Horizon - ' + this.label + ' Jobs' + (this.queue ? ' (' + this.queue + ')' : '');
            }
        }
    }
</script>

<template>
    <div>
        <poll @poll="refreshJobsPeriodically" />

        <div class="card overflow-hidden">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0" v-if="queue">Queue: {{ queue }}</h2>
                <h2 class="h6 m-0" v-else-if="type == 'silenced'">Silenced Jobs</h2>
                <h2 class="h6 m-0" v-else>Jobs</h2>

                <div class="d-flex align-items-center">
                    <button v-if="hasStaleJobs" class="btn btn-warning btn-sm text-nowrap" :class="queue ? 'me-2' : 'me-3'" :disabled="clearingStale" @click="clearStaleJobs">
                        Clear stale
                    </button>

                    <button v-if="queue" class="btn btn-secondary btn-sm me-2 text-nowrap" @click="openMoveJobs">
                        Move Jobs
                    </button>

                    <button v-if="queue" class="btn btn-danger btn-sm me-3 text-nowrap" :disabled="emptying" @click="emptyQueue">
                        Empty Queue
                    </button>

                    <div class="form-control-with-icon" style="min-width: 16rem;">
                        <div class="icon-wrapper">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" class="icon">
                                <path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 100 11 5.5 5.5 0 000-11zM2 9a7 7 0 1112.452 4.391l3.328 3.329a.75.75 0 11-1.06 1.06l-3.329-3.328A7 7 0 012 9z" clip-rule="evenodd" />
                            </svg>
                        </div>

                        <input type="text" class="form-control w-100" v-model="nameSearchPhrase" placeholder="SendInvoice checkout_id: 3" title="Search by class name, argument name or value, or key: value">
                    </div>
                </div>
            </div>

            <ul class="nav nav-pills card-bg-secondary">
                <li class="nav-item" v-for="tab in tabs" :key="tab.type">
                    <router-link class="nav-link text-decoration-none" active-class="active" :to="tabRoute(tab.type)">
                        {{ tab.label }}
                    </router-link>
                </li>
            </ul>

            <div v-if="!ready"
                 class="d-flex align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" class="icon spin me-2 fill-text-color">
                    <path
                        d="M12 10a2 2 0 0 1-3.41 1.41A2 2 0 0 1 10 8V0a9.97 9.97 0 0 1 10 10h-8zm7.9 1.41A10 10 0 1 1 8.59.1v2.03a8 8 0 1 0 9.29 9.29h2.02zm-4.07 0a6 6 0 1 1-7.25-7.25v2.1a3.99 3.99 0 0 0-1.4 6.57 4 4 0 0 0 6.56-1.42h2.1z"></path>
                </svg>

                <span>Loading...</span>
            </div>

            <div v-if="ready && jobs.length == 0"
                 class="d-flex flex-column align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <span v-if="nameSearchPhrase">There aren't any jobs matching your search.</span>
                <span v-else-if="type == 'reserved'">There aren't any jobs in progress.</span>
                <span v-else-if="type == 'pending'">There aren't any pending jobs.</span>
                <span v-else-if="type == 'scheduled'">There aren't any scheduled jobs.</span>
                <span v-else-if="type == 'retries'">There aren't any jobs waiting to be retried.</span>
                <span v-else-if="type == 'completed'">There aren't any completed jobs.</span>
                <span v-else-if="type == 'silenced'">There aren't any silenced jobs.</span>
                <span v-else-if="type == 'failed'">There aren't any failed jobs.</span>
                <span v-else>There aren't any jobs.</span>
            </div>

            <div class="table-responsive" v-if="ready && jobs.length > 0">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Job</th>
                            <th v-if="type=='reserved'">Started</th>
                            <th v-if="type=='reserved'" class="text-end">Running</th>
                            <th v-if="type=='pending'" class="text-end">Queued</th>
                            <th v-if="type=='scheduled' || type=='retries'">Queued</th>
                            <th v-if="type=='scheduled' || type=='retries'" class="text-end">Available</th>
                            <th v-if="type=='completed' || type=='silenced'">Queued</th>
                            <th v-if="type=='completed' || type=='silenced'">Completed</th>
                            <th v-if="type=='completed' || type=='silenced'" class="text-end">Runtime</th>
                            <th v-if="type=='failed'" class="text-end">Failed</th>
                            <th v-if="hasActions"></th>
                        </tr>
                    </thead>

                    <tbody>
                        <tr v-if="hasNewEntries && !this.$root.autoLoadsNewEntries" key="newEntries" class="dontanimate">
                            <td colspan="100" class="text-center card-bg-secondary py-1">
                                <small><a href="#" v-on:click.prevent="loadNewEntries" v-if="!loadingNewEntries">Load New Entries</a></small>

                                <small v-if="loadingNewEntries">Loading...</small>
                            </td>
                        </tr>

                        <component v-for="job in jobs" :key="job.id" :job="job" :now="now" is="job-row"
                                   :busy="busyJobs.includes(job.id)"
                                   :stopping="stoppingJobs.includes(job.id)"
                                   @delete="deleteJob"
                                   @perform="performJob"
                                   @reschedule="rescheduleJob"
                                   @stop="stopJob">
                        </component>
                    </tbody>
                </table>
            </div>

            <div v-if="ready && jobs.length" class="p-3 d-flex justify-content-between border-top">
                <button @click="previous" class="btn btn-secondary btn-sm" :disabled="page==1">Previous</button>
                <button @click="next" class="btn btn-secondary btn-sm" :disabled="!hasNextPage">Next</button>
            </div>
        </div>

        <move-jobs v-if="queue" ref="moveJobs" :queue="queue" :connection="queueConnection" @moved="jobsMoved"></move-jobs>

        <reschedule-job ref="rescheduleJob" @rescheduled="jobRescheduled"></reschedule-job>
    </div>
</template>
