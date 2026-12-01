<template>
    <tr>
        <td>
            <router-link :title="job.name" :to="previewRoute">
                {{ jobBaseName(job.name) }}
            </router-link>

            <small class="ms-1 badge bg-secondary badge-sm"
                :title="`Delayed for ${delayed}`"
                v-if="delayed && (job.status == 'reserved' || job.status == 'pending')">
                Delayed
            </small>

            <br>

            <small class="text-muted">
                Queue: {{job.queue}}

                <span v-if="$route.params.type == 'retries' || $route.params.type == 'failed'">
                    | Attempts: {{ job.payload.attempts }}
                </span>

                <span v-if="job.payload.tags && job.payload.tags.length" class="text-break">
                    | Tags: {{ job.payload.tags && job.payload.tags.length ? job.payload.tags.slice(0,3).join(', ') : '' }}<span class="text-secondary" v-if="job.payload.tags.length > 3"> +{{ job.payload.tags.length - 3 }} more</span>
                </span>
            </small>
        </td>

        <td v-if="$route.params.type=='reserved'" class="table-fit text-muted">
            {{ readableTimestamp(job.reserved_at) }}
        </td>

        <td v-if="$route.params.type=='reserved'" class="table-fit text-end text-muted">
            {{ duration(now - job.reserved_at) }}
        </td>

        <td v-if="$route.params.type!='reserved' && $route.params.type!='failed'" class="table-fit text-muted">
            {{ readableTimestamp(job.payload.pushedAt) }}
        </td>

        <td v-if="$route.params.type=='scheduled' || $route.params.type=='retries'" class="table-fit text-end text-muted">
            {{ readableTimestamp(job.available_at) }}
            <br>
            <small>{{ job.available_at > now ? 'in ' + duration(job.available_at - now) : 'Due' }}</small>
        </td>

        <td v-if="$route.params.type=='failed'" class="table-fit text-end text-muted">
            {{ readableTimestamp(job.failed_at) }}
        </td>

        <td v-if="$route.params.type=='completed' || $route.params.type=='silenced'" class="table-fit text-muted">
            {{ readableTimestamp(job.completed_at) }}
        </td>

        <td v-if="$route.params.type=='completed' || $route.params.type=='silenced'" class="table-fit text-end text-muted">
            <span>{{ job.completed_at ? (job.completed_at - job.reserved_at).toFixed(2)+'s' : '-' }}</span>
        </td>
    </tr>
</template>

<script type="text/ecmascript-6">
    import phpunserialize from 'phpunserialize'
    import moment from 'moment-timezone';

    export default {
        props: {
            job: {
                type: Object,
                required: true
            },

            now: {
                type: Number,
                default: () => Date.now() / 1000
            }
        },

        methods: {
            /**
             * Format the given number of seconds as HH:MM:SS.
             */
            duration(seconds) {
                const total = Math.max(0, Math.floor(seconds));

                return [Math.floor(total / 3600), Math.floor((total % 3600) / 60), total % 60]
                    .map(value => String(value).padStart(2, '0'))
                    .join(':');
            },
        },

        computed: {
            /**
             * The route of the job's detail screen.
             */
            previewRoute() {
                return this.$route.params.type == 'failed'
                    ? { name: 'failed-jobs-preview', params: { jobId: this.job.id } }
                    : { name: 'job-preview', params: { jobId: this.job.id, type: this.$route.params.type } };
            },


            unserialized() {
                try {
                    return phpunserialize(this.job.payload.data.command);
                }catch(err){
                    //
                }
            },

            delayed() {
                const delay = this.unserialized && this.unserialized.delay;

                if (delay && delay.date) {
                    return moment.tz(delay.date, delay.timezone).fromNow(true);
                }

                if (delay && typeof delay === 'object') {
                    // A DateInterval / CarbonInterval instance serializes with
                    // y/m/d/h/i/s keys, which don't line up with moment's own
                    // shorthand unit keys (e.g. its "m" means minutes, not
                    // months), so they must be mapped explicitly.
                    return this.formatDate(this.job.payload.pushedAt).add({
                        years: delay.y,
                        months: delay.m,
                        days: delay.d,
                        hours: delay.h,
                        minutes: delay.i,
                        seconds: delay.s,
                    }).fromNow(true);
                }

                if (delay) {
                    return this.formatDate(this.job.payload.pushedAt).add(delay, 'seconds')
                        .fromNow(true);
                }

                if (this.job.delay > 0) {
                    return moment.duration(this.job.delay, 'seconds').humanize();
                }

                return null;
            },
        },
    }
</script>
