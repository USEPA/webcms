// Set EPA_MODEL_URL to a published DDEV Page containing the model block.
// Only generation responses are fixtures; all rendering and anatomical assets are real.
const { test, expect } = require('@playwright/test');
test.skip(!process.env.EPA_MODEL_URL, 'Set EPA_MODEL_URL to a Drupal Page containing the block.');

test('keyboard editing, preview and binary STL downloads', async ({ page }) => {
  await page.goto(process.env.EPA_MODEL_URL);
  await exerciseModel(page);
});

test('invalid generated geometry is rejected and a retry succeeds', async ({ page }) => {
  let valid = false;
  await page.route('**/epa-visualizations/generate/**', (route) => {
    const path = new URL(route.request().url()).pathname;
    if (path.endsWith('model')) {
      return route.fulfill({
        contentType: 'model/stl',
        body: 'solid fixture\nfacet normal 0 0 1\nouter loop\nvertex 0 0 0\nvertex 1 0 0\nvertex ' +
          (valid ? '0 1 0' : '2 0 0') + '\nendloop\nendfacet\nendsolid fixture\n',
      });
    }
    return route.fulfill({
      json: path.endsWith('status') ? {status: 'Done'} : {sessionID: '0'.repeat(64)},
    });
  });
  await page.goto(process.env.EPA_MODEL_URL);
  const root = page.locator('.epa-respiratory').first();
  const part = (name) => root.locator('[data-part="lung-' + name + '"]');
  await part('status').filter({hasText: 'ready'}).waitFor();
  await part('tab-upper').press('Enter');
  await part('use-default-upper').press('Enter');
  await part('height').fill('6');
  await part('weight').fill('150');
  await part('accept').press('Enter');
  await part('view-surface').press('Enter');
  await expect(part('alert')).toBeVisible();
  await expect(part('progress-panel')).toBeHidden();
  await expect(part('model-app')).not.toHaveAttribute('inert');
  valid = true;
  await part('view-surface').press('Enter');
  await expect(part('status')).toContainText('Surface ready');
});

const exerciseModel = async (page) => {
  const model = page.locator('.epa-respiratory').first();
  const part = (name) => model.locator('[data-part="lung-' + name + '"]');
  const triangle =
    'solid fixture\nfacet normal 0 0 1\nouter loop\nvertex 0 0 0\nvertex 1 0 0\nvertex 0 1 0\nendloop\nendfacet\nendsolid fixture\n';
  const mesh = (route) =>
    route.fulfill({
      body: triangle,
      contentType: 'model/stl',
      headers: { 'Access-Control-Allow-Origin': '*' },
    });
  await page.route(
    '**/epa-visualizations/generate/**',
    (route) => {
      const url = new URL(route.request().url());
      if (url.pathname.endsWith('model')) return mesh(route);
      return route.fulfill({
        json: url.pathname.endsWith('status')
          ? { status: 'Done' }
          : { sessionID: '0'.repeat(64) },
        headers: { 'Access-Control-Allow-Origin': '*' },
      });
    },
  );
  await page.evaluate(() => {
    const create = URL.createObjectURL.bind(URL);
    URL.createObjectURL = (blob) => {
      window.lastSurface = blob;
      return create(blob);
    };
  });
  async function save() {
    const pending = page.waitForEvent('download', { timeout: 45000 });
    await part('save-surface').press('Enter');
    const file = await pending;
    if (
      (await file.failure()) ||
      file.suggestedFilename() !== 'respiratory-model.stl'
    )
      throw Error('Download failed');
    return page.evaluate(async () => {
      const data = new DataView(await window.lastSurface.arrayBuffer());
      const count = data.getUint32(80, true);
      if (data.byteLength !== 84 + count * 50) throw Error('Truncated STL');
      for (let i = 0; i < count; i++)
        for (let j = 0; j < 12; j++)
          if (!Number.isFinite(data.getFloat32(84 + i * 50 + j * 4, true)))
            throw Error('Invalid coordinate');
      return { count, coordinates: Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', await window.lastSurface.arrayBuffer()))) };
    });
  }
  await part('status').filter({ hasText: 'ready' }).waitFor({ timeout: 15000 });
  const age = model.getByLabel('Age numeric value');
  await age.fill('');
  await age.pressSequentially('35');
  await age.press('Tab');
  await expect(part('age')).toHaveValue('35');
  await part('tab-model').press('ArrowRight');
  await page.keyboard.press('Tab');
  if (
    !(await part('use-default-upper').evaluate(
      (e) => e === document.activeElement,
    ))
  )
    throw Error('Upper airway tab order');
  await page.keyboard.press('Enter');
  await part('height').waitFor({ state: 'visible', timeout: 10000 });
  await page.keyboard.type('6');
  await part('weight').pressSequentially('150');
  await part('accept').press('Enter');
  const direct = await save();
  await part('view-surface').press('Enter');
  await part('status')
    .filter({ hasText: 'Surface ready' })
    .waitFor({ timeout: 10000 });
  const normal = await save();
  expect(normal.coordinates).toEqual(direct.coordinates);
  await part('tab-lower').press('ArrowLeft');
  await part('use-ffd').press('Enter');
  await part('points')
    .locator('option')
    .first()
    .waitFor({ state: 'attached', timeout: 15000 });
  await part('points').press('Home');
  await part('x').fill('5');
  await part('move').press('Enter');
  if (!/Moved/.test(await part('status').innerText()))
    throw Error('Point movement failed');
  await part('ffd-accept').press('Enter');
  await part('height').waitFor({ state: 'visible', timeout: 6000 });
  await part('accept').press('Enter');
  const edited = await save();
  expect(normal.count).toBe(741);
  expect(edited.count).toBe(741);
  expect(edited.coordinates).not.toEqual(normal.coordinates);
  return { normal, edited };
};
