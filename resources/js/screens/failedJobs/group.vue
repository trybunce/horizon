<script type="text/ecmascript-6">
    import GroupActions from './groupActions.js';
    import Sparkline from '@/components/Sparkline.vue';
    import StackTrace from '@/components/Stacktrace.vue';

    export default {
        mixins: [GroupActions],


        components: {
            'sparkline': Sparkline,
            'stack-trace': StackTrace,
        },


        /**
         * The component's data.
         */
        data() {
            return {
                ready: false,
                missing: false,
                group: null,
                sample: null,
                jobs: [],
                totalJobs: 0,
                sparkline: { labels: [], counts: [] },
                cursors: [0],
                page: 1,
                nextCursor: null,
            };
        },


        computed: {
            /**
             * The URL of the CSV export of the group's failed jobs.
             */
            exportUrl() {
                return Horizon.basePath + '/api/jobs/failed/export?format=csv&limit=50000&group=' + this.$route.params.fingerprint;
            },
        },


        /**
         * Prepare the component.
         */
        mounted() {
            document.title = "Horizon - Failure Group";

            this.loadGroup();
        },


        methods: {
            /**
             * Load the group with the jobs of the current page.
             */
            loadGroup(refreshing = false) {
                if (!refreshing) {
                    this.ready = false;
                }

                this.$http.get(Horizon.basePath + '/api/failure-groups/' + this.$route.params.fingerprint + '?cursor=' + this.cursors[this.page - 1])
                    .then(response => {
                        this.group = response.data.group;
                        this.sample = response.data.sample;
                        this.jobs = response.data.jobs;
                        this.totalJobs = response.data.total_jobs;
                        this.nextCursor = response.data.next_cursor;
                        this.sparkline = response.data.sparkline;
                        this.ready = true;
                    })
                    .catch(error => {
                        this.missing = [404, 422].includes(error.response?.status);
                        this.ready = true;

                        if (!this.missing) {
                            this.showRequestError(error);
                        }
                    });
            },


            /**
             * Load the previous page of jobs.
             */
            previous() {
                this.page -= 1;

                this.loadGroup(true);
            },


            /**
             * Load the next page of jobs.
             */
            next() {
                this.cursors[this.page] = this.nextCursor;

                this.page += 1;

                this.loadGroup(true);
            },


            /**
             * Get the badge class of the group's state.
             */
            stateBadge() {
                if (this.group.state === 'resolved') return 'badge-success';

                return this.group.regressed ? 'badge-danger' : 'badge-warning';
            },


            /**
             * Get the label of the group's state.
             */
            stateLabel() {
                return this.group.state === 'open' && this.group.regressed ? 'Regressed' : this.upperFirst(this.group.state);
            },
        }
    }
</script>

<template>
    <div>
        <poll @poll="loadGroup(true)" :immediate="false" />

        <div class="card overflow-hidden">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0" v-if="!group">Failure Group</h2>
                <h2 class="h6 m-0 text-break" v-if="group" :title="group.job">{{ jobBaseName(group.job) }}: {{ jobBaseName(group.exception) }}</h2>

                <div class="d-flex align-items-center text-nowrap" v-if="ready && group">
                    <a class="btn btn-outline-secondary btn-sm me-2" :href="exportUrl" download title="Download the failed jobs of the group with their masked arguments, without payloads">Export CSV</a>

                    <button class="btn btn-secondary btn-sm me-2" :disabled="isBusy(group)" @click="retryGroup(group)">Retry Group</button>

                    <button v-if="group.state === 'open'" class="btn btn-secondary btn-sm me-2" :disabled="isBusy(group)" @click="resolveGroup(group, data => group = data.group)">Resolve</button>
                    <button v-else class="btn btn-secondary btn-sm me-2" :disabled="isBusy(group)" @click="reopenGroup(group, data => group = data.group)">Reopen</button>

                    <button class="btn btn-danger btn-sm" :disabled="isBusy(group)" @click="forgetGroup(group, () => $router.push({ name: 'failed-groups' }))">Forget Group</button>
                </div>
            </div>

            <div v-if="!ready" class="d-flex align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" class="icon spin me-2 fill-text-color">
                    <path d="M12 10a2 2 0 0 1-3.41 1.41A2 2 0 0 1 10 8V0a9.97 9.97 0 0 1 10 10h-8zm7.9 1.41A10 10 0 1 1 8.59.1v2.03a8 8 0 1 0 9.29 9.29h2.02zm-4.07 0a6 6 0 1 1-7.25-7.25v2.1a3.99 3.99 0 0 0-1.4 6.57 4 4 0 0 0 6.56-1.42h2.1z"></path>
                </svg>

                <span>Loading...</span>
            </div>

            <div v-if="ready && !group" class="d-flex flex-column align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <span v-if="missing">This failure group could not be found. It may have been forgotten or trimmed.</span>
                <router-link :to="{ name: 'failed-groups' }" class="mt-2">Back to the failure groups</router-link>
            </div>

            <div class="card-body card-bg-secondary" v-if="ready && group">
                <div class="row mb-2">
                    <div class="col-md-2 text-muted">Fingerprint</div>
                    <div class="col text-break"><code>{{ group.fingerprint }}</code></div>
                </div>
                <div class="row mb-2">
                    <div class="col-md-2 text-muted">Job</div>
                    <div class="col text-break">{{ group.job }}</div>
                </div>
                <div class="row mb-2">
                    <div class="col-md-2 text-muted">Exception</div>
                    <div class="col text-break">{{ group.exception }}</div>
                </div>
                <div class="row mb-2">
                    <div class="col-md-2 text-muted">Message</div>
                    <div class="col text-break">{{ group.message }}</div>
                </div>
                <div class="row mb-2" v-if="group.frame">
                    <div class="col-md-2 text-muted">Thrown From</div>
                    <div class="col text-break"><code>{{ group.frame }}</code></div>
                </div>
                <div class="row mb-2">
                    <div class="col-md-2 text-muted">Queues</div>
                    <div class="col">{{ group.queues.join(', ') }}</div>
                </div>
                <div class="row mb-2">
                    <div class="col-md-2 text-muted">Failures</div>
                    <div class="col">{{ group.count }} <span class="text-muted">({{ totalJobs }} failed jobs kept)</span></div>
                </div>
                <div class="row mb-2">
                    <div class="col-md-2 text-muted">First Seen</div>
                    <div class="col">{{ readableTimestamp(group.first_seen) }}</div>
                </div>
                <div class="row mb-2">
                    <div class="col-md-2 text-muted">Last Seen</div>
                    <div class="col">{{ readableTimestamp(group.last_seen) }}</div>
                </div>
                <div class="row mb-2">
                    <div class="col-md-2 text-muted">State</div>
                    <div class="col">
                        <span class="badge badge-sm" :class="stateBadge()">{{ stateLabel() }}</span>
                        <small class="text-muted ms-1" v-if="group.state === 'resolved' && group.resolved_at">since {{ readableTimestamp(group.resolved_at) }}</small>
                        <small class="text-muted ms-1" v-if="group.regressed && group.regressed_at">since {{ readableTimestamp(group.regressed_at) }}</small>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-2 text-muted">Last 24 Hours</div>
                    <div class="col"><sparkline :counts="sparkline.counts" :width="432" :height="40" /></div>
                </div>
            </div>
        </div>

        <div class="card overflow-hidden mt-4" v-if="ready && sample">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Latest Exception</h2>

                <router-link :to="{ name: 'failed-jobs-preview', params: { jobId: sample.id } }">View Job</router-link>
            </div>

            <div>
                <stack-trace :trace="sample.exception.split('\n')"></stack-trace>
            </div>
        </div>

        <div class="card overflow-hidden mt-4" v-if="ready && sample && sample.arguments && Object.keys(sample.arguments).length">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Latest Arguments</h2>
            </div>

            <div class="card-body code-bg text-white">
                <vue-json-pretty :data="sample.arguments"></vue-json-pretty>
            </div>
        </div>

        <div class="card overflow-hidden mt-4" v-if="ready && group">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Failed Jobs</h2>
            </div>

            <div v-if="jobs.length == 0" class="d-flex flex-column align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <span>The failed jobs of this group are no longer kept.</span>
            </div>

            <div class="table-responsive" v-if="jobs.length > 0">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th>ID</th>
                        <th>Queue</th>
                        <th>Retries</th>
                        <th class="text-end">Failed</th>
                    </tr>
                    </thead>

                    <tbody>
                    <tr v-for="job in jobs" :key="job.id">
                        <td>
                            <router-link :to="{ name: 'failed-jobs-preview', params: { jobId: job.id } }">{{ job.id }}</router-link>
                        </td>
                        <td class="table-fit text-muted">{{ job.queue }}</td>
                        <td class="table-fit text-muted">{{ job.retries }}</td>
                        <td class="table-fit text-muted text-end">{{ job.failed_at ? readableTimestamp(job.failed_at) : '-' }}</td>
                    </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="page > 1 || nextCursor !== null" class="p-3 d-flex justify-content-between border-top">
                <button @click="previous" class="btn btn-secondary btn-sm" :disabled="page == 1">Previous</button>
                <button @click="next" class="btn btn-secondary btn-sm" :disabled="nextCursor === null">Next</button>
            </div>
        </div>
    </div>
</template>
