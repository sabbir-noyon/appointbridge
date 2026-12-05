import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

if (process.env.APPOINTBRIDGE_ALLOW_FIXTURES !== '1' || !process.env.AB_REVIEW_EDGE) {
  throw new Error('Use the isolated WordPress UI verification fixture.');
}
const runtime = resolve('.appointbridge-dev');
const { chromium } = await import(pathToFileURL(join(runtime, 'browser-tools/node_modules/playwright-core/index.mjs')).href);
const cookies = JSON.parse(await readFile(join(runtime, 'browser-review-cookies.json'), 'utf8'));
const screenshotDir = process.env.AB_REVIEW_SCREENSHOTS;
const browser = await chromium.launch({ headless: true, executablePath: process.env.AB_REVIEW_EDGE });
const site = 'http://127.0.0.1:18432';
const measure = (control) => control.evaluate((element) => {
  const style = getComputedStyle(element);
  return { fg: style.color, bg: style.backgroundColor, motion: style.transitionDuration, outline: style.outlineStyle };
});
function contrast({ fg, bg }) {
  const luminance = (color) => color.match(/\d+/g).slice(0, 3).map((channel) => {
    const v = Number(channel) / 255;
    return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
  }).reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);
  const [high, low] = [luminance(fg), luminance(bg)].sort((a, b) => b - a);
  return (high + 0.05) / (low + 0.05);
}
async function capture(element, filename) {
  if (screenshotDir) await element.screenshot({ path: join(screenshotDir, filename), animations: 'disabled' });
}
try {
  const context = await browser.newContext({ viewport: { width: 1440, height: 980 } });
  await context.addCookies(cookies);
  const page = await context.newPage();
  const url = site + '/wp-admin/admin.php?page=appointbridge#bookings';
  const view = page.getByRole('button', { name: /^View booking/ }).first();
  const primary = page.getByRole('button', { name: 'New booking', exact: true });
  await page.goto(url);
  await view.waitFor();
  const normal = await measure(view);
  assert.ok(contrast(normal) >= 4.5 && normal.motion.split(', ').every((duration) => duration === '0.2s'));
  await view.hover();
  await page.waitForTimeout(230);
  const hover = await measure(view);
  assert.equal(hover.fg, normal.fg);
  assert.notEqual(hover.bg, normal.bg);
  assert.ok(contrast(hover) >= 4.5);
  await capture(view, 'after-bookings-view-hover.png');

  // Exercise the shared visual states on this live control without triggering a write.
  await view.evaluate((element) => { element.setAttribute('aria-pressed', 'true'); });
  await page.waitForTimeout(230);
  const selected = await measure(view);
  assert.notEqual(selected.bg, hover.bg);
  assert.ok(contrast(selected) >= 4.5);
  await view.evaluate((element) => { element.removeAttribute('aria-pressed'); element.disabled = true; });
  await page.waitForTimeout(230);
  const disabled = await measure(view);
  assert.notEqual(disabled.bg, hover.bg);
  assert.ok(await view.isDisabled());
  await view.evaluate((element) => { element.setAttribute('aria-busy', 'true'); });
  assert.equal(await view.evaluate((element) => getComputedStyle(element).cursor), 'progress');
  await view.evaluate((element) => { element.disabled = false; element.removeAttribute('aria-busy'); });

  for (const variant of ['ab-danger', 'ab-warning-action']) {
    await primary.evaluate((element, kind) => element.classList.add(kind), variant);
    await primary.hover();
    await page.waitForTimeout(230);
    assert.ok(contrast(await measure(primary)) >= 4.5);
    await primary.evaluate((element, kind) => element.classList.remove(kind), variant);
  }

  await primary.hover();
  await page.waitForTimeout(230);
  const primaryHover = await measure(primary);
  assert.equal(primaryHover.fg, 'rgb(255, 255, 255)');
  assert.ok(contrast(primaryHover) >= 4.5);
  await page.mouse.down();
  await page.waitForTimeout(230);
  const pressed = await measure(primary);
  assert.notEqual(pressed.bg, primaryHover.bg);
  assert.ok(contrast(pressed) >= 4.5);
  await page.mouse.move(0, 0);
  await page.mouse.up();

  await page.keyboard.press('Tab');
  await view.focus();
  assert.equal(await view.evaluate((element) => element.matches(':focus-visible')), true);
  assert.equal((await measure(view)).outline, 'solid');
  await view.press('Enter');
  await page.getByRole('dialog', { name: 'Booking details' }).waitFor();
  await page.keyboard.press('Escape');

  const collapse = page.locator('#appointbridge-admin .ab-collapse');
  await collapse.click();
  assert.equal(await collapse.getAttribute('aria-expanded'), 'false');
  await collapse.click();
  await page.emulateMedia({ reducedMotion: 'reduce' });
  assert.ok((await measure(view)).motion.split(', ').every((duration) => duration === '0s'));
  for (const width of [834, 390]) {
    await page.setViewportSize({ width, height: 900 });
    const shell = page.locator('#appointbridge-admin .ab-shell');
    assert.ok(await shell.evaluate((element) => element.scrollWidth <= element.clientWidth + 2));
    await capture(shell, 'admin-bookings-' + width + '.png');
  }

  await page.goto(site + '/wp-admin/index.php');
  assert.equal(await page.locator('#appointbridge-admin').count(), 0);
  assert.equal(await page.locator('link[href*="/build/admin.css"]').count(), 0);
  console.log(JSON.stringify({ secondaryNormal: normal, secondaryHover: hover, secondaryContrast: Number(contrast(hover).toFixed(2)), primaryHoverContrast: Number(contrast(primaryHover).toFixed(2)) }));
  console.log('PASS live admin hover, active, focus, collapsed navigation, reduced motion, responsive shell and native asset scoping.');
} finally { await browser.close(); }
