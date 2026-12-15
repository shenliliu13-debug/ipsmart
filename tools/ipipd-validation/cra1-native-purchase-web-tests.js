'use strict';
// Local-only CRA1 acceptance. Uses the isolated PHP site and never submits an
// order, starts a payment, or requests a proxy credential.
const assert = require('node:assert/strict');
const {chromium} = require('playwright');

const origin = process.env.IPIPD_CRA1_ORIGIN || 'http://127.0.0.1:18733';
const productId = Number(process.env.IPIPD_CRA1_PRODUCT_ID || 105);
const url = `${origin}/cart/goods.htm?id=${productId}`;
const screenshotDir = process.env.IPIPD_CRA1_SCREENSHOT_DIR || '';

async function waitForQuote(page) {
  await page.waitForFunction(() => {
    const total = document.querySelector('#ipipd-layout .bot-price .new');
    const button = document.querySelector('#ipipd-layout .buy-btn');
    return total && /￥\s*[1-9]/.test(total.textContent) && button && !button.disabled;
  });
}

async function checkRail(page, width) {
  const form = await page.locator('#ipipd-order').boundingBox();
  const rail = await page.locator('#ipipd-layout .f-order').boundingBox();
  assert.ok(rail.x >= form.x + form.width && rail.y < form.y + form.height, JSON.stringify({form, rail}));
  assert.ok(rail.x + rail.width <= width + 1);
  assert.equal(await page.locator('.cra1-module-fees').isVisible(), true);
  assert.equal(await page.evaluate(() => document.body.scrollWidth <= innerWidth), true);
}

async function main() {
  const browser = await chromium.launch({channel: 'chrome', headless: true});
  try {
    const page = await browser.newPage({viewport: {width: 1200, height: 850}});
    page.setDefaultTimeout(30000);
    const consoleErrors = [];
    let cartPosts = 0;
    let submitted;
    page.on('console', message => {
      if (message.type() === 'error') consoleErrors.push(message.text());
    });
    page.on('pageerror', error => consoleErrors.push(error.message));
    await page.route('**/console/v1/cart', async route => {
      const request = route.request();
      if (request.method() === 'POST') {
        cartPosts++;
        submitted = request.postDataJSON();
      }
      await route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({status: 200, msg: 'ok', data: {list: []}})
      });
    });

    await page.goto(url);
    await waitForQuote(page);

    const desktop = await page.evaluate(() => ({
      nativePanels: document.querySelectorAll('#ipipd-native-panel').length,
      bars: document.querySelectorAll('#ipipd-layout .f-order').length,
      legacyPurchase: document.querySelectorAll('.ipipd-order-purchase').length,
      orderWidth: document.querySelector('#ipipd-order').getBoundingClientRect().width,
      contentWidth: document.querySelector('#ipipd-order').parentElement.getBoundingClientRect().width,
      bodyWidth: document.body.scrollWidth,
      viewport: document.documentElement.clientWidth,
      position: getComputedStyle(document.querySelector('#ipipd-layout .f-order')).position,
      duration: document.querySelector('#ipipd-cycle')?.value || '',
      total: document.querySelector('#ipipd-layout .bot-price .new')?.textContent?.trim() || ''
    }));
    assert.equal(desktop.nativePanels, 1);
    assert.equal(desktop.bars, 1);
    assert.equal(desktop.legacyPurchase, 0);
    assert.equal(desktop.position, 'sticky');
    await checkRail(page, 1200);
    assert.match(desktop.duration, /30\s*天/);
    assert.match(desktop.total, /￥\s*10\.00/);
    assert.ok(desktop.orderWidth <= desktop.contentWidth + 1, `${desktop.orderWidth} > ${desktop.contentWidth}`);
    assert.ok(desktop.bodyWidth <= desktop.viewport, `${desktop.bodyWidth} > ${desktop.viewport}`);

    const quantity = page.locator('#ipipd-qty input');
    await quantity.fill('2');
    await quantity.press('Tab');
    await page.waitForFunction(() =>
      /￥\s*20\.00/.test(document.querySelector('#ipipd-layout .bot-price .new')?.textContent || ''));
    assert.equal(await page.locator('#ipipd-layout .add-cart').isEnabled(), true);
    assert.equal(await page.locator('#ipipd-layout .buy-btn').isEnabled(), true);
    await page.evaluate(() => document.activeElement.blur());
    if (screenshotDir) {
      await page.screenshot({path: `${screenshotDir}/cra1-native-desktop.png`, fullPage: false});
    }
    await page.setViewportSize({width: 923, height: 844});
    await checkRail(page, 923);
    const fees = await page.locator('.cra1-module-fees').innerText();
    assert.match(fees, /10\.00\s*×\s*2/);
    assert.match(fees, /20\.00/);
    if (screenshotDir) await page.screenshot({path: `${screenshotDir}/cra1-native-923.png`});
    console.log('PASS CRA1 desktop 1200px and 923px right-hand calculator and live fees');

    await page.setViewportSize({width: 390, height: 844});
    await page.locator('.cra1-module-fees').waitFor({state: 'detached'});
    await page.locator('.f-order .link').last().click();
    await page.locator('.free-content:visible').getByText(/10\.00\s*×\s*2/).waitFor();
    await page.locator('.f-order .link').last().click();
    await page.setViewportSize({width: 923, height: 844});
    await page.locator('.cra1-module-fees').waitFor();
    await checkRail(page, 923);
    assert.equal(await quantity.inputValue(), '2');
    console.log('PASS CRA1 resizing preserves quantity and switches between inline fees and popover');

    await page.locator('#ipipd-layout .add-cart').click();
    await page.locator('.cartDialog').waitFor();
    assert.equal(cartPosts, 1);
    assert.equal(Number(submitted.qty), 2);
    assert.ok(Object.hasOwn(submitted.config_options, 'ipipd_isp_type'));
    await page.locator('.cartDialog .el-button').first().click();
    console.log('PASS CRA1 add-to-cart sends the native quantity and selected configuration');

    await page.route('**/cart/settlement.htm?id=105', route =>
      route.fulfill({contentType: 'text/html', body: '<main></main>'}));
    await page.locator('#ipipd-layout .buy-btn').click();
    await page.waitForURL('**/cart/settlement.htm?id=105');
    const handoff = await page.evaluate(() => JSON.parse(sessionStorage.getItem('product_information')));
    assert.equal(Number(handoff.qty), 2);
    assert.ok(Object.hasOwn(handoff.config_options, 'ipipd_isp_type'));
    assert.equal(cartPosts, 1);
    console.log('PASS CRA1 direct checkout handoff does not duplicate the cart write');

    await page.setViewportSize({width: 390, height: 844});
    await page.goto(url);
    await waitForQuote(page);
    const mobile = await page.evaluate(() => {
      const bar = document.querySelector('#ipipd-layout .f-order');
      const order = document.querySelector('#ipipd-order');
      const barRect = bar.getBoundingClientRect();
      return {
        nativePanels: document.querySelectorAll('#ipipd-native-panel').length,
        bars: document.querySelectorAll('#ipipd-layout .f-order').length,
        legacyPurchase: document.querySelectorAll('.ipipd-order-purchase').length,
        bodyWidth: document.body.scrollWidth,
        viewport: document.documentElement.clientWidth,
        position: getComputedStyle(bar).position,
        barBottom: Math.round(barRect.bottom),
        viewportHeight: innerHeight,
        orderRight: Math.round(order.getBoundingClientRect().right)
      };
    });
    assert.equal(mobile.nativePanels, 1);
    assert.equal(mobile.bars, 1);
    assert.equal(mobile.legacyPurchase, 0);
    assert.equal(mobile.position, 'sticky');
    assert.equal(await page.locator('.cra1-module-fees').count(), 0);
    assert.ok(mobile.bodyWidth <= mobile.viewport, `${mobile.bodyWidth} > ${mobile.viewport}`);
    assert.ok(mobile.barBottom > 0 && mobile.barBottom <= mobile.viewportHeight + 1, `${mobile.barBottom} vs ${mobile.viewportHeight}`);
    assert.ok(mobile.orderRight <= mobile.viewport + 1, `${mobile.orderRight} > ${mobile.viewport}`);
    await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
    await page.waitForFunction(() => {
      const bar = document.querySelector('#ipipd-layout .f-order').getBoundingClientRect();
      return document.querySelector('#ipipd-order-cidr').getBoundingClientRect().bottom <= bar.top;
    });
    if (screenshotDir) {
      await page.screenshot({path: `${screenshotDir}/cra1-native-mobile.png`, fullPage: false});
    }
    console.log('PASS CRA1 390px mobile layout and bottom-bar clearance');

    assert.deepEqual(consoleErrors, []);
    console.log('PASS CRA1 page has no browser console or page errors');

    const fallback = await browser.newPage({viewport: {width: 1200, height: 850}});
    fallback.setDefaultTimeout(30000);
    await fallback.route('**/native-purchase.js*', route => route.abort());
    await fallback.goto(url);
    await fallback.waitForSelector('#ipipd-order-add:enabled');
    assert.equal(await fallback.locator('#ipipd-layout .f-order').count(), 0);
    assert.equal(await fallback.locator('.ipipd-order-purchase').count(), 1);
    console.log('PASS CRA1 missing-script fallback keeps the legacy purchase area');
  } finally {
    await browser.close();
  }
}

main().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
