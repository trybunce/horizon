<script type="text/ecmascript-6">
    import StackTrace from './Stacktrace.vue';

    export default {
        props: ['attempts'],

        components: {
            'stack-trace': StackTrace,
        },
    }
</script>

<template>
    <div class="card overflow-hidden mt-4" v-if="attempts && attempts.length">
        <div class="card-header d-flex align-items-center justify-content-between">
            <h2 class="h6 m-0">Previous Attempts</h2>
        </div>

        <div v-for="attempt in attempts.slice().reverse()" :key="attempt.attempt + '-' + attempt.at">
            <div class="card-body card-bg-secondary border-top">
                <div class="row mb-2">
                    <div class="col-md-2 text-muted">Attempt</div>
                    <div class="col">{{ attempt.attempt }}</div>
                </div>

                <div class="row mb-2">
                    <div class="col-md-2 text-muted">Type</div>
                    <div class="col">{{ upperFirst(attempt.type.replace(/_/g, ' ')) }}</div>
                </div>

                <div class="row mb-2">
                    <div class="col-md-2 text-muted">Failed At</div>
                    <div class="col">{{ readableTimestamp(attempt.at) }}</div>
                </div>

                <div class="row">
                    <div class="col-md-2 text-muted">Error</div>
                    <div class="col">{{ attempt.class }}: {{ attempt.message }}</div>
                </div>
            </div>

            <stack-trace v-if="attempt.trace" :trace="attempt.trace.split('\n')"></stack-trace>
        </div>
    </div>
</template>
