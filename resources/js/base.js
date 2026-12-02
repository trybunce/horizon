import moment from 'moment-timezone';

const LOCALSTORAGE_AUTOLOAD_KEY = 'horizonAutoLoadsNewEntries';

export default {
    computed: {
        Horizon() {
            return Horizon;
        },
    },

    methods: {
        /**
         * Format the given date with respect to timezone.
         */
        formatDate(unixTime) {
            return moment(unixTime * 1000).add(new Date().getTimezoneOffset() / 60);
        },

        /**
         * Format the given date with respect to timezone.
         */
        formatDateIso(date) {
            return moment(date).add(new Date().getTimezoneOffset() / 60);
        },

        /**
         * Extract the job base name.
         */
        jobBaseName(name) {
            if (!name.includes('\\')) return name;

            var parts = name.split('\\');

            return parts[parts.length - 1];
        },

        /**
         * Autoload new entries in listing screens.
         */
        autoLoadNewEntries() {
            this.autoLoadsNewEntries = !this.autoLoadsNewEntries;
            localStorage[LOCALSTORAGE_AUTOLOAD_KEY] = Number(this.autoLoadsNewEntries);
        },

        /**
         * Convert to human readable timestamp.
         */
        readableTimestamp(timestamp) {
            return this.formatDate(timestamp).format('YYYY-MM-DD HH:mm:ss');
        },

        /**
         * Format the given number of bytes, such as "12.5 MB". Negative values keep their sign.
         */
        formatBytes(bytes) {
            if (bytes === null || bytes === undefined) return '-';

            const units = ['B', 'KB', 'MB', 'GB', 'TB'];
            let value = Math.abs(bytes);
            let unit = 0;

            while (value >= 1024 && unit < units.length - 1) {
                value /= 1024;
                unit++;
            }

            return `${bytes < 0 ? '-' : ''}${unit === 0 ? value : value.toFixed(1)} ${units[unit]}`;
        },

        /**
         * Uppercase the first character of the string.
         */
        upperFirst(string) {
            return string.charAt(0).toUpperCase() + string.slice(1);
        },

        /**
         * Ask for confirmation before running the given callback.
         */
        confirmAction(message, callback) {
            this.$root.alert.type = 'confirmation';
            this.$root.alert.autoClose = 0;
            this.$root.alert.message = message;
            this.$root.alert.confirmationProceed = callback;
        },

        /**
         * Show the given message in an alert.
         */
        showAlert(type, message) {
            this.$root.alert.type = type;
            this.$root.alert.autoClose = type === 'success' ? 3000 : 0;
            this.$root.alert.message = message;
        },

        /**
         * Show the error message of a failed request.
         */
        showRequestError(error) {
            this.showAlert('error', error.response?.data?.message || 'Something went wrong. Please try again.');
        },

        /**
         * Group array entries by a given key.
         */
        groupBy(array, key) {
            return array.reduce(
                (grouped, entry) => ({
                    ...grouped,
                    [entry[key]]: [...(grouped[entry[key]] || []), entry],
                }),
                {}
            );
        },
    },
};
