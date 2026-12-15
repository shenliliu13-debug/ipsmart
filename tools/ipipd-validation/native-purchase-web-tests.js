'use strict';
// Run only against the local test site. Guest cart is discarded with the
// browser context. Never submit an order, call a gateway or request a proxy.
const assert = require('node:assert/strict');
const {chromium} = require('playwright');
const origin = 'http://127.0.0.1:18731';
const url = origin + '/cart/goods.htm?id=31';
async function main() {
  const browser = await chromium.launch({channel:'chrome', headless:true});
  try {
    const page = await browser.newPage({viewport:{width:1200,height:850}});
    page.setDefaultTimeout(30000);
    let fallback = false, delay = false, posts = 0, submitted;
    await page.route('**/*', async route => {
      const request = route.request(), target = new URL(request.url());
      if (target.origin !== origin || /\/(settle|pay)$/.test(target.pathname)) return route.abort();
      if (fallback && target.pathname.endsWith('/native-purchase.js')) return route.abort();
      if (request.method() === 'POST' && target.pathname === '/console/v1/cart') {
        posts++;
        submitted = request.postDataJSON();
      }
      if (delay && request.method() === 'POST' && target.pathname.endsWith('/config_option')) {
        delay = false;
        const response = await route.fetch();
        await new Promise(resolve => setTimeout(resolve, 1250));
        return route.fulfill({response});
      }
      return route.continue();
    });
    const cart = page.locator('.f-order .add-cart');
    const buy = page.locator('.f-order .buy-btn');
    const qty = page.locator('.f-order .num input');
    const lines = page.locator('#ipipd-order-line input');
    const total = async value => page.waitForFunction(amount =>
      document.querySelector('.bot-price .new')?.innerText.replace(/,/g,'').includes(amount)
      && !document.querySelector('.f-order .add-cart').disabled, value);
    const change = async value => { await qty.fill(String(value)); await qty.press('Tab'); };
    await page.goto(url);
    await total('120.00');
    assert.equal(await page.locator('.f-order').count(),1);
    assert.equal(await page.locator('.ipipd-order-purchase').count(),0);
    assert.match(await page.locator('.f-order .duration-select input').inputValue(),/30\s*天/);
    assert.equal(await page.locator('.order-right').count(),0);
    assert.equal(await page.locator('script[src*="/idcsmart_common/"],link[href*="/idcsmart_common/"]').count(),0);
    assert.equal(await page.evaluate(()=>getComputedStyle(document.querySelector('.f-order')).position),'fixed');
    const screenshots = process.env.IPIPD_DEFAULT_SCREENSHOT_DIR;
    if (screenshots) await page.screenshot({path: `${screenshots}/ipd-default-desktop.png`});
    await page.locator('.f-order .link').first().click();
    await page.getByText('线路：精品',{exact:true}).waitFor();
    await page.locator('.f-order .link').first().click();
    await page.click('.f-order .el-input-number__increase');
    await total('240.00');
    const fees = page.locator('.f-order .link').last();
    await fees.click();
    await page.locator('.free-content:visible').getByText(/120\.00\s*×\s*2/).waitFor();
    await fees.click();
    await page.click('.f-order .el-input-number__decrease');
    await total('120.00');
    delay = true;
    const oldRequest = page.waitForRequest(r=>r.method()==='POST' && r.url().includes('/config_option'));
    await lines.nth(1).check();
    await oldRequest;
    assert.equal(await buy.isDisabled(),true);
    await lines.first().check();
    await total('120.00');
    await page.waitForTimeout(1400);
    assert.match(await page.locator('.bot-price').innerText(),/120\.00/);
    console.log('PASS native panel, buttons and delayed stale response');
    await change(999);
    await total('119880.00');
    await change(1000);
    await page.waitForSelector('.f-order .add-cart:disabled');
    assert.equal(await buy.isDisabled(),true);
    assert.match(await page.locator('#ipipd-order-options-status').innerText(),/999/);
    const variant = await page.locator('#ipipd-order-line input:checked').inputValue();
    const code = await page.evaluate(async key => {
      const payload = {qty:1000, config_options:{ipipd_variant_key:key, settle_qty:1}};
      try { return (await window.Axios.post('/product/31/config_option',payload)).data.status; }
      catch(e) { return e.data.status; }
    },variant);
    assert.equal(code,400);
    console.log('PASS real 999-unit preview and 1000-unit rejection on both sides');
    await change(2);
    await total('240.00');
    await cart.click();
    await page.locator('.cartDialog .el-button').first().click();
    assert.equal(posts,1);
    assert.equal(Number(submitted.qty),2);
    assert.equal(submitted.config_options.ipipd_variant_key,variant);
    // Observe the handoff before the native guest login redirect consumes it.
    await page.route('**/cart/settlement.htm?id=31',r=>r.fulfill({contentType:'text/html',body:'<main></main>'}));
    await buy.click();
    await page.waitForURL('**/cart/settlement.htm?id=31');
    const snapshot = await page.evaluate(()=>JSON.parse(sessionStorage.product_information));
    assert.equal(snapshot.qty,2);
    assert.equal(snapshot.config_options.ipipd_variant_key,variant);
    assert.equal(posts,1);
    console.log('PASS guest add and direct checkout handoff without a duplicate cart write');
    await page.evaluate(key=>sessionStorage.setItem('product_information',JSON.stringify({
      position:0,qty:2,config_options:{ipipd_variant_key:key}
    })),variant);
    await page.goto(url+'&change=true');
    await page.waitForSelector('.f-order .buy-btn:enabled');
    assert.equal(await qty.inputValue(),'2');
    assert.equal(await page.locator('#ipipd-order-line input:checked').inputValue(),variant);
    assert.equal(await cart.count(),0);
    await page.reload();
    await page.waitForSelector('.f-order .buy-btn:enabled');
    assert.equal(await qty.inputValue(),'2');
    console.log('PASS old variant-only edit and reload');
    await page.setViewportSize({width:390,height:844});
    await page.goto(url);
    await total('120.00');
    await page.locator('#ipipd-order-cidr').evaluate(el=>el.scrollIntoView({block:'end'}));
    await page.evaluate(()=>window.scrollTo(0,document.documentElement.scrollHeight));
    await page.waitForFunction(()=>{
      const bar = document.querySelector('.f-order').getBoundingClientRect();
      return document.documentElement.scrollWidth <= innerWidth && Math.abs(bar.bottom-innerHeight) < 2 &&
        document.querySelector('#ipipd-order-cidr').getBoundingClientRect().bottom <= bar.top;
    });
    if (screenshots) await page.screenshot({path: `${screenshots}/ipd-default-mobile.png`});
    fallback = true;
    await page.reload();
    await page.waitForSelector('#ipipd-order-add:enabled');
    assert.equal(await page.locator('.f-order').count(),0);
    console.log('PASS mobile layout and missing-script fallback');
    // Isolate the large-list rendering check from day-to-day catalogue changes.
    // No invented network is sent to a server or added to a cart.
    fallback = false;
    let optionsReads = 0;
    await page.route('**/ipipd/public/product/31/options*',async route=>{
      optionsReads++;
      const response = await route.fetch(), body = await response.json();
      const type = body.data.isp_types.find(t=>t.isp_type===body.data.default_isp_type);
      type.options[0].cidrs = Array.from({length:80},(_,i)=>({cidr:'192.0.2.'+i+'/32',available_count:1}));
      await route.fulfill({response,json:body});
    });
    await page.goto(url);
    await total('120.00');
    const networks = page.locator('#ipipd-order-cidr input');
    assert.equal(await networks.count(),37);
    await page.click('#ipipd-order-cidr button');
    assert.equal(await networks.count(),73);
    await page.click('#ipipd-order-cidr button');
    assert.equal(await networks.count(),81);
    assert.equal(optionsReads,1);
    await page.route('**/product/31/config_option*',route=>route.request().method()==='POST'
      ? route.fulfill({json:{status:400,msg:'报价暂时不可用'}}) : route.continue());
    await lines.nth(1).check();
    await page.waitForFunction(()=>document.querySelector('#ipipd-order-options-status').innerText.length>0);
    assert.equal(await cart.isDisabled(),true);
    assert.equal(await buy.isDisabled(),true);
    console.log('PASS 80 simulated CIDRs in three batches and blocked submission after quote failure');
  } finally { await browser.close(); }
}
main().catch(error=>{console.error(error);process.exitCode=1;});
