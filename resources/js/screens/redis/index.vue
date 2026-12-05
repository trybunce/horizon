<script type="text/ecmascript-6">
    import LineChart from '../../components/LineChart.vue';

    const POLICY_BADGES = {
        critical: 'badge-danger',
        warning: 'badge-warning',
        ok: 'badge-success',
        unknown: 'badge-secondary',
    };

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
                redis: { enabled: true, interval: 300, sampled_at: null, connections: [], keyspace: null, queues: [], trends: null },
                payloads: { enabled: true, sample_rate: 1, warn_bytes: 0, window: { retention_hours: 24 }, classes: [], jobs: [], queues: [], large: [] },
                payloadsBy: 'jobs',
            };
        },


        /**
         * Prepare the component.
         */
        mounted() {
            document.title = 'Horizon - Redis';
        },


        computed: {
            /**
             * The label of each trend bucket.
             */
            labels() {
                return (this.redis.trends?.labels || []).map(time => this.formatDate(time).format("MMM-D hh:mmA"));
            },


            /**
             * The highest memory used in each bucket, per server.
             */
            memorySeries() {
                return this.trendSeries('used_memory');
            },


            /**
             * The keys evicted in each bucket, per server.
             */
            evictedSeries() {
                return this.trendSeries('evicted');
            },


            /**
             * The total bytes of the sampled keys, to compute the share of each family.
             */
            sampledBytes() {
                return this.redis.keyspace?.sampled_bytes || 0;
            },
        },


        methods: {
            /**
             * Load the latest sample of the Redis servers and the payload sizes.
             */
            refresh() {
                const get = path => this.$http.get(Horizon.basePath + '/api/' + path).then(response => response.data);

                return Promise.all([get('redis'), get('payloads')]).then(([redis, payloads]) => {
                    this.redis = redis;
                    this.payloads = payloads;

                    this.ready = true;
                });
            },


            /**
             * The share of the payloads of a row in each size class, for the histogram bars.
             */
            histogram(row) {
                return row.histogram.map((count, index) => ({
                    label: this.payloads.classes[index],
                    count,
                    share: row.count > 0 ? count / row.count : 0,
                }));
            },


            /**
             * Turn a measure of the trends into chart series, one per server that has values.
             */
            trendSeries(measure) {
                const connections = this.redis.trends?.connections || {};

                return Object.keys(connections)
                    .map(name => ({ label: name, data: connections[name][measure] }))
                    .filter(series => series.data.some(value => value !== null));
            },


            /**
             * The badge class of an eviction policy assessment.
             */
            policyBadge(level) {
                return POLICY_BADGES[level] || 'badge-secondary';
            },


            /**
             * The color of the memory bar for the given share of the limit used.
             */
            memoryBar(ratio) {
                if (ratio >= 0.85) return 'bg-danger';
                if (ratio >= 0.7) return 'bg-warning';

                return 'bg-success';
            },


            /**
             * The share of the given part, as a percentage.
             */
            percent(part, total) {
                return total > 0 ? Math.round(part / total * 1000) / 10 + '%' : '-';
            },


            /**
             * Format the given number, or a dash when it is unknown.
             */
            formatNumber(value) {
                return value === null || value === undefined ? '-' : value.toLocaleString();
            },
        },
    }
</script>

<template>
    <div>
        <poll @poll="refresh" :interval="30" />

        <div class="card overflow-hidden">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Redis</h2>

                <small class="text-muted" v-if="redis.sampled_at">
                    Sampled {{ readableTimestamp(redis.sampled_at) }}, every {{ Math.round(redis.interval / 60 * 10) / 10 }} min
                </small>
            </div>

            <div v-if="!ready" class="d-flex align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <span>Loading...</span>
            </div>

            <div v-if="ready && !redis.enabled" class="d-flex align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <span>Redis insight is disabled. Set <code>HORIZON_REDIS_INSIGHT=true</code> to sample the Redis servers Horizon uses.</span>
            </div>

            <div v-if="ready && redis.enabled && !redis.connections.length" class="d-flex align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <span>No sample yet. A master supervisor samples Redis every {{ Math.round(redis.interval / 60 * 10) / 10 }} minutes.</span>
            </div>

            <div class="card-bg-secondary" v-for="(connection, index) in redis.connections" :key="connection.name" :class="{'border-top': index > 0}">
                <div class="px-4 pt-4">
                    <h3 class="h6 mb-1">
                        {{ connection.name }}
                        <small class="text-muted" v-if="connection.horizon">(Horizon's data)</small>
                        <small class="text-muted" v-if="connection.cluster">(cluster of {{ connection.nodes }} nodes)</small>
                    </h3>

                    <small class="text-muted">
                        Redis connections: {{ (connection.redis_connections || []).join(', ') || '-' }}
                        <span v-if="(connection.queue_connections || []).length"> &middot; Queue connections: {{ connection.queue_connections.join(', ') }}</span>
                    </small>
                </div>

                <div class="px-4 py-3" v-if="!connection.available">
                    <span class="badge badge-secondary">Unavailable</span>
                    <span class="text-muted ms-2">{{ connection.unavailable }}</span>
                </div>

                <div class="row g-0 stats" v-if="connection.available">
                    <div class="col-12 col-md-4">
                        <div class="p-4">
                            <small class="text-muted fw-bold">Memory Used</small>

                            <p class="h4 mt-2 mb-2">
                                {{ formatBytes(connection.memory.used) }}
                                <small class="text-muted h6">
                                    of {{ connection.memory.limit ? formatBytes(connection.memory.limit) : 'no limit' }}
                                </small>
                            </p>

                            <div class="progress" v-if="connection.memory.ratio !== null" style="height: 6px;">
                                <div class="progress-bar" :class="memoryBar(connection.memory.ratio)" role="progressbar"
                                     :style="{width: Math.min(connection.memory.ratio * 100, 100) + '%'}"
                                     :aria-valuenow="Math.round(connection.memory.ratio * 100)" aria-valuemin="0" aria-valuemax="100"></div>
                            </div>

                            <small class="text-muted" v-if="connection.memory.ratio !== null">{{ Math.round(connection.memory.ratio * 1000) / 10 }}% of maxmemory</small>
                            <small class="text-muted" v-else>Peak {{ formatBytes(connection.memory.peak) }}</small>
                            <small class="d-block" v-if="connection.memory.fullest_node" :class="connection.memory.fullest_node.ratio >= 0.85 ? 'text-danger' : 'text-muted'">
                                Fullest node: {{ formatBytes(connection.memory.fullest_node.used) }} of {{ formatBytes(connection.memory.fullest_node.limit) }} ({{ Math.round(connection.memory.fullest_node.ratio * 1000) / 10 }}%)
                            </small>
                        </div>
                    </div>

                    <div class="col-12 col-md-4">
                        <div class="p-4">
                            <small class="text-muted fw-bold">Eviction Policy</small>

                            <p class="h4 mt-2 mb-2">
                                <span class="badge" :class="policyBadge(connection.policy.level)">{{ connection.policy.policy || 'unknown' }}</span>
                            </p>

                            <small class="text-muted">{{ connection.policy.explanation }}</small>
                        </div>
                    </div>

                    <div class="col-12 col-md-4">
                        <div class="p-4">
                            <small class="text-muted fw-bold">Fragmentation &middot; Evicted &middot; Clients</small>

                            <p class="h4 mt-2 mb-2">
                                {{ connection.info.mem_fragmentation_ratio ?? '-' }}
                                <small class="text-muted h6">&middot; {{ formatNumber(connection.info.evicted_keys) }} &middot; {{ formatNumber(connection.info.connected_clients) }}</small>
                            </p>

                            <small class="text-muted">Redis {{ connection.info.redis_version || '-' }}. Evicted keys count since the server started.</small>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row" v-if="ready && redis.enabled && redis.trends">
            <div class="col-md-6">
                <div class="card overflow-hidden mt-4">
                    <div class="card-header">
                        <h2 class="h6 m-0">Memory Used - Peak</h2>
                    </div>

                    <div class="card-body card-bg-secondary">
                        <p class="text-center m-0 p-5" v-if="!memorySeries.length">Not Enough Data</p>

                        <line-chart v-if="memorySeries.length" :labels="labels" :series="memorySeries" unit="bytes" :height="200"/>
                    </div>
                </div>
            </div>

            <div class="col-md-6">
                <div class="card overflow-hidden mt-4">
                    <div class="card-header">
                        <h2 class="h6 m-0">Evicted Keys</h2>
                    </div>

                    <div class="card-body card-bg-secondary">
                        <p class="text-center m-0 p-5" v-if="!evictedSeries.length">Not Enough Data</p>

                        <line-chart v-if="evictedSeries.length" :labels="labels" :series="evictedSeries" :height="200"/>
                    </div>
                </div>
            </div>
        </div>

        <div class="card overflow-hidden mt-4" v-if="ready && redis.keyspace">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Horizon's Keys</h2>

                <small class="text-muted" v-if="redis.keyspace.available">
                    {{ formatNumber(redis.keyspace.sampled_keys) }} keys sampled,
                    {{ redis.keyspace.complete ? 'all of them' : 'stopped at the key or time limit' }}
                </small>
            </div>

            <div v-if="!redis.keyspace.available" class="d-flex align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <span>The keys could not be sampled: {{ redis.keyspace.unavailable }}</span>
            </div>

            <div v-if="redis.keyspace.sizes_unavailable" class="px-4 py-2 card-bg-secondary text-muted">
                <small>The keys are counted without their bytes: {{ redis.keyspace.sizes_unavailable }}</small>
            </div>

            <div class="table-responsive" v-if="redis.keyspace.available && redis.keyspace.families.length">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th>Family</th>
                        <th class="text-end table-fit">Keys</th>
                        <th class="text-end table-fit">Bytes</th>
                        <th class="text-end table-fit">Share</th>
                    </tr>
                    </thead>

                    <tbody>
                    <tr v-for="family in redis.keyspace.families" :key="family.family">
                        <td>{{ family.label }}</td>
                        <td class="text-end text-muted table-fit">{{ formatNumber(family.keys) }}</td>
                        <td class="text-end text-muted table-fit">{{ formatBytes(family.bytes) }}</td>
                        <td class="text-end text-muted table-fit">{{ family.bytes === null ? '-' : percent(family.bytes, sampledBytes) }}</td>
                    </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card overflow-hidden mt-4" v-if="ready && payloads.enabled">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">
                    Payload Sizes
                    <small class="text-muted">(last {{ payloads.window.retention_hours }} hours<span v-if="payloads.sample_rate < 1">, {{ Math.round(payloads.sample_rate * 100) }}% sampled</span>)</small>
                </h2>

                <div class="btn-group btn-group-sm" role="group">
                    <button type="button" class="btn" :class="payloadsBy === 'jobs' ? 'btn-primary' : 'btn-outline-primary'" @click="payloadsBy = 'jobs'">Job</button>
                    <button type="button" class="btn" :class="payloadsBy === 'queues' ? 'btn-primary' : 'btn-outline-primary'" @click="payloadsBy = 'queues'">Queue</button>
                </div>
            </div>

            <div v-if="!payloads[payloadsBy].length" class="d-flex align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <span>No payloads were pushed in this window.</span>
            </div>

            <div class="table-responsive" v-if="payloads[payloadsBy].length">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th>{{ payloadsBy === 'jobs' ? 'Job' : 'Queue' }}</th>
                        <th class="text-end table-fit">Pushed</th>
                        <th class="text-end table-fit">Average</th>
                        <th class="text-end table-fit">Max</th>
                        <th class="text-end table-fit" title="The largest payload ever recorded">Largest Ever</th>
                        <th class="text-end table-fit" :title="'Payloads over ' + formatBytes(payloads.warn_bytes)">Large</th>
                        <th class="table-fit" :title="payloads.classes.join(', ')">Sizes</th>
                    </tr>
                    </thead>

                    <tbody>
                    <tr v-for="row in payloads[payloadsBy]" :key="payloadsBy === 'jobs' ? row.name : row.connection + ':' + row.queue">
                        <td class="wrap-cell" v-if="payloadsBy === 'jobs'" :title="row.name">{{ jobBaseName(row.name) }}</td>
                        <td class="wrap-cell" v-else>{{ row.queue }} <small class="text-muted">{{ row.connection }}</small></td>
                        <td class="text-end text-muted table-fit">{{ formatNumber(row.count) }}</td>
                        <td class="text-end text-muted table-fit">{{ formatBytes(row.average) }}</td>
                        <td class="text-end table-fit">{{ formatBytes(row.max) }}</td>
                        <td class="text-end text-muted table-fit">{{ formatBytes(row.lifetime_max) }}</td>
                        <td class="text-end table-fit" :class="row.large ? 'text-danger' : 'text-muted'">{{ formatNumber(row.large) }}</td>
                        <td class="table-fit">
                            <div class="d-flex align-items-end" style="height: 20px; gap: 2px;">
                                <div v-for="bar in histogram(row)" :key="bar.label" class="bg-primary"
                                     :title="bar.label + ': ' + bar.count.toLocaleString()"
                                     :style="{width: '8px', height: Math.max(bar.share * 100, bar.count ? 10 : 2) + '%', opacity: bar.count ? 1 : 0.25}"></div>
                            </div>
                        </td>
                    </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card overflow-hidden mt-4" v-if="ready && payloads.enabled && payloads.large.length">
            <div class="card-header">
                <h2 class="h6 m-0">Recent Large Payloads <small class="text-muted">(over {{ formatBytes(payloads.warn_bytes) }})</small></h2>
            </div>

            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th>Job</th>
                        <th>Queue</th>
                        <th class="text-end table-fit">Size</th>
                        <th class="text-end table-fit">Pushed</th>
                    </tr>
                    </thead>

                    <tbody>
                    <tr v-for="payload in payloads.large" :key="payload.id + ':' + payload.at">
                        <td class="wrap-cell">
                            <router-link v-if="payload.id" :title="payload.job" :to="{ name: 'job-preview', params: { type: 'pending', jobId: payload.id } }">{{ jobBaseName(payload.job) }}</router-link>
                            <span v-else :title="payload.job">{{ jobBaseName(payload.job) }}</span>
                        </td>
                        <td class="text-muted">{{ payload.queue }} <small>{{ payload.connection }}</small></td>
                        <td class="text-end table-fit">{{ formatBytes(payload.bytes) }}</td>
                        <td class="text-end text-muted table-fit">{{ readableTimestamp(payload.at) }}</td>
                    </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card overflow-hidden mt-4" v-if="ready && redis.enabled && redis.queues.length">
            <div class="card-header">
                <h2 class="h6 m-0">Largest Queues</h2>
            </div>

            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th>Queue</th>
                        <th class="text-end table-fit">Pending</th>
                        <th class="text-end table-fit">Delayed</th>
                        <th class="text-end table-fit">Reserved</th>
                        <th class="text-end table-fit">Total</th>
                    </tr>
                    </thead>

                    <tbody>
                    <tr v-for="queue in redis.queues" :key="queue.connection + ':' + queue.queue">
                        <td class="wrap-cell">
                            {{ queue.queue }} <small class="text-muted">{{ queue.connection }}</small>
                            <small class="text-muted d-block" v-if="!queue.available">{{ queue.unavailable }}</small>
                        </td>
                        <td class="text-end text-muted table-fit">{{ formatBytes(queue.ready_bytes) }}</td>
                        <td class="text-end text-muted table-fit">{{ formatBytes(queue.delayed_bytes) }}</td>
                        <td class="text-end text-muted table-fit">{{ formatBytes(queue.reserved_bytes) }}</td>
                        <td class="text-end table-fit">{{ formatBytes(queue.bytes) }}</td>
                    </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>
