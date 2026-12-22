// Use disposable DDEV accounts. The test withdraws its own fixture after review.
const { test, expect } = require('@playwright/test');
const { EPA_MODEL_URL, EPA_SUBMITTER_LOGIN, EPA_REVIEWER_LOGIN } = process.env;
test.skip(!EPA_MODEL_URL || !EPA_SUBMITTER_LOGIN || !EPA_REVIEWER_LOGIN,
  'Supply a local model page and separate one-time DDEV login links.');

test('submit, review, publish and withdraw a private model', async ({ browser, request }) => {
  const origin = new URL(EPA_MODEL_URL).origin;
  expect(new URL(origin).hostname).toMatch(/\.ddev\.site$/);
  const library = origin + '/admin/content/3d-models';
  const title = 'Review fixture ' + Date.now();
  const triangle = Buffer.from('v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\n');
  async function login(link) {
    expect(new URL(link).origin).toEqual(origin);
    const page = await browser.newPage({ ignoreHTTPSErrors: true });
    await page.goto(link);
    const confirm = page.getByRole('button', { name: 'Log in', exact: true });
    if (await confirm.count()) await confirm.click();
    await page.goto(library);
    return page;
  }
  expect([403, 404]).toContain((await request.get(library)).status());
  const author = await login(EPA_SUBMITTER_LOGIN);
  const fields = { title, source: 'Browser test', units: 'mm', description: 'One triangular test face.' };
  for (const [key, value] of Object.entries(fields)) {
    await author.locator('[name="' + key + '"]').fill(value);
  }
  const upload = author.locator('input[type=file]');
  const submit = author.getByRole('button', { name: 'Submit for review' });
  await upload.setInputFiles({ name: 'bad.obj', mimeType: 'model/obj', buffer: Buffer.from('f 1 2 3\n') });
  await submit.press('Enter');
  await expect(author.getByText(/Check the mesh for incomplete/).first()).toBeVisible();
  await upload.setInputFiles({ name: 'triangle.obj', mimeType: 'model/obj', buffer: triangle });
  await submit.press('Enter');
  const row = author.getByRole('row').filter({ hasText: title });
  await expect(row).toContainText('In review');
  await expect(row.getByRole('button')).toHaveCount(0);
  const url = new URL(await row.getByRole('link').getAttribute('href'), origin).href;
  const denied = async () => expect([403, 404]).toContain((await request.get(url, { maxRedirects: 0 })).status());
  await denied();
  const reviewer = await login(EPA_REVIEWER_LOGIN);
  const action = (verb) => reviewer.getByRole('button', { name: verb + ' ' + title, exact: true });
  await action('Publish').press('Enter');
  await expect(action('Withdraw')).toBeVisible();
  try {
    const download = await request.get(url, { maxRedirects: 0 });
    expect(download.status()).toBe(200);
    expect(download.headers()['cache-control']).toContain('no-store');
    expect(download.headers()['content-disposition']).toContain('attachment');
    expect(await download.body()).toEqual(triangle);
  }
  finally {
    await action('Withdraw').press('Enter');
    await expect(action('Publish')).toBeVisible();
  }
  await denied();
  await author.close();
  await reviewer.close();
});
