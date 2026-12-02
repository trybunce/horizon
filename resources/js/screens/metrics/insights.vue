<script type="text/ecmascript-6">
    import LineChart from '../../components/LineChart.vue';

    const OTHER_COLOR = '#9ca3af';

    export default {
        components: {
            LineChart
        },


        /**
         * The component's data.
         */
        data() {
            return {
                ready: false,
                restartsBy: 'reason',
                restarts: { labels: [], reasons: {} },
                supervisorRestarts: { labels: [], supervisors: {}, groups: [] },
                resources: { labels: [], memory: [], cpu: [] },
                supervisors: { labels: [], supervisors: [], masters: [], workers: {} },
            };
        },


        /**
         * Load the insights.
         */
        mounted() {
            const get = path => this.$http.get(Horizon.basePath + '/api/' + path).then(response => response.data);

            Promise.all([
                get('restarts'), get('restarts/supervisors'), get('worker-resources'), get('supervisor-insights'),
            ]).then(([restarts, supervisorRestarts, resources, supervisors]) => {
                this.restarts = restarts;
                this.supervisorRestarts = supervisorRestarts;
                this.resources = resources;
                this.supervisors = supervisors;

                this.ready = true;
            });
        },


        computed: {
            /**
             * The label of each trend bucket.
             */
            labels() {
                return this.resources.labels.map(time => this.formatDate(time).format("MMM-D hh:mmA"));
            },


            /**
             * The restarts per reason or per supervisor. Reasons without any restart are left out.
             */
            restartSeries() {
                if (this.restartsBy === 'supervisor') {
                    return this.toSeries(this.supervisorRestarts.supervisors);
                }

                return this.toSeries(this.restarts.reasons)
                    .filter(series => series.data.some(value => value > 0))
                    .map(series => ({ ...series, label: this.reasonLabel(series.label) }));
            },


            /**
             * The fleet's worker memory, as one series.
             */
            memorySeries() {
                return this.hasValues(this.resources.memory) ? [{ label: 'Workers', data: this.resources.memory }] : [];
            },


            /**
             * The fleet's worker CPU usage in cores, as one series.
             */
            cpuSeries() {
                return this.hasValues(this.resources.cpu) ? [{ label: 'Workers', data: this.resources.cpu }] : [];
            },


            /**
             * The peak memory of each supervisor and master, with its host and limit in the label.
             */
            supervisorMemorySeries() {
                const series = (process, kind) => ({
                    label: `${process.name}${kind}` + (process.host || process.limit
                        ? ` (${[process.host, process.limit ? 'limit ' + this.formatBytes(process.limit) : null].filter(Boolean).join(', ')})`
                        : ''),
                    data: process.memory,
                });

                return [
                    ...this.supervisors.supervisors.map(process => series(process, '')),
                    ...this.supervisors.masters.map(process => series(process, ' [master]')),
                ];
            },


            /**
             * The workers per queue, stacked. With more than six queues, the five busiest are kept and the rest are one grey band.
             */
            fleetSeries() {
                const series = this.toSeries(this.supervisors.workers)
                    .map(series => ({ ...series, total: series.data.reduce((total, value) => total + (value || 0), 0) }))
                    .sort((a, b) => b.total - a.total);

                if (series.length <= 6) {
                    return series;
                }

                const others = series.slice(5);

                return [
                    ...series.slice(0, 5),
                    {
                        label: `Other (${others.length} queues)`,
                        color: OTHER_COLOR,
                        data: others[0].data.map((_, index) => others.every(series => series.data[index] === null)
                            ? null
                            : others.reduce((total, series) => total + (series.data[index] || 0), 0)),
                    },
                ];
            },
        },


        methods: {
            /**
             * Turn an object of values per name into chart series.
             */
            toSeries(values) {
                return Object.keys(values || {}).map(name => ({ label: name, data: values[name] }));
            },


            /**
             * Determine if the given values hold anything but gaps.
             */
            hasValues(values) {
                return values.some(value => value !== null);
            },


            /**
             * The readable label of a restart reason.
             */
            reasonLabel(reason) {
                return {
                    memory: 'Memory limit',
                    timed_out: 'Timed out',
                    max_jobs: 'Max jobs',
                    max_time: 'Max time',
                    crashed: 'Crashed',
                }[reason] || reason;
            },


            /**
             * The total restarts of a supervisor and queue.
             */
            totalRestarts(group) {
                return Object.values(group.reasons).reduce((total, count) => total + count, 0);
            },
        },
    }
</script>

<template>
    <div>
        <div class="card overflow-hidden mt-4">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Worker Restarts</h2>

                <div class="btn-group btn-group-sm" role="group">
                    <button type="button" class="btn" :class="restartsBy === 'reason' ? 'btn-primary' : 'btn-outline-primary'" @click="restartsBy = 'reason'">Reason</button>
                    <button type="button" class="btn" :class="restartsBy === 'supervisor' ? 'btn-primary' : 'btn-outline-primary'" @click="restartsBy = 'supervisor'">Supervisor</button>
                </div>
            </div>

            <div class="card-body card-bg-secondary" v-if="ready">
                <p class="text-center m-0 p-5" v-if="!restartSeries.length">
                    No Worker Restarts
                </p>

                <line-chart v-if="restartSeries.length" :key="restartsBy" :labels="labels" :series="restartSeries"/>
            </div>

            <div class="table-responsive" v-if="ready && restartsBy === 'supervisor' && supervisorRestarts.groups.length">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th>Supervisor</th>
                        <th>Queues</th>
                        <th class="text-end table-fit" v-for="reason in Object.keys(supervisorRestarts.groups[0].reasons)" :key="reason">{{ reasonLabel(reason) }}</th>
                        <th class="text-end table-fit" title="The highest memory a worker reported when it stopped">Memory At Exit</th>
                        <th class="text-end table-fit" title="The average number of jobs a worker had processed when it stopped">Jobs At Exit</th>
                    </tr>
                    </thead>

                    <tbody>
                    <tr v-for="group in supervisorRestarts.groups" :key="group.supervisor + group.queue">
                        <td class="wrap-cell">{{ group.supervisor }}</td>
                        <td class="text-muted wrap-cell">{{ group.queue.replace(/,/g, ', ') }}</td>
                        <td class="text-end text-muted table-fit" v-for="(count, reason) in group.reasons" :key="reason">{{ count.toLocaleString() }}</td>
                        <td class="text-end text-muted table-fit">{{ formatBytes(group.memory) }}</td>
                        <td class="text-end text-muted table-fit">{{ group.jobs === null ? '-' : group.jobs.toLocaleString() }}</td>
                    </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="row">
            <div class="col-md-6">
                <div class="card overflow-hidden mt-4">
                    <div class="card-header">
                        <h2 class="h6 m-0">Worker Memory - Average Total</h2>
                    </div>

                    <div class="card-body card-bg-secondary" v-if="ready">
                        <p class="text-center m-0 p-5" v-if="!memorySeries.length">Not Enough Data</p>

                        <line-chart v-if="memorySeries.length" :labels="labels" :series="memorySeries" unit="bytes" :height="200"/>
                    </div>
                </div>
            </div>

            <div class="col-md-6">
                <div class="card overflow-hidden mt-4">
                    <div class="card-header">
                        <h2 class="h6 m-0">Worker CPU - Average Cores In Use</h2>
                    </div>

                    <div class="card-body card-bg-secondary" v-if="ready">
                        <p class="text-center m-0 p-5" v-if="!cpuSeries.length">Not Enough Data</p>

                        <line-chart v-if="cpuSeries.length" :labels="labels" :series="cpuSeries" unit="cores" :height="200"/>
                    </div>
                </div>
            </div>
        </div>

        <div class="card overflow-hidden mt-4">
            <div class="card-header">
                <h2 class="h6 m-0">Supervisor Memory - Peak</h2>
            </div>

            <div class="card-body card-bg-secondary" v-if="ready">
                <p class="text-center m-0 p-5" v-if="!supervisorMemorySeries.length">Not Enough Data</p>

                <line-chart v-if="supervisorMemorySeries.length" :labels="labels" :series="supervisorMemorySeries" unit="bytes"/>
            </div>
        </div>

        <div class="card overflow-hidden mt-4">
            <div class="card-header">
                <h2 class="h6 m-0">Worker Fleet - Average Workers Per Queue</h2>
            </div>

            <div class="card-body card-bg-secondary" v-if="ready">
                <p class="text-center m-0 p-5" v-if="!fleetSeries.length">Not Enough Data</p>

                <line-chart v-if="fleetSeries.length" :labels="labels" :series="fleetSeries" stacked/>
            </div>
        </div>
    </div>
</template>
