<script type="text/ecmascript-6">
    export default {
        props: {
            counts: {
                type: Array,
                default: () => [],
            },

            width: {
                type: Number,
                default: 144,
            },

            height: {
                type: Number,
                default: 24,
            },
        },


        computed: {
            /**
             * The largest count, at least one so empty buckets stay flat.
             */
            max() {
                return Math.max(1, ...this.counts);
            },


            /**
             * The width of each bar.
             */
            barWidth() {
                return this.counts.length ? this.width / this.counts.length : 0;
            },


            /**
             * The bars of the buckets with failures.
             */
            bars() {
                return this.counts
                    .map((count, index) => ({
                        x: index * this.barWidth,
                        height: Math.max(1, (count / this.max) * this.height),
                        count,
                    }))
                    .filter(bar => bar.count > 0);
            },


            /**
             * The label read out instead of the chart.
             */
            label() {
                const total = this.counts.reduce((sum, count) => sum + count, 0);

                return total + ' failures in the last 24 hours';
            },
        },
    }
</script>

<template>
    <svg :width="width" :height="height" :viewBox="'0 0 ' + width + ' ' + height" class="text-danger" role="img" :aria-label="label">
        <title>{{ label }}</title>
        <line x1="0" :y1="height - 0.5" :x2="width" :y2="height - 0.5" stroke="currentColor" stroke-opacity="0.2" />
        <rect v-for="bar in bars" :key="bar.x" :x="bar.x" :y="height - bar.height" :width="Math.max(1, barWidth)" :height="bar.height" fill="currentColor" />
    </svg>
</template>
