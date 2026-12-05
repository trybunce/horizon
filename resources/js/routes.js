import dashboard from './screens/dashboard.vue';
import monitoring from './screens/monitoring/index.vue';
import monitoringTag from './screens/monitoring/tag.vue';
import monitoringTagJobs from './screens/monitoring/tag-jobs.vue';
import metrics from './screens/metrics/index.vue';
import metricsJobs from './screens/metrics/jobs.vue';
import metricsQueues from './screens/metrics/queues.vue';
import metricsPreview from './screens/metrics/preview.vue';
import redis from './screens/redis/index.vue';
import recentJobs from './screens/recentJobs/index.vue';
import recentJobsJob from './screens/recentJobs/job.vue';
import failedJobs from './screens/failedJobs/index.vue';
import failedJobsJob from './screens/failedJobs/job.vue';
import failedGroups from './screens/failedJobs/groups.vue';
import failedGroupsGroup from './screens/failedJobs/group.vue';
import batches from './screens/batches/index.vue';
import batchesPreview from './screens/batches/preview.vue';
import locks from './screens/locks/index.vue';
import alerts from './screens/alerts/index.vue';
import schedule from './screens/schedule/index.vue';

export default [
    { path: '/', redirect: '/dashboard' },

    {
        path: '/dashboard',
        name: 'dashboard',
        component: dashboard,
    },

    {
        path: '/monitoring',
        children: [
            {
                path: '',
                name: 'monitoring',
                component: monitoring,
            },
            {
                path: ':tag',
                component: monitoringTag,
                children: [
                    {
                        path: 'jobs',
                        name: 'monitoring-jobs',
                        component: monitoringTagJobs,
                        props: { type: 'jobs' },
                    },
                    {
                        path: 'failed',
                        name: 'monitoring-failed',
                        component: monitoringTagJobs,
                        props: { type: 'failed' },
                    },
                ],
            },
        ],
    },

    {
        path: '/metrics',
        redirect: '/metrics/jobs',
        children: [
            {
                path: 'jobs',
                component: metrics,
                children: [{ path: '', name: 'metrics-jobs', component: metricsJobs }],
            },
            {
                path: 'queues',
                component: metrics,
                children: [{ path: '', name: 'metrics-queues', component: metricsQueues }],
            },
            {
                path: ':type/:slug',
                name: 'metrics-preview',
                component: metricsPreview,
            },
        ],
    },

    {
        path: '/redis',
        name: 'redis',
        component: redis,
    },

    {
        path: '/jobs/:type',
        children: [
            {
                path: '',
                name: 'jobs',
                component: recentJobs,
            },
            {
                path: ':jobId',
                name: 'job-preview',
                component: recentJobsJob,
            },
        ],
    },

    {
        path: '/queues/:queue',
        redirect: to => ({ name: 'queue-jobs', params: { queue: to.params.queue, type: 'pending' } }),
    },

    {
        path: '/queues/:queue/:type',
        name: 'queue-jobs',
        component: recentJobs,
    },

    {
        path: '/failed',
        children: [
            {
                path: '',
                name: 'failed-jobs',
                component: failedJobs,
            },
            {
                path: 'groups',
                name: 'failed-groups',
                component: failedGroups,
            },
            {
                path: 'groups/:fingerprint',
                name: 'failed-groups-preview',
                component: failedGroupsGroup,
            },
            {
                path: ':jobId',
                name: 'failed-jobs-preview',
                component: failedJobsJob,
            },
        ],
    },

    {
        path: '/locks',
        name: 'locks',
        component: locks,
    },

    {
        path: '/alerts',
        name: 'alerts',
        component: alerts,
    },

    {
        path: '/schedule',
        name: 'schedule',
        component: schedule,
    },

    {
        path: '/batches',
        children: [
            {
                path: '',
                name: 'batches',
                component: batches,
            },
            {
                path: ':batchId',
                name: 'batches-preview',
                component: batchesPreview,
            },
        ],
    },
];
