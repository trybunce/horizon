<script type="text/ecmascript-6">
    import { Modal } from 'bootstrap';

    export default {
        props: {
            queue: {
                type: String,
                required: true,
            },

            connection: {
                type: String,
                required: true,
            },
        },

        emits: ['moved'],

        /**
         * The component's data.
         */
        data() {
            return {
                modal: null,
                targets: null,
                target: '',
                toConnection: this.connection,
                source: 'ready',
                name: '',
                limit: 1000,
                preview: null,
                busy: false,
                error: null,
            };
        },


        /**
         * Clean up the component.
         */
        beforeUnmount() {
            if (this.modal) {
                this.modal.dispose();
            }
        },


        computed: {
            /**
             * The Redis connections jobs may be moved to.
             */
            connections() {
                return this.targets ? this.targets.connections : [this.connection];
            },


            /**
             * The queues of the target connection that supervisors work, other than the current queue.
             */
            queueOptions() {
                return (this.targets ? this.targets.queues : [])
                    .filter(option => option.connection === this.toConnection)
                    .filter(option => option.queue !== this.queue || option.connection !== this.connection)
                    .map(option => option.queue);
            },


            /**
             * The move as it is sent to the API.
             */
            move() {
                return {
                    to_queue: this.target.trim(),
                    to_connection: this.toConnection,
                    source: this.source,
                    name: this.name.trim() || null,
                    limit: this.limit,
                };
            },
        },


        watch: {
            /**
             * Forget the preview whenever the move changes, so only a previewed move can be confirmed.
             */
            move() {
                this.preview = null;
                this.error = null;
            },
        },


        methods: {
            /**
             * Open the dialog, filtering the jobs by the given search.
             */
            open(search = '') {
                this.target = '';
                this.toConnection = this.connection;
                this.name = search || '';
                this.preview = null;
                this.error = null;

                this.modal = Modal.getOrCreateInstance(this.$refs.modal, { backdrop: 'static' });
                this.modal.show();

                if (!this.targets) {
                    this.$http.get(Horizon.basePath + '/api/queues/move-targets')
                        .then(response => {
                            this.targets = response.data;
                        })
                        .catch(() => {
                            this.targets = { connections: [this.connection], queues: [] };
                        });
                }
            },


            /**
             * Close the dialog.
             */
            close() {
                if (this.modal) {
                    this.modal.hide();
                }
            },


            /**
             * Count the jobs the move would move, with a few of them.
             */
            loadPreview() {
                this.send({ ...this.move, dry_run: true }, data => {
                    this.preview = data;
                });
            },


            /**
             * Move the previewed jobs.
             */
            confirm() {
                this.send(this.move, data => {
                    this.close();

                    this.$emit('moved', { ...data, to_queue: this.move.to_queue, to_connection: this.toConnection });
                });
            },


            /**
             * Send the given move to the API and pass the response data to the callback.
             */
            send(move, callback) {
                this.busy = true;
                this.error = null;

                this.$http.post(Horizon.basePath + '/api/queues/' + encodeURIComponent(this.connection) + '/' + encodeURIComponent(this.queue) + '/move', move)
                    .then(response => callback(response.data))
                    .catch(error => {
                        this.error = error.response?.data?.message || 'Something went wrong. Please try again.';
                    })
                    .finally(() => {
                        this.busy = false;
                    });
            },
        },
    }
</script>

<template>
    <div class="modal" ref="modal" tabindex="-1" role="dialog" aria-labelledby="moveJobsModalLabel" aria-hidden="true">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header" id="moveJobsModalLabel">Move jobs from "{{ queue }}"</div>

                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label" for="moveJobsTarget">Target queue</label>
                        <input type="text" class="form-control" id="moveJobsTarget" list="moveJobsTargets" v-model="target" placeholder="low" autocomplete="off">

                        <datalist id="moveJobsTargets">
                            <option v-for="option in queueOptions" :key="option" :value="option"></option>
                        </datalist>
                    </div>

                    <div class="mb-3" v-if="connections.length > 1">
                        <label class="form-label" for="moveJobsConnection">Target connection</label>
                        <select class="form-select" id="moveJobsConnection" v-model="toConnection">
                            <option v-for="name in connections" :key="name" :value="name">{{ name }}</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="moveJobsSource">Jobs</label>
                        <select class="form-select" id="moveJobsSource" v-model="source">
                            <option value="ready">Pending jobs</option>
                            <option value="delayed">Scheduled jobs and retries</option>
                            <option value="both">Pending jobs, then scheduled jobs and retries</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="moveJobsName">Only jobs matching</label>
                        <input type="text" class="form-control" id="moveJobsName" v-model="name" placeholder="SendInvoice checkout_id: 3" title="Search by class name, argument name or value, or key: value">
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="moveJobsLimit">At most</label>
                        <input type="number" class="form-control" id="moveJobsLimit" v-model.number="limit" min="1" max="10000">
                    </div>

                    <div v-if="preview" class="card-bg-secondary rounded p-3">
                        <div>{{ preview.moved }} {{ preview.moved === 1 ? 'job' : 'jobs' }} will be moved to "{{ move.to_queue }}".</div>

                        <ul v-if="preview.sample.length" class="list-unstyled small text-muted mt-2 mb-0">
                            <li v-for="job in preview.sample" :key="job.id">
                                {{ job.name ? jobBaseName(job.name) : job.id }} <span class="text-secondary">({{ job.source === 'delayed' ? 'scheduled' : 'pending' }})</span>
                            </li>
                            <li v-if="preview.moved > preview.sample.length">and {{ preview.moved - preview.sample.length }} more</li>
                        </ul>

                        <div v-if="preview.unserved" class="text-warning small mt-2">
                            No supervisor works the "{{ move.to_queue }}" queue, so the moved jobs wait there until one does.
                        </div>
                    </div>

                    <div v-if="error" class="text-danger small mt-3">{{ error }}</div>
                </div>

                <div class="modal-footer justify-content-start flex-row-reverse">
                    <button v-if="preview" class="btn btn-primary" :disabled="busy || !preview.moved" @click="confirm">
                        Move {{ preview.moved }} {{ preview.moved === 1 ? 'job' : 'jobs' }}
                    </button>

                    <button v-else class="btn btn-primary" :disabled="busy || !move.to_queue" @click="loadPreview">
                        Preview
                    </button>

                    <button class="btn" :disabled="busy" @click="close">Cancel</button>
                </div>
            </div>
        </div>
    </div>
</template>
