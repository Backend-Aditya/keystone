// Reads as many tenants as possible, with 16 clients that never pause. See "Performance" in the README.
import http from 'k6/http';
import { check } from 'k6';
import { SharedArray } from 'k6/data';

const tenants = new SharedArray('tenants', () =>
    JSON.parse(open('./tenants.json')),
);
const paths = [
    '',
    '/workspaces',
    '/workspaces?page[size]=10',
    '/activity?page[size]=10',
];

export const options = {
    scenarios: {
        warmUp: {
            executor: 'constant-vus',
            vus: 16,
            duration: '6s',
            gracefulStop: '0s',
        },
        measured: {
            executor: 'constant-vus',
            vus: 16,
            startTime: '7s',
            duration: __ENV.DURATION || '20s',
        },
    },
    thresholds: {
        'http_req_failed{scenario:measured}': ['rate==0'],
        'checks{scenario:measured}': ['rate==1'],
        'http_req_duration{scenario:measured}': ['max>=0'],
        'http_reqs{scenario:measured}': ['count>0'],
    },
    summaryTrendStats: ['p(50)', 'p(95)', 'p(99)', 'max'],
};

export default function () {
    read(__ENV.BASE_URL);
}

export function read(baseUrl, tags = {}) {
    const tenant = tenants[Math.floor(Math.random() * tenants.length)];
    const path = paths[Math.floor(Math.random() * paths.length)];
    const response = http.get(`${baseUrl}/api/v1/tenants/${tenant.id}${path}`, {
        headers: {
            Authorization: `Bearer ${tenant.token}`,
            Accept: 'application/vnd.api+json',
        },
        tags: { name: path || '/', ...tags },
    });

    check(
        response,
        {
            'answers the right tenant': (r) =>
                r.status === 200 &&
                (path !== '' || r.json('data.id') === tenant.id),
        },
        tags,
    );
}

export function handleSummary({ metrics }) {
    const time = metrics['http_req_duration{scenario:measured}'].values;
    const requests = metrics['http_reqs{scenario:measured}'].values.count;
    const seconds = parseInt(__ENV.DURATION || '20s', 10);

    return {
        stdout: `${JSON.stringify({
            requests,
            perSecond: Math.round(requests / seconds),
            p50: +time['p(50)'].toFixed(1),
            p95: +time['p(95)'].toFixed(1),
            p99: +time['p(99)'].toFixed(1),
            failed: metrics['http_req_failed{scenario:measured}'].values.passes,
            wrong: metrics['checks{scenario:measured}'].values.fails,
        })}\n`,
    };
}
