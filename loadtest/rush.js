// The registration rush (NFR-4 to NFR-6): every runner arrives once, looks at
// the event and asks for a spot. "make loadtest" runs it.
import http from 'k6/http';
import exec from 'k6/execution';
import { SharedArray } from 'k6/data';
import { Counter } from 'k6/metrics';

const RUNNERS = Number(__ENV.RUNNERS || 5000);
const SPOTS = Number(__ENV.SPOTS || 500);
const ARRIVAL_SECONDS = Number(__ENV.ARRIVAL_SECONDS || 60);
const BASE_URL = __ENV.BASE_URL || 'http://nginx';

// Every virtual user runs this file. SharedArray reads the file once and shares
// the result instead of giving each of them a copy.
const cookies = new SharedArray('cookies', () => JSON.parse(open('./sessions.json')).cookies);
const target = new SharedArray('target', () => {
  const { eventId, distanceId } = JSON.parse(open('./sessions.json'));
  return [{ eventId, distanceId }];
});

const holdsCreated = new Counter('holds_created');
const soldOut = new Counter('sold_out');

// 409 "sold out" is a normal answer, not a failed request.
http.setResponseCallback(http.expectedStatuses(200, 201, 409));

export const options = {
  scenarios: {
    rush: {
      // Runners arrive at a fixed rate, however slowly the app answers.
      executor: 'constant-arrival-rate',
      rate: RUNNERS,
      timeUnit: `${ARRIVAL_SECONDS}s`,
      duration: `${ARRIVAL_SECONDS}s`,
      // One virtual user per runner, all created before the rush: k6 can't create
      // them fast enough during a short one, and would leave runners out.
      preAllocatedVUs: RUNNERS,
      maxVUs: RUNNERS,
    },
  },
  thresholds: {
    'http_req_duration{name:event}': ['p(95)<1000'],
    'http_req_duration{name:hold}': ['p(95)<1000'],
    http_req_failed: ['rate<0.01'],
    holds_created: [`count==${Math.min(RUNNERS, SPOTS)}`],
    // Everyone else must be told "sold out": a 409 for another reason doesn't count.
    sold_out: [`count>=${Math.max(RUNNERS - SPOTS, 0)}`],
    dropped_iterations: ['count==0'],
  },
};

// Both run once, around the rush; run.sh uses the times.
export function setup() {
  console.log(`rush-start ${Date.now()}`);
}

export function teardown() {
  console.log(`rush-end ${Date.now()}`);
}

export default function () {
  // The modulo: k6 can start one iteration more than RUNNERS.
  const cookie = cookies[exec.scenario.iterationInTest % cookies.length];
  const { eventId, distanceId } = target[0];

  http.get(`${BASE_URL}/events/${eventId}`, { headers: { Cookie: cookie }, tags: { name: 'event' } });

  const hold = http.post(`${BASE_URL}/holds`, JSON.stringify({ distanceId }), {
    headers: { Cookie: cookie, 'Content-Type': 'application/json' },
    tags: { name: 'hold' },
  });

  if (hold.status === 201) {
    holdsCreated.add(1);
  } else if (hold.status === 409 && hold.json('error') === 'sold_out') {
    soldOut.add(1);
  }
}
