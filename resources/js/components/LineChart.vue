<script type="text/ecmascript-6">
    import Chart from 'chart.js';

    const COLORS = ['#7746ec', '#21b8a6', '#f59e0b', '#ef4444', '#3b82f6', '#ec4899', '#84cc16', '#6b7280'];

    const PHONE_MIN_HEIGHT = 240;

    export default {
        /**
         * The chart labels, its series ({ label, data, color? }), whether the values are seconds, their unit
         * ("bytes" or "cores"), whether the series are stacked areas and the canvas height.
         *
         * Null values are drawn as gaps in the line.
         */
        props: {
            labels: { type: Array, required: true },
            series: { type: Array, required: true },
            seconds: { type: Boolean, default: false },
            unit: { type: String, default: '' },
            stacked: { type: Boolean, default: false },
            height: { type: Number, default: 120 },
        },

        data(){
            return {
                context: null,
                chart:null
            }
        },

        methods: {
            /**
             * Format a value of the chart for its axis and tooltips.
             */
            formatValue(value) {
                if (this.unit === 'bytes') return this.formatBytes(value);
                if (this.unit === 'cores') return `${Math.round(value * 100) / 100} cores`;

                return this.seconds ? `${value} secs` : value;
            },
        },

        mounted(){
            // The chart keeps the aspect ratio of its canvas. On phones it is raised so the chart
            // stays tall enough for its legend and axes to leave room for the lines.
            const width = this.$el.clientWidth;

            if (width && window.matchMedia('(max-width: 767.98px)').matches) {
                this.$refs.canvas.height = Math.max(this.height, Math.round(this.$refs.canvas.width * PHONE_MIN_HEIGHT / width));
            }

            this.context = this.$refs.canvas.getContext('2d');

            const stacked = this.stacked;

            this.chart = new Chart(this.context, {
                type: 'line',
                options: {
                    spanGaps: false,
                    tooltips: {
                        intersect: false,
                        mode: 'index',
                        callbacks: {
                            label: (item, data) => `${data.datasets[item.datasetIndex].label}: ${this.formatValue(item.yLabel)}`,
                        },
                    },
                    legend: {
                        display: this.series.length > 1,
                    },
                    scales: {
                        yAxes: [
                            {
                                stacked: stacked,
                                ticks: {
                                    beginAtZero: true,
                                    callback: (value) => this.formatValue(value),
                                },
                                gridLines: {
                                    display: true
                                },
                                beforeBuildTicks: function (scale) {
                                    var datasets = scale.chart.data.datasets;

                                    var values = stacked
                                        ? (datasets[0] ? datasets[0].data : []).map((_, index) => datasets.reduce((sum, dataset) => sum + (parseFloat(dataset.data[index]) || 0), 0))
                                        : datasets.flatMap(dataset => dataset.data)
                                            .filter(value => value !== null && value !== undefined)
                                            .map(value => parseFloat(value));

                                    var max = Math.max(0, ...values);

                                    scale.max = max > 0 ? max * 1.25 : 1;
                                },
                            }
                        ],
                        xAxes: [
                            {
                                gridLines: {
                                    display: true
                                },
                                afterTickToLabelConversion: function (data) {
                                    var xLabels = data.ticks;

                                    xLabels.forEach(function (labels, i) {
                                        if (i % 6 != 0 && (i + 1) != xLabels.length) {
                                            xLabels[i] = '';
                                        }
                                    });
                                }
                            },
                        ]
                    }
                },
                data: {
                    labels: this.labels,
                    datasets: this.series.map((series, index) => {
                        const color = series.color || COLORS[index % COLORS.length];

                        return {
                            label: series.label,
                            data: series.data,
                            lineTension: 0,
                            fill: stacked ? (index === 0 ? 'origin' : '-1') : false,
                            backgroundColor: stacked ? color + '66' : 'transparent',
                            pointBackgroundColor: '#fff',
                            pointBorderColor: color,
                            borderColor: color,
                            borderWidth: 2,
                        };
                    }),
                },
            });
        },

        beforeUnmount() {
            if (this.chart) {
                this.chart.destroy();
            }
        },
    }
</script>

<template>
    <div style="position: relative;">
        <canvas ref="canvas" :height="height"></canvas>
    </div>
</template>
