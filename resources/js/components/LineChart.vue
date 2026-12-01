<script type="text/ecmascript-6">
    import Chart from 'chart.js';

    const COLORS = ['#7746ec', '#21b8a6', '#f59e0b', '#ef4444', '#3b82f6', '#ec4899', '#84cc16', '#6b7280'];

    export default {
        /**
         * The chart labels, its series ({ label, data }), whether the values are seconds and the canvas height.
         *
         * Null values are drawn as gaps in the line.
         */
        props: {
            labels: { type: Array, required: true },
            series: { type: Array, required: true },
            seconds: { type: Boolean, default: false },
            height: { type: Number, default: 120 },
        },

        data(){
            return {
                context: null,
                chart:null
            }
        },

        mounted(){
            this.context = this.$refs.canvas.getContext('2d');

            this.chart = new Chart(this.context, {
                type: 'line',
                options: {
                    spanGaps: false,
                    tooltips: {
                        intersect: false,
                        mode: 'index',
                    },
                    legend: {
                        display: this.series.length > 1,
                    },
                    scales: {
                        yAxes: [
                            {
                                ticks: {
                                    beginAtZero: true,
                                    callback: (value) => {
                                        return this.seconds ? `${value} secs` : value;
                                    },
                                },
                                gridLines: {
                                    display: true
                                },
                                beforeBuildTicks: function (scale) {
                                    var max = Math.max(0, ...scale.chart.data.datasets
                                        .flatMap(dataset => dataset.data)
                                        .filter(value => value !== null && value !== undefined)
                                        .map(value => parseFloat(value)));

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
                    datasets: this.series.map((series, index) => ({
                        label: series.label,
                        data: series.data,
                        lineTension: 0,
                        backgroundColor: 'transparent',
                        pointBackgroundColor: '#fff',
                        pointBorderColor: COLORS[index % COLORS.length],
                        borderColor: COLORS[index % COLORS.length],
                        borderWidth: 2,
                    })),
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
