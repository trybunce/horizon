<script type="text/ecmascript-6">
    import LineChart from '../../components/LineChart.vue';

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
                snapshots: [],
            };
        },


        /**
         * Prepare the component.
         */
        mounted() {
            document.title = "Horizon - Metrics";

            this.loadMetric();
        },


        computed: {
            /**
             * The label of each snapshot. Snapshots taken in the same minute are kept apart.
             */
            labels() {
                return this.snapshots.map(snapshot => this.formatDate(snapshot.time).format("MMM-D hh:mmA"));
            },


            /**
             * The charts of the metric. Missing values are null so they show as gaps.
             */
            charts() {
                const values = attribute => this.snapshots.map(snapshot => snapshot[attribute] ?? null);

                if (this.$route.params.type === 'tasks') {
                    return [
                        { title: 'Throughput', label: 'Runs', data: values('throughput'), seconds: false },
                        { title: 'Runtime', label: 'Runtime', data: values('runtime'), seconds: true },
                        { title: 'Failed', label: 'Failed', data: values('failed'), seconds: false },
                    ];
                }

                return [
                    { title: 'Throughput', label: 'Jobs', data: values('throughput'), seconds: false },
                    { title: 'Runtime', label: 'Runtime', data: values('runtime'), seconds: true },
                    {
                        title: this.$route.params.type === 'jobs' ? 'Wait' : 'Time To Clear',
                        label: this.$route.params.type === 'jobs' ? 'Wait' : 'Time to clear',
                        data: values('wait'),
                        seconds: true,
                    },
                ];
            },
        },


        methods: {
            /**
             * Load the metric.
             */
            loadMetric() {
                this.ready = false;

                const url = this.$route.params.type === 'tasks'
                    ? '/api/metrics/task?name=' + encodeURIComponent(this.$route.params.slug)
                    : '/api/metrics/' + this.$route.params.type + '/' + encodeURIComponent(this.$route.params.slug);

                this.$http.get(Horizon.basePath + url)
                    .then(response => {
                        this.snapshots = response.data;

                        this.ready = true;
                    });
            },
        }
    }
</script>

<template>
    <div>
        <div class="card overflow-hidden" :class="{ 'mt-4': index > 0 }" v-for="(chart, index) in charts" :key="chart.title">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">{{ chart.title }} - {{$route.params.slug}}</h2>
            </div>

            <div v-if="!ready" class="d-flex align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" class="icon spin me-2 fill-text-color">
                    <path d="M12 10a2 2 0 0 1-3.41 1.41A2 2 0 0 1 10 8V0a9.97 9.97 0 0 1 10 10h-8zm7.9 1.41A10 10 0 1 1 8.59.1v2.03a8 8 0 1 0 9.29 9.29h2.02zm-4.07 0a6 6 0 1 1-7.25-7.25v2.1a3.99 3.99 0 0 0-1.4 6.57 4 4 0 0 0 6.56-1.42h2.1z"></path>
                </svg>

                <span>Loading...</span>
            </div>

            <div class="card-body card-bg-secondary" v-if="ready">
                <p class="text-center m-0 p-5" v-if="!snapshots.length">
                    Not Enough Data
                </p>

                <line-chart v-if="snapshots.length" :labels="labels" :series="[{ label: chart.label, data: chart.data }]" :seconds="chart.seconds"/>
            </div>
        </div>
    </div>
</template>
