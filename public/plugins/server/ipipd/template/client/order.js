(function () {
  'use strict';
  var root = document.getElementById('ipipd-order');
  if (!root || root.dataset.initialized) return;
  root.dataset.initialized = '1';
  var id = root.dataset.productId, sequence = 0, accepted = false, adding = false;
  var status = document.getElementById('ipipd-order-price');
  var add = document.getElementById('ipipd-order-add');
  function config() { return {product_id:Number(id),qty:1,config_options:{}}; }
  async function quote() {
    var current = ++sequence; accepted = false; add.disabled = true;
    status.textContent = '正在查询报价…';
    try {
      var response = await window.Axios.post('/product/' + id + '/config_option', config());
      if (current !== sequence) return;
      if (!response || !response.data || response.data.status !== 200 || !response.data.data) throw new Error('Unavailable');
      var data = response.data.data;
      // Discounts are deliberately not supported by the initial immutable-price workflow.
      var price = Number(data.price), total = Number(data.price_total);
      if (!Number.isFinite(price) || price <= 0 || !Number.isFinite(total) || total !== price) throw new Error('Unsupported price');
      status.textContent = '当前报价：' + price.toFixed(2) + '（网站结算币种） / ' + (data.billing_cycle || '原生周期');
      accepted = true; add.disabled = adding;
    } catch (_) { if (current === sequence) status.textContent = '该周期暂不可购买，或当前账户优惠尚不受支持，请联系管理员'; }
  }
  add.addEventListener('click', async function () {
    if (!accepted || adding) return;
    adding = true; add.disabled = true;
    try {
      var response = await window.Axios.post('/cart', config());
      if (!response || !response.data || response.data.status !== 200) throw new Error('Unavailable');
      accepted = false; status.textContent = '已加入购物车，请前往购物车核对并结算';
    } catch (_) {
      // An uncertain add result must not invite a blind duplicate POST.
      accepted = false; status.textContent = '未能确认加入结果，请先到购物车查看，勿重复提交';
    } finally { adding = false; }
  });
  if (!/^[1-9][0-9]{0,9}$/.test(id) || !window.Axios) { status.textContent = '页面环境未就绪，请重新登录后刷新'; return; }
  quote();
})();
