// Abandoned checkouts (AT-3). abandon-test.sh runs this file twice, with PHASE=hold and then
// PHASE=take.
//
// hold: as many runners as there are spots take one each, and only some of them pay.
// take: other runners keep asking for a spot until they get one or the time is up.
import http from 'k6/http';
import { sleep } from 'k6';
import exec from 'k6/execution';
import { SharedArray } from 'k6/data';
import { Counter } from 'k6/metrics';

const PHASE = __ENV.PHASE;
const SPOTS = Number(__ENV.SPOTS || 500);
const ABANDONERS = Number(__ENV.ABANDONERS || 200);
const TAKE_SECONDS = Number(__ENV.TAKE_SECONDS || 75);
const BASE_URL = __ENV.BASE_URL || 'http://nginx';
const PAYERS = SPOTS - ABANDONERS;

const cookies = new SharedArray('cookies', () => JSON.parse(open('./sessions.json')).cookies);
const target = new SharedArray('target', () => [{ distanceId: JSON.parse(open('./sessions.json')).distanceId }]);

const holdsCreated = new Counter('holds_created');
const soldOut = new Counter('sold_out');
const paymentsConfirmed = new Counter('payments_confirmed');

// 409 "sold out" is a normal answer, not a failed request.
http.setResponseCallback(http.expectedStatuses(200, 201, 409));

const phases = {
  hold: {
    scenario: { executor: 'shared-iterations', vus: 50, iterations: SPOTS, maxDuration: '5m' },
    thresholds: {
      holds_created: [`count==${SPOTS}`],
      payments_confirmed: [`count==${PAYERS}`],
    },
  },
  take: {
    // One runner each for the spots that have a holder, so that many more runners want the
    // abandoned spots than there are.
    scenario: {
      executor: 'per-vu-iterations',
      vus: SPOTS,
      iterations: 1,
      maxDuration: `${TAKE_SECONDS}s`,
      gracefulStop: '0s',
    },
    thresholds: {
      holds_created: [`count==${ABANDONERS}`],
      // Shows that they were asking while the spots were still held.
      sold_out: [`count>=${SPOTS}`],
    },
  },
};

export const options = {
  scenarios: { [PHASE]: phases[PHASE].scenario },
  thresholds: { ...phases[PHASE].thresholds, http_req_failed: ['rate<0.01'] },
};

export default function () {
  if (PHASE === 'hold') {
    holdAndMaybePay(exec.scenario.iterationInTest);
  } else {
    // The runners after the first SPOTS of them: none of these holds anything yet.
    keepAsking(cookies[SPOTS + ((exec.vu.idInTest - 1) % SPOTS)]);
  }
}

function hold(cookie) {
  return http.post(`${BASE_URL}/holds`, JSON.stringify({ distanceId: target[0].distanceId }), {
    headers: { Cookie: cookie, 'Content-Type': 'application/json' },
    tags: { name: 'hold' },
  });
}

function holdAndMaybePay(runner) {
  const cookie = cookies[runner];
  const held = hold(cookie);
  if (held.status !== 201) {
    return;
  }
  holdsCreated.add(1);
  if (runner >= PAYERS) {
    // Walks away without paying.
    return;
  }

  const payment = http.post(
    `${BASE_URL}/orders/${held.json('orderId')}/payments`,
    JSON.stringify({
      participant: {
        name: `Runner ${runner}`,
        birthDate: '1990-05-17',
        emergencyContact: { name: 'Load Test', phone: '555-0100' },
      },
      waiverAccepted: true,
      paymentToken: 'tok_ok',
    }),
    {
      headers: { Cookie: cookie, 'Content-Type': 'application/json', 'Idempotency-Key': `abandontest-payment-${runner}` },
      tags: { name: 'payment' },
      responseCallback: http.expectedStatuses(200),
    },
  );
  if (payment.status === 200) {
    paymentsConfirmed.add(1);
  }
}

function keepAsking(cookie) {
  // k6 stops the loop when the scenario's time is up.
  for (;;) {
    const answer = hold(cookie);
    if (answer.status === 201) {
      holdsCreated.add(1);
      return;
    }
    if (answer.status === 409 && answer.json('error') === 'sold_out') {
      soldOut.add(1);
    }
    // Between 1 and 2 seconds, so that they don't all ask at the same moment.
    sleep(1 + Math.random());
  }
}
