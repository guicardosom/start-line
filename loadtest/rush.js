// The registration rush (NFR-4 to NFR-6): every runner arrives once, looks at
// the event and asks for a spot. With PAY=1, those who get one then pay for it (AT-1).
// "make loadtest" and "make crashtest" run it.
import http from 'k6/http';
import { sleep } from 'k6';
import exec from 'k6/execution';
import { SharedArray } from 'k6/data';
import { Counter, Trend } from 'k6/metrics';

const RUNNERS = Number(__ENV.RUNNERS || 5000);
const SPOTS = Number(__ENV.SPOTS || 500);
const ARRIVAL_SECONDS = Number(__ENV.ARRIVAL_SECONDS || 60);
const PAY = __ENV.PAY === '1';
// A payment token, or several separated by commas, each used equally often. Repeat one to
// give it a larger share.
const TOKENS = (__ENV.TOKEN || 'tok_ok').split(',');
// A winner fills in the form for a random time up to this.
const THINK_SECONDS = Number(__ENV.THINK_SECONDS || 30);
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
const paymentsConfirmed = new Counter('payments_confirmed');
const paymentsPending = new Counter('payments_pending');
// A metric of its own, because k6 prints a tagged request time only if it has a threshold,
// and payments don't always have one. "true" formats the values as times.
const paymentDuration = new Trend('payment_duration', true);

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
      // k6 stops runners who are still busy this long after the last arrival. Those who are
      // about to pay need their thinking time, and then the payment may have to queue.
      gracefulStop: PAY ? `${THINK_SECONDS + 90}s` : '30s',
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

// NFR-17 is about runners who take up to 30 seconds over the form. With less, the payments
// arrive closer together, and it doesn't apply.
if (PAY && THINK_SECONDS >= 30) {
  options.thresholds.payment_duration = ['max<10000'];
}

// Both run once, around the rush; run.sh uses the times.
export function setup() {
  console.log(`rush-start ${Date.now()}`);
}

export function teardown() {
  console.log(`rush-end ${Date.now()}`);
}

export default function () {
  const runner = exec.scenario.iterationInTest;
  // The modulo: k6 can start one iteration more than RUNNERS.
  const cookie = cookies[runner % cookies.length];
  const { eventId, distanceId } = target[0];

  http.get(`${BASE_URL}/events/${eventId}`, { headers: { Cookie: cookie }, tags: { name: 'event' } });

  const hold = http.post(`${BASE_URL}/holds`, JSON.stringify({ distanceId }), {
    headers: { Cookie: cookie, 'Content-Type': 'application/json' },
    tags: { name: 'hold' },
  });

  if (hold.status === 201) {
    holdsCreated.add(1);
    if (PAY) {
      sleep(Math.random() * THINK_SECONDS);
      pay(cookie, hold.json('orderId'), runner);
    }
  } else if (hold.status === 409 && hold.json('error') === 'sold_out') {
    soldOut.add(1);
  }
}

function pay(cookie, orderId, runner) {
  const payment = http.post(
    `${BASE_URL}/orders/${orderId}/payments`,
    JSON.stringify({
      participant: {
        name: `Runner ${runner}`,
        birthDate: '1990-05-17',
        emergencyContact: { name: 'Load Test', phone: '555-0100' },
      },
      waiverAccepted: true,
      paymentToken: TOKENS[runner % TOKENS.length],
    }),
    {
      // Unique within a run, and every run starts with an empty database and stand-in.
      headers: { Cookie: cookie, 'Content-Type': 'application/json', 'Idempotency-Key': `loadtest-payment-${runner}` },
      tags: { name: 'payment' },
      // 202 means the result isn't known yet, which is a normal answer (D-19). Unlike for a
      // hold, a 409 would be a failure here.
      responseCallback: http.expectedStatuses(200, 202),
    },
  );
  paymentDuration.add(payment.timings.duration);

  if (payment.status === 200) {
    paymentsConfirmed.add(1);
  } else if (payment.status === 202) {
    paymentsPending.add(1);
  }
}
