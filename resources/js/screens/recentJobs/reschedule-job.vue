<script type="text/ecmascript-6">
    import { Modal } from 'bootstrap';
    import moment from 'moment-timezone';

    export default {
        emits: ['rescheduled'],

        /**
         * The component's data.
         */
        data() {
            return {
                modal: null,
                job: null,
                when: '',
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
             * Determine if the chosen time has passed, so the job runs right away.
             */
            runsNow() {
                const when = moment(this.when, 'YYYY-MM-DDTHH:mm', true);

                return when.isValid() && when.isSameOrBefore(moment());
            },
        },


        methods: {
            /**
             * Open the dialog for the given delayed job, starting from the time it runs at.
             */
            open(job) {
                const availableAt = parseInt(job.available_at);

                this.job = job;
                this.error = null;
                this.when = (availableAt > 0 ? moment.unix(availableAt) : moment().add(1, 'hour')).format('YYYY-MM-DDTHH:mm');

                this.modal = Modal.getOrCreateInstance(this.$refs.modal, { backdrop: 'static' });
                this.modal.show();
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
             * Reschedule the job to the chosen time.
             */
            reschedule() {
                const when = moment(this.when, 'YYYY-MM-DDTHH:mm', true);

                if (!when.isValid()) {
                    this.error = 'Choose the date and time the job should run at.';

                    return;
                }

                this.busy = true;
                this.error = null;

                this.$http.post(Horizon.basePath + '/api/jobs/' + encodeURIComponent(this.job.id) + '/reschedule', { available_at: when.toISOString() })
                    .then(response => {
                        this.close();

                        this.$emit('rescheduled', this.job, response.data);
                    })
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
    <div class="modal" ref="modal" tabindex="-1" role="dialog" aria-labelledby="rescheduleJobModalLabel" aria-hidden="true">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header" id="rescheduleJobModalLabel">
                    Reschedule {{ job && job.name ? jobBaseName(job.name) : 'job' }}
                </div>

                <div class="modal-body">
                    <label class="form-label" for="rescheduleJobWhen">Run at</label>
                    <input type="datetime-local" class="form-control" id="rescheduleJobWhen" v-model="when" @keyup.enter="reschedule">

                    <div class="form-text">In your browser's time zone.</div>

                    <div v-if="runsNow" class="text-warning small mt-2">This time has passed, so the job will run right away.</div>

                    <div v-if="error" class="text-danger small mt-2">{{ error }}</div>
                </div>

                <div class="modal-footer justify-content-start flex-row-reverse">
                    <button class="btn btn-primary" :disabled="busy || !when" @click="reschedule">
                        {{ runsNow ? 'Run Now' : 'Reschedule' }}
                    </button>

                    <button class="btn" :disabled="busy" @click="close">Cancel</button>
                </div>
            </div>
        </div>
    </div>
</template>
