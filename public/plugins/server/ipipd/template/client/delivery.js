(function () {
  'use strict';
  var root = document.getElementById('ipipd-delivery');
  if (!root || root.dataset.initialized) return;
  root.dataset.initialized = '1';
  var get = function (id) { return document.getElementById('ipipd-delivery-' + id); };
  var host = root.dataset.hostId, generation = 0, timer = null, available = false;
  var labels = {waiting_payment:'等待付款',ready:'等待采购处理',submitting:'采购请求处理中',processing:'上游正在开通',uncertain:'正在核实上游结果，请勿重复购买',manual_review:'等待人工核实（不是正在开通）',failed_confirmed:'上游未完成开通，请联系管理员',delivered:'已开通 · 连接信息已交付',local_review:'本地状态需要核实，请联系管理员'};
  function clear() {
    generation++;
    if (timer) window.clearTimeout(timer);
    timer = null;
    get('user').value = ''; get('password').value = '';
    get('secret').hidden = true; get('hide').disabled = true;
  }
  function reset() {
    clear(); available = false; get('reveal').disabled = true;
    get('ip').textContent = '—'; get('port').textContent = '—'; get('expiry').textContent = '—';
    get('product').textContent = ''; get('notice').textContent = '';
  }
  function unwrap(response) {
    if (!response || !response.data || response.data.status !== 200 || !response.data.data || response.data.data.host_id !== Number(host)) throw new Error('Invalid response');
    return response.data.data;
  }
  async function refresh() {
    reset(); var current = generation;
    get('status').textContent = '正在读取交付状态…';
    try {
      var data = unwrap(await window.Axios.get('/ipipd/host/' + host + '/delivery'));
      if (current !== generation || document.hidden) return;
      get('status').textContent = labels[data.state] || '状态待核实，请联系管理员';
      get('product').textContent = data.product_name || '';
      get('notice').textContent = data.review_message || data.notice || '';
      get('ip').textContent = data.ip || '—'; get('port').textContent = data.port || '—';
      get('expiry').textContent = data.expires_at ? new Date(data.expires_at * 1000).toLocaleString() : '—';
      available = data.credentials_available === true; get('reveal').disabled = !available;
      if (data.state === 'delivered' && !available) get('status').textContent += '，当前状态不可读取凭证';
    } catch (_) {
      if (current === generation) get('status').textContent = '暂时无法读取，请确认登录状态或稍后重试';
    }
  }
  get('reveal').addEventListener('click', async function () {
    if (!available || document.hidden) return;
    clear(); var current = generation; get('reveal').disabled = true;
    try {
      var data = unwrap(await window.Axios.post('/ipipd/host/' + host + '/credentials', {}));
      if (current !== generation || document.hidden) return;
      if (data.credentials_available !== true || !data.credentials || typeof data.credentials.username !== 'string' || typeof data.credentials.password !== 'string') throw new Error('Unavailable');
      get('user').value = data.credentials.username; get('password').value = data.credentials.password;
      get('secret').hidden = false; get('hide').disabled = false;
      timer = window.setTimeout(clear, 60000);
    } catch (_) {
      if (current === generation) { reset(); get('status').textContent = '当前无法读取凭证，请刷新状态后重试'; }
    } finally { get('reveal').disabled = !available; }
  });
  get('hide').addEventListener('click', clear);
  get('refresh').addEventListener('click', refresh);
  document.addEventListener('visibilitychange', function () { if (document.hidden) reset(); });
  window.addEventListener('pagehide', reset);
  if (!/^[1-9][0-9]{0,9}$/.test(host) || !window.Axios) { get('status').textContent = '页面环境未就绪，请重新登录后刷新'; return; }
  refresh();
})();
