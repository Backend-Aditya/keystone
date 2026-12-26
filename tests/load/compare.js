// Sends the same load to two servers at once. Each client alternates between them, so that whatever else the machine
// does slows down both. Run it with compare.sh.
import { read } from './tenant-reads.js';

const LIMIT_RATIO = 1.2;
const LIMIT_MS = 5;

export const options = {
    scenarios: {
        warmUp: {
            executor: 'constant-vus',
            vus: 8,
            duration: '10s',
            gracefulStop: '0s',
        },
        measured: {
            executor: 'constant-vus',
            vus: 8,
            startTime: '11s',
            duration: __ENV.DURATION || '45s',
        },
    },
    // Without a threshold, k6 does not report the numbers of a side on its own. compare.sh reads the verdict instead.
    thresholds: Object.fromEntries(
        ['before', 'after'].flatMap((side) => [
            [`http_req_duration{scenario:measured,side:${side}}`, ['max>=0']],
            [`checks{scenario:measured,side:${side}}`, ['rate>=0']],
        ]),
    ),
    summaryTrendStats: ['p(50)', 'p(95)', 'count'],
};

export default function () {
    const sides = [
        ['before', __ENV.BEFORE_URL],
        ['after', __ENV.AFTER_URL],
    ];

    if (Math.random() < 0.5) {
        sides.reverse();
    }

    sides.forEach(([side, url]) => read(url, { side }));
}

export function handleSummary({ metrics }) {
    const [before, after] = ['before', 'after'].map((side) => ({
        ...metrics[`http_req_duration{scenario:measured,side:${side}}`].values,
        wrong: metrics[`checks{scenario:measured,side:${side}}`].values.fails,
    }));
    const row = (name, side) =>
        `| ${name} | ${side['p(50)'].toFixed(1)} ms | ${side['p(95)'].toFixed(1)} ms | ${side.count} | ${side.wrong} |`;
    const ratio = after['p(95)'] / before['p(95)'];
    const change = `${ratio < 1 ? '' : '+'}${Math.round((ratio - 1) * 100)}%`;
    let verdict = `OK: the p95 changed by ${change}.`;

    if (after.wrong > 0) {
        verdict = 'FAILED: requests failed or got a wrong answer.';
    } else if (
        ratio > LIMIT_RATIO &&
        after['p(95)'] - before['p(95)'] > LIMIT_MS
    ) {
        verdict = `FAILED: the p95 changed by ${change}. Over 20% and over ${LIMIT_MS} ms is too much.`;
    }

    return {
        stdout: [
            '| | Median | p95 | Requests | Wrong |',
            '|---|---|---|---|---|',
            row('Before', before),
            row('After', after),
            '',
            verdict,
            '',
        ].join('\n'),
    };
}
