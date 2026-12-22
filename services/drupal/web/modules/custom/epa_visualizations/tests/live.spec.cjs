// Opt in explicitly. This creates a real job using fixed test dimensions.
const { test, expect } = require('@playwright/test');
const { createHash } = require('node:crypto');

test('download a session-owned lower airway from EPA', async ({ playwright }) => {
  test.skip(!process.env.EPA_LIVE_ORIGIN, 'Set EPA_LIVE_ORIGIN on a local test site.');
  test.setTimeout(780000);
  const { origin, hostname, protocol } = new URL(process.env.EPA_LIVE_ORIGIN);
  expect(protocol).toBe('https:');
  expect(hostname).toMatch(/\.ddev\.site$/);
  const options = { baseURL: origin, ignoreHTTPSErrors: true, timeout: 150000 };
  const api = await playwright.request.newContext(options);
  const other = await playwright.request.newContext(options);
  const path = '/epa-visualizations/generate/';
  try {
    const token = await api.get('/session/token');
    expect(token.status()).toBe(200);
    const job = await api.post(path + 'create', {
      headers: { 'X-CSRF-Token': await token.text() },
      form: { h: '1.8', w: '70' },
    });
    expect(job.status()).toBe(200);
    const { sessionID: id } = await job.json();
    expect(id).toMatch(/^[a-f0-9]{64}$/);
    const params = { id };
    expect([403, 404]).toContain((await other.get(path + 'model', { params, maxRedirects: 0 })).status());
    await expect.poll(async () => {
      const poll = await api.get(path + 'status', { params });
      expect(poll.status()).toBe(200);
      return (await poll.json()).status;
    }, { intervals: [5000], timeout: 600000 }).toBe('Done');
    const result = await api.get(path + 'model', { params });
    expect(result.status(), 'EPA must return a complete STL for this job').toBe(200);
    expect(result.headers()['content-type']).toContain('model/stl');
    const bytes = await result.body();
    expect(bytes.length).toBeGreaterThan(0);
    console.log('STL bytes and SHA-256', bytes.length, createHash('sha256').update(bytes).digest('hex'));
  }
  finally {
    await Promise.all([api.dispose(), other.dispose()]);
  }
});
