<script type="text/ecmascript-6">
    import FailedTabs from './tabs.vue';
    import Sparkline from '@/components/Sparkline.vue';

    export default {
        components: {
            'failed-tabs': FailedTabs,
            'sparkline': Sparkline,
        },


        /**
         * The component's data.
         */
        data() {
            return {
                ready: false,
                disabled: false,
                groups: [],
                cursors: [null],
                page: 1,
                nextCursor: null,
                state: '',
                sort: 'last_seen',
                jobQuery: '',
                searchTimeout: null,
            };
        },


        /**
         * Prepare the component.
         */
        mounted() {
            document.title = "Horizon - Failure Groups";
        },


        /**
         * Watch these properties for changes.
         */
        watch: {
            state() {
                this.reload();
            },

            sort() {
                this.reload();
            },

            jobQuery() {
                clearTimeout(this.searchTimeout);

                this.searchTimeout = setTimeout(() => this.reload(), 500);
            },
        },


        methods: {
            /**
             * Load the groups of the current page.
             */
            loadGroups(refreshing = false) {
                if (!refreshing) {
                    this.ready = false;
                }

                const params = new URLSearchParams({ sort: this.sort });

                if (this.cursors[this.page - 1] !== null) params.set('cursor', this.cursors[this.page - 1]);
                if (this.state) params.set('state', this.state);
                if (this.jobQuery) params.set('job', this.jobQuery);

                this.$http.get(Horizon.basePath + '/api/failure-groups?' + params.toString())
                    .then(response => {
                        this.groups = response.data.groups;
                        this.nextCursor = response.data.next_cursor;
                        this.disabled = false;
                        this.ready = true;
                    })
                    .catch(error => {
                        this.disabled = error.response?.status === 404;
                        this.groups = [];
                        this.ready = true;

                        if (!this.disabled && !refreshing) {
                            this.showRequestError(error);
                        }
                    });
            },


            /**
             * Go back to the first page and load it.
             */
            reload() {
                this.page = 1;
                this.cursors = [null];

                this.loadGroups();
            },


            /**
             * Load the previous page.
             */
            previous() {
                this.page -= 1;

                this.loadGroups();
            },


            /**
             * Load the next page.
             */
            next() {
                this.cursors[this.page] = this.nextCursor;

                this.page += 1;

                this.loadGroups();
            },


            /**
             * Get the badge class of the given group's state.
             */
            stateBadge(group) {
                if (group.state === 'resolved') return 'badge-success';

                return group.regressed ? 'badge-danger' : 'badge-warning';
            },


            /**
             * Get the label of the given group's state.
             */
            stateLabel(group) {
                return group.state === 'open' && group.regressed ? 'Regressed' : this.upperFirst(group.state);
            },
        }
    }
</script>

<template>
    <div>
        <poll @poll="loadGroups(ready)" />

        <div class="card overflow-hidden">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h2 class="h6 m-0">Failed Jobs</h2>

                <div class="d-flex align-items-center">
                    <select class="form-select form-select-sm me-2" style="width: auto;" v-model="state" aria-label="Filter by state">
                        <option value="">All states</option>
                        <option value="open">Open</option>
                        <option value="resolved">Resolved</option>
                    </select>

                    <select class="form-select form-select-sm me-2" style="width: auto;" v-model="sort" aria-label="Sort the groups">
                        <option value="last_seen">Last seen</option>
                        <option value="count">Most failed</option>
                    </select>

                    <div class="form-control-with-icon" style="min-width: 14rem;">
                        <div class="icon-wrapper">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" class="icon">
                                <path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 100 11 5.5 5.5 0 000-11zM2 9a7 7 0 1112.452 4.391l3.328 3.329a.75.75 0 11-1.06 1.06l-3.329-3.328A7 7 0 012 9z" clip-rule="evenodd" />
                            </svg>
                        </div>

                        <input type="text" class="form-control w-100" v-model="jobQuery" placeholder="Search Jobs" aria-label="Search by job name">
                    </div>
                </div>
            </div>

            <failed-tabs />

            <div v-if="!ready" class="d-flex align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" class="icon spin me-2 fill-text-color">
                    <path d="M12 10a2 2 0 0 1-3.41 1.41A2 2 0 0 1 10 8V0a9.97 9.97 0 0 1 10 10h-8zm7.9 1.41A10 10 0 1 1 8.59.1v2.03a8 8 0 1 0 9.29 9.29h2.02zm-4.07 0a6 6 0 1 1-7.25-7.25v2.1a3.99 3.99 0 0 0-1.4 6.57 4 4 0 0 0 6.56-1.42h2.1z"></path>
                </svg>

                <span>Loading...</span>
            </div>

            <div v-if="ready && groups.length == 0" class="d-flex flex-column align-items-center justify-content-center card-bg-secondary p-5 bottom-radius">
                <span v-if="disabled">Failure groups are turned off.</span>
                <span v-else-if="state || jobQuery">There aren't any failure groups matching your filters.</span>
                <span v-else>There aren't any failure groups.</span>
            </div>

            <div class="table-responsive" v-if="ready && groups.length > 0">
                <table class="table table-hover mb-0">
                    <thead>
                    <tr>
                        <th class="text-end">Count</th>
                        <th>Job</th>
                        <th>Last 24 Hours</th>
                        <th>Last Seen</th>
                        <th>State</th>
                    </tr>
                    </thead>

                    <tbody>
                    <tr v-for="group in groups" :key="group.fingerprint">
                        <td class="table-fit text-end fw-bold">{{ group.count }}</td>

                        <td class="wrap-cell">
                            <span :title="group.job">{{ jobBaseName(group.job) }}</span>
                            <small class="ms-1 text-muted">{{ jobBaseName(group.exception) }}</small>

                            <small class="d-block text-muted text-break" :title="group.message">
                                {{ group.message.length > 160 ? group.message.slice(0, 160) + '…' : group.message }}
                            </small>

                            <small class="text-muted">Queues: {{ group.queues.join(', ') }}</small>
                        </td>

                        <td class="table-fit">
                            <sparkline :counts="group.sparkline" />
                        </td>

                        <td class="table-fit text-muted">
                            {{ readableTimestamp(group.last_seen) }}
                            <small class="d-block">First: {{ readableTimestamp(group.first_seen) }}</small>
                        </td>

                        <td class="table-fit">
                            <span class="badge badge-sm" :class="stateBadge(group)">{{ stateLabel(group) }}</span>
                        </td>
                    </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="ready && groups.length" class="p-3 d-flex justify-content-between border-top">
                <button @click="previous" class="btn btn-secondary btn-sm" :disabled="page == 1">Previous</button>
                <button @click="next" class="btn btn-secondary btn-sm" :disabled="nextCursor === null">Next</button>
            </div>
        </div>
    </div>
</template>
