/**
 * The actions on a failure group, shared by the groups list and the group screen.
 *
 * Each action asks for confirmation first, then calls the given callback with the response data.
 */
export default {
    data() {
        return {
            busyGroups: [],
        };
    },

    methods: {
        /**
         * Determine if an action on the given group is running.
         */
        isBusy(group) {
            return this.busyGroups.includes(group.fingerprint);
        },

        /**
         * Retry the failed jobs of the given group that were not retried yet.
         */
        retryGroup(group, done = () => {}) {
            this.confirmAction(
                `Retry the failed jobs of ${this.jobBaseName(group.job)} that failed with ${this.jobBaseName(group.exception)}? Jobs that were retried before are skipped.`,
                () => this.groupRequest(group, 'post', '/retry', data => {
                    this.showAlert('success', `Retrying up to ${data.queued} failed jobs.`);

                    done(data);
                })
            );
        },

        /**
         * Forget the given group and every one of its failed jobs.
         */
        forgetGroup(group, done = () => {}) {
            this.confirmAction(
                `Forget the ${group.count} failed jobs of ${this.jobBaseName(group.job)} that failed with ${this.jobBaseName(group.exception)}? They are deleted from Horizon and the failed job store, which can not be undone.`,
                () => this.groupRequest(group, 'delete', '', data => {
                    this.showAlert('success', `Forgot ${data.forgotten} failed jobs.`);

                    done(data);
                })
            );
        },

        /**
         * Mark the given group as resolved, so it is reported again if it fails again.
         */
        resolveGroup(group, done = () => {}) {
            this.confirmAction(
                `Mark the failures of ${this.jobBaseName(group.job)} with ${this.jobBaseName(group.exception)} as resolved? The group reopens as a regression if it fails again.`,
                () => this.groupRequest(group, 'post', '/resolve', done)
            );
        },

        /**
         * Mark the given group as open again.
         */
        reopenGroup(group, done = () => {}) {
            this.confirmAction(
                `Reopen the failures of ${this.jobBaseName(group.job)} with ${this.jobBaseName(group.exception)}?`,
                () => this.groupRequest(group, 'delete', '/resolve', done)
            );
        },

        /**
         * Send a request about the given group, showing its error if it fails.
         */
        groupRequest(group, method, path, done) {
            if (this.isBusy(group)) {
                return;
            }

            this.busyGroups.push(group.fingerprint);

            this.$http[method](Horizon.basePath + '/api/failure-groups/' + group.fingerprint + path)
                .then(response => done(response.data))
                .catch(error => this.showRequestError(error))
                .finally(() => {
                    this.busyGroups = this.busyGroups.filter(fingerprint => fingerprint !== group.fingerprint);
                });
        },
    },
};
