<script type="text/ecmascript-6">
    import LineChart from '../../components/LineChart.vue';
    import Insights from './insights.vue';

    export default {
        components: {
            Insights,
            LineChart
        },


        /**
         * The component's data.
         */
        data() {
            return {
                trendsReady: false,
                trends: { labels: [], workload: {}, wait: {}, failures: {} },
            };
        },


        /**
         * Prepare the component.
         */
        created() {
            document.title = "Horizon - Metrics";
        },


        /**
         * Load the trends.
         */
        mounted() {
            this.$http.get(Horizon.basePath + '/api/trends')
                .then(response => {
                    this.trends = response.data;

                    this.trendsReady = true;
                });
        },


        computed: {
            /**
             * The label of each trend bucket.
             */
            trendLabels() {
                return this.trends.labels.map(time => this.formatDate(time).format("MMM-D hh:mmA"));
            },


            /**
             * The trend charts, with one line per queue. Buckets without a sample are null gaps.
             */
            trendCharts() {
                const series = trend => Object.keys(trend).map(queue => ({ label: queue, data: trend[queue] }));

                return [
                    { title: 'Jobs Waiting', series: series(this.trends.workload), seconds: false },
                    { title: 'Wait Of The Oldest Job', series: series(this.trends.wait), seconds: true },
                    { title: 'Failed Jobs', series: series(this.trends.failures), seconds: false },
                ];
            },
        },
    }
</script>

<template>
    <div>
        <div class="card overflow-hidden">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Metrics</h2>
            </div>

            <ul class="nav nav-pills card-bg-secondary">
                <li class="nav-item">
                    <router-link class="nav-link text-decoration-none" active-class="active" :to="{ name: 'metrics-jobs'}" href="#">
                        Jobs
                    </router-link>
                </li>

                <li class="nav-item">
                    <router-link class="nav-link text-decoration-none" active-class="active" :to="{ name: 'metrics-queues'}" href="#">
                        Queues
                    </router-link>
                </li>
            </ul>

            <router-view/>
        </div>

        <div class="card overflow-hidden mt-4" v-for="chart in trendCharts" :key="chart.title">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">{{ chart.title }} - Per Queue</h2>
            </div>

            <div class="card-body card-bg-secondary" v-if="trendsReady">
                <p class="text-center m-0 p-5" v-if="!chart.series.length">
                    Not Enough Data
                </p>

                <line-chart v-if="chart.series.length" :labels="trendLabels" :series="chart.series" :seconds="chart.seconds"/>
            </div>
        </div>

        <insights v-if="Horizon.insights"/>
    </div>
</template>
