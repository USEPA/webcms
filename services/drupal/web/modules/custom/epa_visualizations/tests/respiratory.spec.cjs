// Set EPA_MODEL_URL to a published DDEV Page containing the model block.
// Only generation responses are fixtures; all rendering and anatomical assets are real.
const { test, expect } = require('@playwright/test');
test.skip(!process.env.EPA_MODEL_URL, 'Set EPA_MODEL_URL to a Drupal Page containing the block.');

for (const detail of ['high', 'low']) {
  test(detail + ' resolution keyboard editing, preview and STL downloads', async ({ page }) => {
    await page.goto(process.env.EPA_MODEL_URL);
    await exerciseModel(page, detail);
  });
}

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
  await expect(part('continue')).toBeFocused();
  await part('continue').press('Enter');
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

const exerciseModel = async (page, detail) => {
  const triangles = detail === 'high' ? 8618 : 740;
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
  const url = page.url();
  await part('tab-model').press('ArrowRight');
  await expect(part('tab-upper')).toHaveAttribute('aria-selected', 'true');
  await expect(part('tab-lower')).toBeVisible();
  await expect(page).toHaveURL(url);
  await page.keyboard.press('Tab');
  await expect(part('resolution')).toBeFocused();
  await expect(part('resolution')).toHaveValue('high');
  if (detail === 'low') await part('resolution').press('l');
  await expect(part('resolution')).toHaveValue(detail);
  await page.keyboard.press('Tab');
  if (
    !(await part('use-default-upper').evaluate(
      (e) => e === document.activeElement,
    ))
  )
    throw Error('Upper airway tab order');
  await page.keyboard.press('Enter');
  await expect(part('continue')).toBeFocused();
  await expect(part('tab-upper')).toHaveAttribute('aria-selected', 'true');
  await expect(part('height')).toBeHidden();
  await expect(part('upper-summary')).toContainText(detail === 'high' ? 'High' : 'Low');
  await expect(page).toHaveURL(url);
  await part('continue').press('Enter');
  await part('height').waitFor({ state: 'visible', timeout: 10000 });
  await page.keyboard.type('6');
  await part('weight').pressSequentially('150');
  await part('accept').press('Enter');
  await expect(part('review')).toBeFocused();
  await expect(part('measurements')).toContainText('1.8288 m and 68.0389 kg');
  const direct = await save();
  await expect(part('mesh-summary')).toContainText(
    triangles.toLocaleString('en-US') + ' upper, 1 lower',
  );
  await model.locator('summary').press('Enter');
  await part('axis').selectOption('x');
  await expect(part('depth')).toBeEnabled();
  await part('depth').press('ArrowRight');
  await expect(part('depth-value')).toHaveText('51%');
  await part('view-surface').press('Enter');
  await part('status')
    .filter({ hasText: 'Surface ready' })
    .waitFor({ timeout: 10000 });
  await expect(part('viewer')).toBeFocused();
  const normal = await save();
  expect(normal.coordinates).toEqual(direct.coordinates);
  await part('axis').selectOption('');
  await expect(part('depth')).toBeDisabled();
  await part('tab-lower').press('ArrowLeft');
  await part('use-ffd').press('Enter');
  await part('points')
    .locator('option')
    .first()
    .waitFor({ state: 'attached', timeout: 15000 });
  await expect(part('ffd-back')).toBeFocused();
  await part('points').press('Home');
  const initial = await part('x').inputValue();
  await expect(part('undo')).toBeDisabled();
  await part('x').fill('5');
  await part('move').press('Enter');
  if (!/Moved/.test(await part('status').innerText()))
    throw Error('Point movement failed');
  await part('undo').press('Enter');
  await expect(part('undo')).toBeDisabled();
  await expect(part('redo')).toBeFocused();
  expect(Number(await part('x').inputValue())).toBeCloseTo(Number(initial), 4);
  await part('redo').press('Enter');
  await expect(part('redo')).toBeDisabled();
  await expect(part('x')).toHaveValue('5');
  await part('ffd-accept').press('Enter');
  await part('height').waitFor({ state: 'visible', timeout: 6000 });
  await part('accept').press('Enter');
  const edited = await save();
  expect(normal.count).toBe(triangles + 1);
  expect(edited.count).toBe(triangles + 1);
  expect(edited.coordinates).not.toEqual(normal.coordinates);
  await part('tab-upper').press('Enter');
  await part('resolution').selectOption(detail === 'high' ? 'low' : 'high');
  await part('use-ffd').press('Enter');
  await expect(part('editor-resolution')).toContainText(detail === 'high' ? 'Low' : 'High');
  await expect(part('ffd-accept')).toBeEnabled();
  await part('ffd-accept').press('Enter');
  await part('accept').press('Enter');
  expect((await save()).count).toBe(detail === 'high' ? 741 : 8619);
  await part('tab-upper').press('Enter');
  await part('resolution').selectOption(detail);
  await part('use-ffd').press('Enter');
  await expect(part('ffd-accept')).toBeEnabled();
  await part('ffd-isolate').press('Space');
  await expect(part('ffd-face')).toBeDisabled();
  await expect(part('ffd-transparency')).toBeDisabled();
  await part('ffd-wireframe').press('Space');
  await expect(part('ffd-wireframe')).not.toBeChecked();
  await part('ffd-reset').press('Enter');
  await part('ffd-back').press('Enter');
  await expect(part('use-ffd')).toBeFocused();
  await expect(part('tab-upper')).toHaveAttribute('aria-selected', 'true');
  await expect(page).toHaveURL(url);
  await part('use-ffd').press('Enter');
  await expect(part('ffd-isolate')).toBeChecked();
  await part('ffd-accept').press('Enter');
  await part('accept').press('Enter');
  expect((await save()).coordinates).toEqual(edited.coordinates);

  if (detail === 'high') {
    // Sample one vertex from every mouth and trachea group in the binary STL.
    async function groupVertices() {
      return page.evaluate(async () => {
        const data = new DataView(await window.lastSurface.arrayBuffer());
        const starts = [2612, 2650, 2792, 4949, 5091, 8354, 8442];
        return starts.map((i) => data.getFloat32(84 + 50 * i + 12, true));
      });
    }
    const before = await groupVertices();
    await part('tab-upper').press('Enter');
    await part('use-ffd').press('Enter');
    for (const index of [3, 5]) {
      await part('ffd-model').selectOption({index});
      await expect(part('move')).toBeEnabled({timeout: 30000});
      const ids = await part('points').locator('option').evaluateAll(
        (options) => options.map((option) => option.value),
      );
      await part('points').selectOption(ids);
      const x = Number(await part('x').inputValue());
      await part('x').fill(String(x + 1));
      await part('move').press('Enter');
    }
    await part('ffd-accept').press('Enter');
    await part('accept').press('Enter');
    await save();
    const after = await groupVertices();
    before.forEach((x, index) => expect(after[index] - x).toBeCloseTo(1, 3));
  }
};


test('editing history follows the active airway and grid', async ({ page }) => {
  await page.goto(process.env.EPA_MODEL_URL);
  const part = (name) => page.locator('[data-part="lung-' + name + '"]').first();
  await part('status').filter({hasText: 'ready'}).waitFor();
  await part('tab-upper').press('Enter');
  await part('use-ffd').press('Enter');
  await expect(part('move')).toBeEnabled();
  await part('points').selectOption(['0', '1']);
  const label = part('points').locator('option').first();
  const original = await label.textContent();
  for (const x of ['3', '5']) {
    await part('x').fill(x);
    await part('move').press('Enter');
  }
  await expect(label).not.toHaveText(original);
  await part('undo').press('Enter');
  await expect(part('x')).toHaveValue('3');
  await part('undo').press('Enter');
  await expect(label).toHaveText(original);
  await part('x').fill('4');
  await part('move').press('Enter');
  await expect(part('redo')).toBeDisabled();
  await part('ffd-model').selectOption({index: 1});
  await expect(part('undo')).toBeDisabled();
  await expect(part('redo')).toBeDisabled();
  await expect(part('move')).toBeEnabled();
});

test('missing high resolution file allows an explicit low resolution retry', async ({ page }) => {
  await page.route('**/assets/high/mod_02.obj', (route) => route.abort());
  await page.goto(process.env.EPA_MODEL_URL);
  const part = (name) => page.locator('[data-part="lung-' + name + '"]').first();
  await part('status').filter({hasText: 'ready'}).waitFor();
  await part('tab-upper').press('Enter');
  await part('use-default-upper').press('Enter');
  await expect(part('alert')).toBeVisible();
  await expect(part('resolution')).toBeFocused();
  await expect(part('resolution')).toHaveValue('high');
  await part('resolution').selectOption('low');
  await part('use-default-upper').press('Enter');
  await expect(part('continue')).toBeFocused();
  await part('continue').press('Enter');
  await expect(part('height')).toBeFocused();
  await expect(part('selected-upper')).toContainText('Low resolution');
});

test('back controls keep the inline viewer, measurements and selection', async ({ page }) => {
  await page.goto(process.env.EPA_MODEL_URL);
  const url = page.url();
  const root = page.locator('.epa-respiratory').first();
  const part = (name) => root.locator('[data-part="lung-' + name + '"]');
  await part('status').filter({hasText: 'ready'}).waitFor();
  await expect(root.locator('iframe')).toHaveCount(0);
  await part('tab-upper').press('Enter');
  await part('resolution').selectOption('low');
  await part('use-default-upper').press('Enter');
  await expect(part('continue')).toBeFocused();
  await part('continue').press('Enter');
  await part('height').fill('6');
  await part('weight').fill('150');
  await part('accept').press('Enter');
  await root.getByRole('button', {name: 'Back to height and weight'}).press('Enter');
  await expect(part('height')).toBeFocused();
  await part('back-upper').press('Enter');
  await expect(part('continue')).toBeFocused();
  await expect(part('resolution')).toHaveValue('low');
  await part('continue').press('Enter');
  await expect(part('height')).toHaveValue('6');
  await expect(part('weight')).toHaveValue('150');
  await part('back-upper').press('Enter');
  await part('back-model').press('Enter');
  await expect(part('base-model')).toBeFocused();
  await expect(root.locator('iframe')).toHaveCount(0);
  await expect(page).toHaveURL(url);
});
