import { test } from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';

const compiled = await build({ entryPoints: ['frontend/shared/api.ts'], bundle: true, write: false, format: 'esm' });
const { createApi, intentKey, ApiError } = await import('data:text/javascript;base64,' + Buffer.from(compiled.outputFiles[0].text).toString('base64'));
globalThis.location = new URL('https://example.test/wordpress/');

test('UUIDv7 encodes the current millisecond timestamp and version', () => {
  const timestamp = 1796385600123;
  const key = intentKey(timestamp);
  assert.match(key, /^[\da-f]{8}-[\da-f]{4}-7[\da-f]{3}-[89ab][\da-f]{3}-[\da-f]{12}$/);
  assert.equal(Number.parseInt(key.replaceAll('-', '').slice(0, 12), 16), timestamp);
  assert.notEqual(key, intentKey(timestamp));
});

test('plain permalinks preserve independent query sources and omit guest credentials', async (context) => {
  const fetch = context.mock.method(globalThis, 'fetch', async () => Response.json({ items: [] }));
  const api = createApi({ root: 'https://example.test/wordpress/?rest_route=%2Fappointbridge%2Fv1%2F' });
  await api('/staff', { query: { service_id: '2' } });
  const [[url, request]] = fetch.mock.calls.map((call) => call.arguments);
  assert.equal(url.searchParams.get('rest_route'), '/appointbridge/v1/staff');
  assert.equal(url.searchParams.get('service_id'), '2');
  assert.equal(request.credentials, 'omit');
  assert.equal(request.headers.get('X-WP-Nonce'), null);
});

test('management calls separate nonce, idempotency key and exact body', async (context) => {
  const fetch = context.mock.method(globalThis, 'fetch', async () => Response.json(
    { code: 'appointbridge_outcome_unknown', message: 'Try the original key.' },
    { status: 503, headers: { 'Retry-After': '5' } },
  ));
  const api = createApi({ root: 'https://example.test/wp-json/appointbridge/v1/', nonce: 'fixture' });
  const options = { method: 'POST', key: intentKey(), body: { service_id: '1' } };
  for (let retry = 0; retry < 2; retry++) {
    await assert.rejects(api('/admin/bookings', options), (error) =>
      error instanceof ApiError && error.code === 'appointbridge_outcome_unknown' && error.retryAfter === 5);
  }
  const requests = fetch.mock.calls.map((call) => call.arguments[1]);
  assert.deepEqual(requests.map((item) => item.body), [JSON.stringify(options.body), JSON.stringify(options.body)]);
  assert.deepEqual(requests.map((item) => item.headers.get('Idempotency-Key')), [options.key, options.key]);
  assert.equal(requests[0].headers.get('X-WP-Nonce'), 'fixture');
});

test('credentials cannot be sent to an unrelated REST root', async () => {
  const api = createApi({ root: 'https://different.test/wp-json/appointbridge/v1', nonce: 'fixture' });
  await assert.rejects(api('/admin/bookings'), { code: 'configuration_error' });
});
