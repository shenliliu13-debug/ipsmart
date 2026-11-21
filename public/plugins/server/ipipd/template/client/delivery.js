(function () {
  'use strict';
  var root = document.getElementById('ipipd-delivery');
  if (!root || root.dataset.initialized) return;
  root.dataset.initialized = '1';

  var get = function (id) { return document.getElementById('ipipd-delivery-' + id); };
  var host = root.dataset.hostId;
  var generation = 0;
  var copyTimer = null;
  var available = false;
  var resetAvailable = false;
  var reconcileRequired = false;
  var labels = {
    waiting_payment: '等待付款',
    ready: '等待处理',
    submitting: '请求处理中',
    processing: '正在开通',
    uncertain: '结果待核实，请勿重复购买',
    manual_review: '等待人工核实（不是正在开通）',
    failed_confirmed: '开通未完成，请联系管理员',
    delivered: '已开通',
    local_review: '本地状态需要核实，请联系管理员'
  };

  function formatTime(value) {
    var seconds = Number(value);
    return seconds > 0 ? new Date(seconds * 1000).toLocaleString() : '—';
  }

  function clearCredentials() {
    if (copyTimer) window.clearTimeout(copyTimer);
    copyTimer = null;
    get('user').value = '';
    get('password').value = '';
    get('secret').hidden = true;
    get('copy-status').textContent = '';
    get('user').classList.remove('is-copied');
    get('password').classList.remove('is-copied');
  }

  function clearResetErrors() {
    get('reset-username-error').textContent = '';
    get('reset-password-error').textContent = '';
    get('reset-error').textContent = '';
    get('reset-error').hidden = true;
  }

  function closeResetForm() {
    get('reset-confirm').hidden = true;
    get('reset-random').checked = true;
    get('reset-custom').hidden = true;
    get('reset-username').value = '';
    get('reset-password').value = '';
    clearResetErrors();
  }

  function validateCustomReset() {
    clearResetErrors();
    var valid = true;
    var pattern = /^[A-Za-z0-9]{8,32}$/;
    if (!pattern.test(get('reset-username').value)) {
      get('reset-username-error').textContent = '用户名需为 8–32 位字母或数字';
      valid = false;
    }
    if (!pattern.test(get('reset-password').value)) {
      get('reset-password-error').textContent = '密码需为 8–32 位字母或数字';
      valid = false;
    }
    return valid;
  }

  function invalidate() {
    generation++;
    clearCredentials();
  }

  function reset() {
    invalidate();
    available = false;
    resetAvailable = false;
    reconcileRequired = false;
    get('reset').disabled = true;
    get('copy-all').disabled = true;
    closeResetForm();
    get('ip').textContent = '—';
    get('port').textContent = '—';
    get('created').textContent = '—';
    get('expiry').textContent = '—';
    get('product').textContent = '';
    get('notice').textContent = '';
  }

  function unwrap(response) {
    if (!response || !response.data || response.data.status !== 200 ||
      !response.data.data || response.data.data.host_id !== Number(host)) {
      throw new Error('Invalid response');
    }
    return response.data.data;
  }

  function showCredentials(data, current) {
    if (current !== generation) return;
    if (data.credentials_available !== true || !data.credentials ||
      typeof data.credentials.username !== 'string' ||
      typeof data.credentials.password !== 'string') {
      throw new Error('Unavailable');
    }
    get('user').value = data.credentials.username;
    get('password').value = data.credentials.password;
    get('secret').hidden = false;
    get('copy-all').disabled = false;
  }

  async function loadCredentials(current) {
    try {
      var data = unwrap(await window.Axios.post('/ipipd/host/' + host + '/credentials', {}));
      showCredentials(data, current);
    } catch (_) {
      if (current === generation) {
        clearCredentials();
        get('status').textContent = '已开通，但当前无法读取连接凭证，请刷新后重试';
      }
    }
  }

  async function refresh() {
    reset();
    var current = generation;
    get('status').textContent = '正在读取交付状态…';
    try {
      var data = unwrap(await window.Axios.get('/ipipd/host/' + host + '/delivery'));
      if (current !== generation) return;
      get('status').textContent = labels[data.state] || '状态待核实，请联系管理员';
      get('product').textContent = data.product_name || '';
      get('notice').textContent = data.review_message || data.notice || '';
      get('ip').textContent = data.ip ? String(data.ip) : '—';
      get('port').textContent = data.port ? String(data.port) : '—';
      get('created').textContent = formatTime(data.created_at);
      get('expiry').textContent = formatTime(data.expires_at);
      available = data.credentials_available === true;
      reconcileRequired = data.credentials_reconcile_required === true;
      resetAvailable = available && !reconcileRequired && data.credentials_reset_available === true;
      get('reset').disabled = !resetAvailable;
      get('copy-all').disabled = !available || reconcileRequired;
      if (reconcileRequired) {
        clearCredentials();
        get('status').textContent = '连接信息待确认，请点击刷新';
      } else if (available) {
        await loadCredentials(current);
      } else if (data.state === 'delivered') {
        get('status').textContent += '，当前状态不可读取凭证';
      }
    } catch (_) {
      if (current === generation) {
        get('status').textContent = '暂时无法读取，请确认登录状态或稍后重试';
      }
    }
  }

  function legacyCopy(text) {
    var field = document.createElement('textarea');
    field.value = text;
    field.setAttribute('readonly', '');
    field.style.position = 'fixed';
    field.style.opacity = '0';
    document.body.appendChild(field);
    field.select();
    var copied = document.execCommand && document.execCommand('copy');
    document.body.removeChild(field);
    if (!copied) throw new Error('Copy unavailable');
  }

  async function copyValue(target, text, successMessage) {
    if (text === undefined || text === null) return;
    text = String(text);
    if (!text || text === '—') return;
    if ((target === 'user' || target === 'password') && (!available || get('secret').hidden)) return;
    try {
      try {
        if (!window.navigator || !window.navigator.clipboard || !window.navigator.clipboard.writeText) throw new Error('Clipboard unavailable');
        await window.navigator.clipboard.writeText(text);
      } catch (_) {
        legacyCopy(text);
      }
      if (copyTimer) window.clearTimeout(copyTimer);
      get('ip').classList.remove('is-copied');
      get('port').classList.remove('is-copied');
      get('user').classList.remove('is-copied');
      get('password').classList.remove('is-copied');
      get('copy-all').classList.remove('is-copied');
      get(target).classList.add('is-copied');
      get('copy-status').textContent = successMessage || '已复制';
      copyTimer = window.setTimeout(function () {
        get('ip').classList.remove('is-copied');
        get('port').classList.remove('is-copied');
        get('user').classList.remove('is-copied');
        get('password').classList.remove('is-copied');
        get('copy-all').classList.remove('is-copied');
        get('copy-status').textContent = '';
        copyTimer = null;
      }, 2000);
    } catch (_) {
      get('copy-status').textContent = '未能复制';
    }
  }

  function fullConnection() {
    if (!available || get('secret').hidden) return '';
    var values = [
      get('ip').textContent,
      get('port').textContent,
      get('user').value,
      get('password').value
    ];
    if (values.some(function (value) { return !value || value === '—'; })) return '';
    return values.join(':');
  }

  get('copy-all').addEventListener('click', function () {
    var value = fullConnection();
    if (value) copyValue('copy-all', value, '连接信息已复制');
  });
  get('ip').addEventListener('click', function () { copyValue('ip', get('ip').textContent); });
  get('port').addEventListener('click', function () { copyValue('port', get('port').textContent); });
  get('user').addEventListener('click', function () { copyValue('user', get('user').value); });
  get('password').addEventListener('click', function () { copyValue('password', get('password').value); });
  get('ip').addEventListener('keydown', function (event) {
    if (event.key === 'Enter' || event.key === ' ') copyValue('ip', get('ip').textContent);
  });
  get('port').addEventListener('keydown', function (event) {
    if (event.key === 'Enter' || event.key === ' ') copyValue('port', get('port').textContent);
  });
  get('user').addEventListener('keydown', function (event) {
    if (event.key === 'Enter' || event.key === ' ') copyValue('user', get('user').value);
  });
  get('password').addEventListener('keydown', function (event) {
    if (event.key === 'Enter' || event.key === ' ') copyValue('password', get('password').value);
  });

  get('reset').addEventListener('click', function () {
    if (!resetAvailable) return;
    closeResetForm();
    get('reset').disabled = true;
    get('reset-confirm').hidden = false;
    get('status').textContent = '请选择账号密码修改方式';
  });
  get('reset-random').addEventListener('change', function () {
    get('reset-custom').hidden = get('reset-random').checked;
    clearResetErrors();
  });
  get('reset-cancel').addEventListener('click', function () {
    closeResetForm();
    get('reset').disabled = !resetAvailable;
  });
  get('reset-confirm-submit').addEventListener('click', async function () {
    if (!resetAvailable) return;
    var random = get('reset-random').checked;
    var payload = {random:random};
    if (!random) {
      if (!validateCustomReset()) return;
      payload.username = get('reset-username').value;
      payload.password = get('reset-password').value;
    }
    invalidate();
    available = false;
    resetAvailable = false;
    get('reset').disabled = true;
    closeResetForm();
    get('reset-confirm-submit').disabled = true;
    get('reset-confirm-submit').setAttribute('aria-busy','true');
    get('status').textContent = '正在修改账号密码…';
    try {
      unwrap(await window.Axios.post('/ipipd/host/' + host + '/credentials/reset', payload));
      await refresh();
      if (available) get('status').textContent = '已开通 · 账号密码已修改并同步';
    } catch (error) {
      var response=error && error.response && error.response.data;
      var message=response && response.msg;
      reconcileRequired=!!(response && response.data && response.data.reconcile_required===true);
      available=false;
      resetAvailable=false;
      get('reset').disabled=true;
      get('copy-all').disabled=true;
      closeResetForm();
      get('status').textContent=typeof message==='string' && message!==''
        ? message
        : '账号密码修改未完成，请稍后刷新';
    } finally {
      get('reset-confirm-submit').disabled = false;
      get('reset-confirm-submit').setAttribute('aria-busy','false');
    }
  });

  async function refreshConnection() {
    if (!reconcileRequired) {
      await refresh();
      return;
    }
    get('refresh').disabled=true;
    get('status').textContent='正在确认连接信息…';
    try {
      unwrap(await window.Axios.post('/ipipd/host/' + host + '/credentials/reconcile', {}));
      reconcileRequired=false;
      await refresh();
      if (available) get('status').textContent='已开通 · 连接信息已确认';
    } catch (error) {
      var message=error && error.response && error.response.data && error.response.data.msg;
      get('status').textContent=typeof message==='string' && message!==''
        ? message
        : '连接信息暂时无法更新，请稍后再试';
    } finally {
      get('refresh').disabled=false;
    }
  }

  get('refresh').addEventListener('click', refreshConnection);

  if (!/^[1-9][0-9]{0,9}$/.test(host) || !window.Axios) {
    get('status').textContent = '页面环境未就绪，请重新登录后刷新';
    return;
  }
  refresh();
})();
