<script type="text/ecmascript-6">
    import moment from 'moment';

    export default {
        /**
         * The component's data.
         */
        data() {
            return {
                ready: false,
                tasks: [],
                lastTick: null,
                stalled: false,
                busy: {},
            };
        },


        /**
         * Prepare the component.
         */
        mounted() {
            document.title = "Horizon - Schedule";
        },


        computed: {
            /**
             * The counts shown in the header.
             */
            counts() {
                return {
                    tasks: this.tasks.length,
                    failed: this.tasks.filter(task => task.last_run?.status === 'failed').length,
                    missed: this.tasks.filter(task => task.marks[task.marks.length - 1]?.status === 'missed').length,
                    paused: this.tasks.filter(task => task.paused).length,
                };
            },
        },


        methods: {
            /**
             * Load the schedule.
             */
            loadSchedule() {
                this.$http.get(Horizon.basePath + '/api/schedule')
                    .then(response => {
                        this.tasks = response.data.tasks;
                        this.lastTick = response.data.last_tick;
                        this.stalled = response.data.stalled;

                        this.ready = true;
                    });
            },


            /**
             * The last 30 marks of a task, newest last, with the runs requested from here among them.
             */
            recentMarks(task) {
                const marks = task.marks.map(mark => ({ ...mark, at: mark.minute, requested: false }));
                const runs = task.runs.map(run => ({ ...run, at: run.started_at || run.queued_at, requested: true }));

                return [...marks, ...runs].sort((a, b) => a.at - b.at).slice(-30);
            },


            /**
             * The exception of the most recent failed run of a task.
             */
            lastException(task) {
                const failed = this.recentMarks(task).filter(mark => mark.exception);

                return failed.length ? failed[failed.length - 1].exception : null;
            },


            /**
             * The flags of a task worth showing.
             */
            flags(task) {
                return [
                    task.flags.without_overlapping ? 'no overlap' : null,
                    task.flags.on_one_server ? 'one server' : null,
                    task.flags.run_in_background ? 'background' : null,
                    task.flags.even_in_maintenance_mode ? 'maintenance' : null,
                    task.flags.environments.length ? task.flags.environments.join(', ') : null,
                ].filter(flag => flag);
            },


            /**
             * The CSS classes of a mark.
             */
            markClass(mark) {
                return [{
                    ran: 'bg-success',
                    failed: 'bg-danger',
                    running: 'bg-info',
                    queued: 'bg-info opacity-50',
                    no_end: 'bg-danger opacity-50',
                    missed: 'bg-warning',
                    skipped: 'bg-secondary opacity-50',
                    paused: 'bg-secondary',
                }[mark.status] || 'bg-secondary', mark.requested ? 'rounded-circle' : 'rounded-1'];
            },


            /**
             * The CSS class of the badge of a status.
             */
            statusClass(status) {
                return {
                    ran: 'badge-success',
                    failed: 'badge-danger',
                    no_end: 'badge-danger',
                    running: 'badge-info',
                    queued: 'badge-info',
                    missed: 'badge-warning',
                }[status] || 'badge-secondary';
            },


            /**
             * The details of a mark, shown when hovering it.
             */
            markTitle(mark) {
                return [
                    `${this.statusLabel(mark.status)}${mark.requested ? ' (run now)' : ''} - ${this.readableTimestamp(mark.at)}`,
                    mark.count > 1 ? `${mark.count} runs` : null,
                    mark.duration !== undefined ? `Duration: ${this.duration(mark.duration)}` : null,
                    mark.exit_code !== undefined ? `Exit code: ${mark.exit_code}` : null,
                    mark.reason ? `Reason: ${mark.reason.replace(/_/g, ' ')}` : null,
                    mark.by ? `Requested by ${mark.by}` : null,
                    mark.host ? `Host: ${mark.host}` : null,
                    mark.exception || null,
                ].filter(line => line).join('\n');
            },


            /**
             * The label of a status.
             */
            statusLabel(status) {
                return status === 'no_end' ? 'No end' : this.upperFirst(status);
            },


            /**
             * Format a duration in seconds.
             */
            duration(seconds) {
                if (seconds === null || seconds === undefined) return '-';

                return seconds < 1 ? `${Math.round(seconds * 1000)} ms` : seconds < 60 ? `${seconds.toFixed(2)} s` : moment.duration(seconds, 'seconds').humanize();
            },


            /**
             * Format the time since or until the given timestamp.
             */
            relative(timestamp) {
                return moment.unix(timestamp).fromNow();
            },


            /**
             * Pause or resume a task after confirming.
             */
            togglePause(task) {
                const verb = task.paused ? 'Resume' : 'Pause';

                this.confirm(`${verb} "${task.name}" on every scheduler?`, () => {
                    this.busy[task.id] = true;

                    this.$http({ method: task.paused ? 'delete' : 'post', url: Horizon.basePath + '/api/schedule/' + task.id + '/pause' })
                        .then(() => this.loadSchedule())
                        .catch(error => this.fail(error))
                        .finally(() => this.busy[task.id] = false);
                });
            },


            /**
             * Queue a run of a task after confirming.
             */
            runNow(task) {
                this.confirm(`Run "${task.name}" now? A queue worker starts it in the background.`, () => {
                    this.busy[task.id] = true;

                    this.$http.post(Horizon.basePath + '/api/schedule/' + task.id + '/run')
                        .then(() => this.loadSchedule())
                        .catch(error => this.fail(error))
                        .finally(() => this.busy[task.id] = false);
                });
            },


            /**
             * Ask for confirmation before calling the given callback.
             */
            confirm(message, callback) {
                this.$root.alert.type = 'confirmation';
                this.$root.alert.message = message;
                this.$root.alert.confirmationProceed = callback;
            },


            /**
             * Show the error of a failed request.
             */
            fail(error) {
                this.$root.alert.type = 'error';
                this.$root.alert.autoClose = 0;
                this.$root.alert.message = error.response?.data?.message || 'Something went wrong.';
            },
        }
    }
</script>

<template>
    <div>
        <poll @poll="loadSchedule" :interval="5" />

        <div v-if="ready && stalled" class="alert alert-warning">
            <span v-if="lastTick">No scheduler has started a tick since {{ relative(lastTick.at) }} ({{ lastTick.host }}).</span>
            <span v-else>No scheduler has reported yet.</span>
            Check that <code>schedule:run</code> runs every minute, or that <code>schedule:work</code> is running.
        </div>

        <div class="card overflow-hidden">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Schedule</h2>
            </div>

            <div class="card-bg-secondary row g-0 stats" v-if="ready">
                <div class="col-6 col-md-4 col-lg p-4">
                    <small class="text-muted fw-bold">Last Tick</small>

                    <p class="h4 mt-2 mb-0" :title="lastTick ? readableTimestamp(lastTick.at) : ''">{{ lastTick ? relative(lastTick.at) : '-' }}</p>

                    <small v-if="lastTick">{{ lastTick.host }}</small>
                </div>

                <div class="col-6 col-md-4 col-lg p-4">
                    <small class="text-muted fw-bold">Tasks</small>

                    <p class="h4 mt-2 mb-0">{{ counts.tasks }}</p>
                </div>

                <div class="col-6 col-md-4 col-lg p-4">
                    <small class="text-muted fw-bold">Failed Last Run</small>

                    <p class="h4 mt-2 mb-0" :class="{ 'text-danger': counts.failed }">{{ counts.failed }}</p>
                </div>

                <div class="col-6 col-md-4 col-lg p-4">
                    <small class="text-muted fw-bold">Missed</small>

                    <p class="h4 mt-2 mb-0" :class="{ 'text-warning': counts.missed }">{{ counts.missed }}</p>
                </div>

                <div class="col-6 col-md-4 col-lg p-4">
                    <small class="text-muted fw-bold">Paused</small>

                    <p class="h4 mt-2 mb-0">{{ counts.paused }}</p>
                </div>
            </div>

            <div v-if="!ready" class="d-flex align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" class="icon spin me-2 fill-text-color">
                    <path d="M12 10a2 2 0 0 1-3.41 1.41A2 2 0 0 1 10 8V0a9.97 9.97 0 0 1 10 10h-8zm7.9 1.41A10 10 0 1 1 8.59.1v2.03a8 8 0 1 0 9.29 9.29h2.02zm-4.07 0a6 6 0 1 1-7.25-7.25v2.1a3.99 3.99 0 0 0-1.4 6.57 4 4 0 0 0 6.56-1.42h2.1z"></path>
                </svg>

                <span>Loading...</span>
            </div>

            <div v-if="ready && !tasks.length" class="d-flex flex-column align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <span>No scheduler has reported any task yet.</span>
            </div>

            <div class="table-responsive" v-if="ready && tasks.length">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th>Task</th>
                        <th>Schedule</th>
                        <th>Next Due</th>
                        <th>Last Run</th>
                        <th>Recent Runs</th>
                        <th></th>
                    </tr>
                    </thead>

                    <tbody>
                    <tr v-for="task in tasks" :key="task.id">
                        <td class="schedule-task wrap-cell">
                            <span class="badge badge-secondary badge-sm me-1">{{ task.type }}</span>
                            <span :title="task.command || task.name">{{ task.name }}</span>

                            <div class="mt-1" v-if="flags(task).length">
                                <span class="badge badge-info badge-sm me-1" v-for="flag in flags(task)" :key="flag">{{ flag }}</span>
                            </div>

                            <small class="d-block text-danger text-truncate mt-1" v-if="lastException(task)" :title="lastException(task)">
                                {{ lastException(task) }}
                            </small>
                        </td>

                        <td class="table-fit">
                            <code>{{ task.expression }}</code>
                            <small class="d-block text-muted">{{ task.timezone }}</small>
                            <small class="d-block text-muted" v-if="task.repeat_seconds">every {{ task.repeat_seconds }}s</small>
                        </td>

                        <td class="table-fit">
                            <span v-if="task.paused" class="badge badge-secondary">Paused</span>
                            <span v-else-if="task.next_due" :title="readableTimestamp(task.next_due)">{{ relative(task.next_due) }}</span>
                            <span v-else>-</span>
                        </td>

                        <td class="table-fit">
                            <template v-if="task.last_run">
                                <span class="badge" :class="statusClass(task.last_run.status)">{{ statusLabel(task.last_run.status) }}</span>
                                <small class="d-block text-muted" :title="readableTimestamp(task.last_run.at)">
                                    {{ relative(task.last_run.at) }}<span v-if="task.last_run.duration !== undefined">, {{ duration(task.last_run.duration) }}</span>
                                </small>
                                <small class="d-block text-muted" v-if="task.last_run.by">by {{ task.last_run.by }}</small>
                            </template>
                            <span v-else>-</span>
                        </td>

                        <td class="table-fit">
                            <div class="d-flex align-items-center schedule-marks">
                                <span v-for="mark in recentMarks(task)" :key="(mark.requested ? 'run-' + mark.run : 'slot-') + mark.at"
                                      class="schedule-mark" :class="markClass(mark)" :title="markTitle(mark)"></span>
                            </div>
                        </td>

                        <td class="table-fit text-end">
                            <button class="btn btn-sm btn-outline-secondary me-2" :disabled="busy[task.id]" @click="togglePause(task)">
                                {{ task.paused ? 'Resume' : 'Pause' }}
                            </button>

                            <button class="btn btn-sm btn-outline-primary" :disabled="busy[task.id]" @click="runNow(task)">
                                Run Now
                            </button>
                        </td>
                    </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>

<style>
    .schedule-task {
        max-width: 18rem;
    }

    .schedule-marks {
        gap: 2px;
    }

    .schedule-mark {
        display: inline-block;
        width: 8px;
        height: 16px;
    }

    .schedule-mark.rounded-circle {
        height: 8px;
    }
</style>
