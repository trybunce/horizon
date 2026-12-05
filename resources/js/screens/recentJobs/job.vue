<template>
    <div>
        <div class="card overflow-hidden">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0" v-if="!ready">Job Preview</h2>
                <h2 class="h6 m-0" v-if="ready">{{job.name}}</h2>

                <div class="d-flex align-items-center">
                    <span v-if="ready && stopping" class="text-muted me-3">Stopping...</span>

                    <button v-if="ready && canStop" class="btn btn-danger btn-sm me-3" :disabled="busy" @click="stopJob">
                        Stop
                    </button>

                    <button v-if="ready && canPerform" class="btn btn-secondary btn-sm me-2" :disabled="busy" @click="performJob">
                        Perform Now
                    </button>

                    <button v-if="ready && canPerform" class="btn btn-secondary btn-sm me-2" :disabled="busy" @click="$refs.rescheduleJob.open(job)">
                        Reschedule
                    </button>

                    <button v-if="ready && canDelete" class="btn btn-danger btn-sm me-3" :disabled="busy" @click="deleteJob">
                        Delete
                    </button>

                    <a data-bs-toggle="collapse" href="#collapseDetails" role="button">
                        Collapse
                    </a>
                </div>
            </div>

            <div v-if="!ready" class="d-flex align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" class="icon spin me-2 fill-text-color">
                    <path d="M12 10a2 2 0 0 1-3.41 1.41A2 2 0 0 1 10 8V0a9.97 9.97 0 0 1 10 10h-8zm7.9 1.41A10 10 0 1 1 8.59.1v2.03a8 8 0 1 0 9.29 9.29h2.02zm-4.07 0a6 6 0 1 1-7.25-7.25v2.1a3.99 3.99 0 0 0-1.4 6.57 4 4 0 0 0 6.56-1.42h2.1z"></path>
                </svg>

                <span>Loading...</span>
            </div>

            <div class="card-body card-bg-secondary collapse show" id="collapseDetails" v-if="ready">
                <div class="row mb-2">
                    <div class="col-md-2 text-muted">ID</div>
                    <div class="col">{{job.id}}</div>
                </div>

                <div class="row mb-2">
                    <div class="col-md-2 text-muted">Connection</div>
                    <div class="col">{{job.connection}}</div>
                </div>

                <div class="row mb-2">
                    <div class="col-md-2 text-muted">Queue</div>
                    <div class="col">{{job.queue}}</div>
                </div>

                <div class="row mb-2">
                    <div class="col-md-2 text-muted">Pushed</div>
                    <div class="col">{{ readableTimestamp(job.payload.pushedAt) }}</div>
                </div>

                <div class="row mb-2" v-if="prettyPrintJob(job.payload.data).batchId">
                    <div class="col-md-2 text-muted">Batch</div>
                    <div class="col">
                        <router-link :to="{ name: 'batches-preview', params: { batchId: prettyPrintJob(job.payload.data).batchId }}">
                            {{ prettyPrintJob(job.payload.data).batchId }}
                        </router-link>
                    </div>
                </div>

                <div class="row mb-2" v-if="delayed">
                    <div class="col-md-2 text-muted">Delayed Until</div>
                    <div class="col">{{delayed}}</div>
                </div>

                <div class="row mb-2" v-if="canPerform">
                    <div class="col-md-2 text-muted">Runs At</div>
                    <div class="col">{{ readableTimestamp(job.available_at) }}</div>
                </div>

                <div class="row">
                    <div class="col-md-2 text-muted">Completed</div>
                    <div class="col" v-if="job.completed_at">{{readableTimestamp(job.completed_at)}}</div>
                    <div class="col" v-else>-</div>
                </div>
            </div>
        </div>

        <div class="card overflow-hidden mt-4" v-if="ready && job.arguments && Object.keys(job.arguments).length">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Arguments</h2>

                <a data-bs-toggle="collapse" href="#collapseArguments" role="button">
                    Collapse
                </a>
            </div>

            <div class="card-body code-bg text-white collapse show" id="collapseArguments">
                <vue-json-pretty :data="job.arguments"></vue-json-pretty>
            </div>
        </div>

        <previous-attempts v-if="ready" :attempts="job.previous_attempts"></previous-attempts>

        <div class="card overflow-hidden mt-4" v-if="ready">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Data</h2>

                <a data-bs-toggle="collapse" href="#collapseData" role="button">
                    Collapse
                </a>
            </div>

            <div class="card-body code-bg text-white collapse show" id="collapseData">
                <vue-json-pretty :data="prettyPrintJob(job.payload.data)"></vue-json-pretty>
            </div>
        </div>

        <reschedule-job ref="rescheduleJob" @rescheduled="jobRescheduled"></reschedule-job>

        <div class="card overflow-hidden mt-4" v-if="ready && job.payload.tags.length">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Tags</h2>

                <a data-bs-toggle="collapse" href="#collapseTags" role="button">
                    Collapse
                </a>
            </div>

            <div class="card-body code-bg text-white collapse show" id="collapseTags">
                <vue-json-pretty :data="job.payload.tags"></vue-json-pretty>
            </div>
        </div>
    </div>
</template>

<script type="text/ecmascript-6">
    import phpunserialize from 'phpunserialize';
    import moment from 'moment-timezone';
    import StackTrace from './../../components/Stacktrace.vue';
    import PreviousAttempts from './../../components/PreviousAttempts.vue';
    import RescheduleJob from './reschedule-job.vue';

    export default {
        components: {
            'stack-trace': StackTrace,
            'previous-attempts': PreviousAttempts,
            'reschedule-job': RescheduleJob,
        },

        data() {
            return {
                ready: false,
                job: {},
                busy: false,
                performed: false,
                stopping: false,
            };
        },

        computed: {
            /**
             * Determine if the job can be stopped.
             */
            canStop() {
                return this.job.status == 'reserved' && !this.stopping;
            },

            /**
             * Determine if the job can be deleted.
             */
            canDelete() {
                return this.job.status == 'pending';
            },

            /**
             * Determine if the job can be moved onto its queue right away.
             */
            canPerform() {
                return this.job.status == 'pending' && !this.performed
                    && parseInt(this.job.available_at) > Date.now() / 1000;
            },

            unserialized() {
                return phpunserialize(this.job.payload.data.command);
            },

            delayed() {
                let unserialized;

                try {
                    unserialized = phpunserialize(this.job.payload.data.command);
                }catch(err){
                    //
                }

                if (!unserialized || !unserialized.delay) {
                    return null;
                }

                if (unserialized.delay.date) {
                    return moment.tz(unserialized.delay.date, unserialized.delay.timezone)
                        .local()
                        .format('YYYY-MM-DD HH:mm:ss');
                }

                if (typeof unserialized.delay === 'object') {
                    // A DateInterval / CarbonInterval instance serializes with
                    // y/m/d/h/i/s keys, which don't line up with moment's own
                    // shorthand unit keys (e.g. its "m" means minutes, not
                    // months), so they must be mapped explicitly.
                    return this.formatDate(this.job.payload.pushedAt).add({
                        years: unserialized.delay.y,
                        months: unserialized.delay.m,
                        days: unserialized.delay.d,
                        hours: unserialized.delay.h,
                        minutes: unserialized.delay.i,
                        seconds: unserialized.delay.s,
                    })
                        .local()
                        .format('YYYY-MM-DD HH:mm:ss');
                }

                return this.formatDate(this.job.payload.pushedAt).add(unserialized.delay, 'seconds')
                    .local()
                    .format('YYYY-MM-DD HH:mm:ss');
            },
        },

        mounted() {
            this.loadJob(this.$route.params.jobId);

            document.title = "Horizon - Job Detail";
        },

        methods: {
            /**
             * Load a job by the given ID.
             */
            loadJob(id) {
                this.ready = false;

                this.$http.get(Horizon.basePath + '/api/jobs/' + id)
                    .then(response => {
                        this.job = response.data;

                        this.ready = true;
                    });
            },

            /**
             * Delete the job.
             */
            deleteJob() {
                this.confirmAction('Are you sure you want to delete this job?', () => {
                    this.busy = true;

                    this.$http.delete(Horizon.basePath + '/api/jobs/' + encodeURIComponent(this.job.id))
                        .then(() => this.$router.push({ name: 'jobs', params: { type: this.$route.params.type } }))
                        .catch(error => this.showRequestError(error))
                        .finally(() => this.busy = false);
                });
            },

            /**
             * Move the delayed job onto its queue right away.
             */
            performJob() {
                this.busy = true;

                this.$http.post(Horizon.basePath + '/api/jobs/perform/' + encodeURIComponent(this.job.id))
                    .then(() => {
                        this.performed = true;

                        this.loadJob(this.job.id);
                    })
                    .catch(error => this.showRequestError(error))
                    .finally(() => this.busy = false);
            },

            /**
             * Reload the rescheduled job, which is no longer delayed when it was rescheduled to run now.
             */
            jobRescheduled(job, result) {
                this.performed = result.performed;

                this.loadJob(this.job.id);
            },

            /**
             * Stop the running job.
             */
            stopJob() {
                this.confirmAction('Are you sure you want to stop this job? Its worker will be killed and the job will be marked as failed.', () => {
                    this.busy = true;

                    this.$http.post(Horizon.basePath + '/api/jobs/stop/' + encodeURIComponent(this.job.id))
                        .then(() => this.stopping = true)
                        .catch(error => this.showRequestError(error))
                        .finally(() => this.busy = false);
                });
            },

            /**
             * Pretty print serialized job.
             */
            prettyPrintJob(data) {
                try {
                    return data.command && !data.command.includes('CallQueuedClosure')
                        ? phpunserialize(data.command) : data;
                } catch (err) {
                    return data;
                }
            }
        }
    }
</script>
