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
         * Summarize the given job arguments as "key: value" pairs.
         */
        argumentsSummary(args, limit = 4) {
            if (!args || typeof args !== 'object') return '';

            const entries = Object.entries(args).filter(([key]) => key !== '__truncated' && key !== '...');

            const summary = entries.slice(0, limit)
                .map(([key, value]) => key + ': ' + this.argumentValueSummary(value))
                .join(', ');

            return entries.length > limit ? summary + ', …' : summary;
        },

        /**
         * Summarize a single job argument value.
         */
        argumentValueSummary(value) {
            if (value && typeof value === 'object') {
                if (typeof value.class === 'string' && 'key' in value && Object.keys(value).length === 2) {
                    return this.jobBaseName(value.class) + ':' + value.key;
                }

                return Array.isArray(value) ? '[' + value.length + ' items]' : '{…}';
            }

            const string = String(value);

            return string.length > 40 ? string.slice(0, 40) + '…' : string;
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
