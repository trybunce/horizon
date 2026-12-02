<script type="text/ecmascript-6">
    import LineChart from '../../components/LineChart.vue';

    export default {
        components: {
            LineChart
        },


        /**
         * The type of metrics shown: "jobs" or "queues".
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
            };
        },


        /**
         * Prepare the component.
         */
        mounted() {
            this.loadOverview();
        },


        computed: {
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
                    { title: 'Throughput', label: 'Jobs', data: values('throughput'), seconds: false },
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

                this.$http.get(Horizon.basePath + '/api/metrics/overview/' + this.type)
                    .then(response => {
                        this.items = response.data.items;
                        this.snapshots = response.data.snapshots;

                        this.ready = true;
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


        <div v-if="ready && items.length == 0" class="d-flex flex-column align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
            <span>There aren't any {{ type }}.</span>
        </div>

        <div v-if="ready && snapshots.length > 0" class="card-body card-bg-secondary">
            <div class="row">
                <div class="col-md-4" v-for="chart in charts" :key="chart.title">
                    <small class="text-muted fw-bold">{{ chart.title }} (all {{ type }})</small>

                    <line-chart class="mt-2" :labels="labels" :series="[{ label: chart.label, data: chart.data }]" :seconds="chart.seconds" :height="200"/>
                </div>
            </div>
        </div>

        <table v-if="ready && items.length > 0" class="table table-hover mb-0">
            <thead>
            <tr>
                <th role="button" @click="sort('name')">
                    {{ type === 'jobs' ? 'Job' : 'Queue' }}
                    <span v-if="sortBy === 'name'">{{ sortDesc ? '&darr;' : '&uarr;' }}</span>
                </th>

                <th role="button" class="text-end table-fit" v-for="column in columns" :key="column.key" @click="sort(column.key)">
                    {{ column.title }}
                    <span v-if="sortBy === column.key">{{ sortDesc ? '&darr;' : '&uarr;' }}</span>
                </th>
            </tr>
            </thead>

            <tbody>
            <tr v-for="item in sortedItems" :key="item.name">
                <td>
                    <router-link class="text-decoration-none" :to="{ name: 'metrics-preview', params: { type: type, slug: item.name }}">
                        {{ item.name }}
                    </router-link>
                </td>

                <td class="text-end text-muted table-fit" v-for="column in columns" :key="column.key">
                    {{ format(item, column.key) }}
                </td>
            </tr>
            </tbody>
        </table>
    </div>
</template>
