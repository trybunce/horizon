<script type="text/ecmascript-6">
    import LineChart from '../../components/LineChart.vue';

    const LOCALSTORAGE_SOURCE_KEY = 'horizonMetricsJobsSource';

    export default {
        components: {
            LineChart
        },


        /**
         * The tab the metrics are shown on: "jobs" (jobs and scheduled tasks) or "queues".
         */
        props: {
            type: { type: String, required: true },
        },


        /**
         * The component's data.
         */
        data() {
            return {
                ready: false,
                items: [],
                snapshots: [],
                sortBy: 'name',
                sortDesc: false,
                source: ['jobs', 'tasks', 'both'].includes(localStorage[LOCALSTORAGE_SOURCE_KEY]) ? localStorage[LOCALSTORAGE_SOURCE_KEY] : 'jobs',
            };
        },


        /**
         * Watch these properties for changes.
         */
        watch: {
            source(source) {
                localStorage[LOCALSTORAGE_SOURCE_KEY] = source;

                this.loadOverview();
            },
        },


        /**
         * Prepare the component.
         */
        mounted() {
            this.loadOverview();
        },


        computed: {
            /**
             * The metrics shown: jobs, scheduled tasks or both on the jobs tab, else queues.
             */
            shown() {
                return this.type === 'jobs' ? this.source : 'queues';
            },


            /**
             * The name of the first column.
             */
            nameTitle() {
                return { jobs: 'Job', tasks: 'Scheduled Task', both: 'Job / Scheduled Task', queues: 'Queue' }[this.shown];
            },


            /**
             * The name of what is shown, for messages and chart titles.
             */
            shownName() {
                return { jobs: 'jobs', tasks: 'scheduled tasks', both: 'jobs and scheduled tasks', queues: 'queues' }[this.shown];
            },


            /**
             * The name of the wait column. Queues have always shown their time to clear as wait.
             */
            waitTitle() {
                return this.type === 'jobs' ? 'Wait' : 'Time To Clear';
            },


            /**
             * The columns of the table. The memory and CPU columns are only measured with insights on.
             */
            columns() {
                return [
                    { key: 'throughput', title: 'Throughput' },
                    { key: 'runtime', title: 'Runtime' },
                    { key: 'wait', title: this.waitTitle },
                    { key: 'failed', title: 'Failed' },
                    { key: 'timed_out', title: 'Timed Out' },
                    ...(Horizon.insights ? [
                        { key: 'peak_memory', title: 'Peak Memory' },
                        { key: 'cpu', title: 'CPU' },
                        { key: 'heap_growth', title: 'Heap Growth' },
                    ] : []),
                ];
            },


            /**
             * The items sorted by the chosen column, with missing values last.
             */
            sortedItems() {
                const direction = this.sortDesc ? -1 : 1;

                return [...this.items].sort((a, b) => {
                    const first = a[this.sortBy];
                    const second = b[this.sortBy];

                    if (first === second) return a.name.localeCompare(b.name);
                    if (first === null) return 1;
                    if (second === null) return -1;

                    return (typeof first === 'string' ? first.localeCompare(second) : first - second) * direction;
                });
            },


            /**
             * The charts of all jobs or queues combined. Missing values are null so they show as gaps.
             */
            charts() {
                const values = attribute => this.snapshots.map(snapshot => snapshot[attribute] ?? null);

                return [
                    { title: 'Throughput', label: { tasks: 'Runs', both: 'Jobs and runs' }[this.shown] || 'Jobs', data: values('throughput'), seconds: false },
                    { title: 'Runtime', label: 'Runtime', data: values('runtime'), seconds: true },
                    { title: 'Failed', label: 'Failed', data: values('failed'), seconds: false },
                ];
            },


            /**
             * The label of each combined snapshot.
             */
            labels() {
                return this.snapshots.map(snapshot => this.formatDate(snapshot.time).format("MMM-D hh:mmA"));
            },
        },


        methods: {
            /**
             * Load the overview.
             */
            loadOverview() {
                this.ready = false;

                const shown = this.shown;
                const get = (url, kind) => this.$http.get(Horizon.basePath + url)
                    .then(response => ({
                        items: response.data.items.map(item => ({ ...item, kind })),
                        snapshots: response.data.snapshots,
                    }));

                const requests = {
                    jobs: [get('/api/metrics/overview/jobs', 'jobs')],
                    queues: [get('/api/metrics/overview/queues', 'queues')],
                    tasks: [get('/api/metrics/tasks', 'tasks')],
                    both: [get('/api/metrics/overview/jobs', 'jobs'), get('/api/metrics/tasks', 'tasks')],
                }[shown];

                Promise.all(requests).then(overviews => {
                    if (shown !== this.shown) return;

                    this.items = overviews.flatMap(overview => overview.items);
                    this.snapshots = overviews.length > 1
                        ? this.combine(overviews.flatMap(overview => overview.snapshots))
                        : overviews[0].snapshots;

                    this.ready = true;
                });
            },


            /**
             * Combine the snapshots of jobs and scheduled tasks taken in the same minute.
             *
             * The runtime is weighted by throughput, so it is null for a minute in which nothing ran.
             */
            combine(snapshots) {
                const minutes = this.groupBy(snapshots.map(snapshot => ({ ...snapshot, minute: Math.floor(snapshot.time / 60) })), 'minute');

                return Object.keys(minutes).sort((a, b) => a - b).map(minute => {
                    const group = minutes[minute];
                    const measured = group.filter(snapshot => snapshot.throughput > 0 && snapshot.runtime !== null);
                    const throughput = measured.reduce((sum, snapshot) => sum + snapshot.throughput, 0);

                    return {
                        time: Math.min(...group.map(snapshot => snapshot.time)),
                        throughput: group.reduce((sum, snapshot) => sum + snapshot.throughput, 0),
                        runtime: throughput > 0
                            ? Math.round(measured.reduce((sum, snapshot) => sum + snapshot.throughput * snapshot.runtime, 0) / throughput * 1000) / 1000
                            : null,
                        failed: group.reduce((sum, snapshot) => sum + snapshot.failed, 0),
                        timed_out: group.reduce((sum, snapshot) => sum + snapshot.timed_out, 0),
                    };
                });
            },


            /**
             * Sort the table by the given column, toggling the direction when it is already sorted by it.
             */
            sort(column) {
                if (this.sortBy === column) {
                    this.sortDesc = !this.sortDesc;
                } else {
                    this.sortBy = column;
                    this.sortDesc = column !== 'name';
                }
            },


            /**
             * Format the given column value of an item.
             */
            format(item, column) {
                const value = item[column];

                if (value === null || value === undefined) return '-';

                if (column === 'cpu' && value < 0.001) {
                    return '< 1 ms';
                }

                if (column === 'runtime' || column === 'wait' || column === 'cpu') {
                    return value < 1 ? `${Math.round(value * 1000)} ms` : `${value.toFixed(2)} s`;
                }

                if (column === 'peak_memory' || column === 'heap_growth') {
                    return this.formatBytes(value);
                }

                return value.toLocaleString();
            },
        }
    }
</script>

<template>
    <div>
        <div v-if="!ready" class="d-flex align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" class="icon spin me-2 fill-text-color">
                <path d="M12 10a2 2 0 0 1-3.41 1.41A2 2 0 0 1 10 8V0a9.97 9.97 0 0 1 10 10h-8zm7.9 1.41A10 10 0 1 1 8.59.1v2.03a8 8 0 1 0 9.29 9.29h2.02zm-4.07 0a6 6 0 1 1-7.25-7.25v2.1a3.99 3.99 0 0 0-1.4 6.57 4 4 0 0 0 6.56-1.42h2.1z"></path>
            </svg>

            <span>Loading...</span>
        </div>


        <div v-if="type === 'jobs'" class="d-flex justify-content-end card-bg-secondary px-4 pt-3">
            <div class="btn-group btn-group-sm" role="group" aria-label="Measured">
                <button type="button" class="btn btn-outline-primary" :class="{ active: source === 'jobs' }" @click="source = 'jobs'">Jobs</button>
                <button type="button" class="btn btn-outline-primary" :class="{ active: source === 'tasks' }" @click="source = 'tasks'">Scheduled Tasks</button>
                <button type="button" class="btn btn-outline-primary" :class="{ active: source === 'both' }" @click="source = 'both'">Both</button>
            </div>
        </div>

        <div v-if="ready && items.length == 0" class="d-flex flex-column align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
            <span>There aren't any {{ shownName }}.</span>
        </div>

        <div v-if="ready && snapshots.length > 0" class="card-body card-bg-secondary">
            <div class="row">
                <div class="col-md-4" v-for="chart in charts" :key="chart.title">
                    <small class="text-muted fw-bold">{{ chart.title }} (all {{ shownName }})</small>

                    <line-chart class="mt-2" :labels="labels" :series="[{ label: chart.label, data: chart.data }]" :seconds="chart.seconds" :height="200"/>
                </div>
            </div>
        </div>

        <div class="table-responsive" v-if="ready && items.length > 0">
            <table class="table table-hover mb-0">
                <thead>
                <tr>
                    <th role="button" @click="sort('name')">
                        {{ nameTitle }}
                        <span v-if="sortBy === 'name'">{{ sortDesc ? '&darr;' : '&uarr;' }}</span>
                    </th>

                    <th role="button" class="text-end table-fit" v-for="column in columns" :key="column.key" @click="sort(column.key)">
                        {{ column.title }}
                        <span v-if="sortBy === column.key">{{ sortDesc ? '&darr;' : '&uarr;' }}</span>
                    </th>
                </tr>
                </thead>

                <tbody>
                <tr v-for="item in sortedItems" :key="item.kind + ':' + item.name">
                    <td class="wrap-cell">
                        <router-link class="text-decoration-none" :to="{ name: 'metrics-preview', params: { type: item.kind, slug: item.name }}">
                            {{ item.name }}
                        </router-link>

                        <span v-if="shown === 'both' && item.kind === 'tasks'" class="badge badge-secondary badge-sm ms-1">task</span>
                    </td>

                    <td class="text-end text-muted table-fit" v-for="column in columns" :key="column.key">
                        {{ format(item, column.key) }}
                    </td>
                </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
