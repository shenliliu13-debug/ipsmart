(function () {
  'use strict';
  var root = document.getElementById('ipipd-order');
  if (!root || root.dataset.initialized) return;
  root.dataset.initialized = '1';
  var id = root.dataset.productId, sequence = 0, accepted = false, adding = false;
  var salesEnabled = root.dataset.salesEnabled === '1';
  var status = document.getElementById('ipipd-order-price');
  var optionsStatus = document.getElementById('ipipd-order-options-status');
  var region = document.getElementById('ipipd-order-region');
  var isp = document.getElementById('ipipd-order-isp');
  var ispTypeGroup = document.getElementById('ipipd-order-isp-type');
  var line = document.getElementById('ipipd-order-line');
  var cidr = document.getElementById('ipipd-order-cidr');
  var add = document.getElementById('ipipd-order-add');
  var options = [], typeOptions = [];
  function valueOf(group) {
    var checked = group.querySelector ? group.querySelector('input:checked') : null;
    return checked ? checked.value : (group._value || '');
  }
  function setDisabled(group, disabled) {
    group.setAttribute('aria-disabled', disabled ? 'true' : 'false');
    if (group.querySelectorAll) Array.from(group.querySelectorAll('input')).forEach(function (input) { input.disabled = !!disabled; });
  }
  function refreshChoiceStyles(group) {
    if (!group.querySelectorAll) return;
    Array.from(group.querySelectorAll('.ipipd-choice')).forEach(function (card) {
      var input = card.querySelector('input'); card.classList.toggle('is-selected', !!input && input.checked);
    });
  }
  function config() {
    return {product_id:Number(id),qty:1,config_options:{ipipd_isp_type:valueOf(ispTypeGroup),ipipd_line_tag:valueOf(line),ipipd_cidr:valueOf(cidr)}};
  }
  function choice(group, name, value, titleText, stock, checked) {
    var card = document.createElement('label'); card.className = 'ipipd-choice';
    var input = document.createElement('input'); input.type = 'radio'; input.name = name; input.value = value;
    input.checked = !!checked;
    var text = document.createElement('span'); text.className = 'ipipd-choice-text';
    var title = document.createElement('span'); title.className = 'ipipd-choice-name'; title.textContent = titleText || '随机分配（上游选择）';
    var count = document.createElement('span'); count.className = 'ipipd-choice-stock'; count.textContent = stock === null ? '' : '可用：' + stock;
    text.appendChild(title); if (stock !== null) text.appendChild(count); card.appendChild(input); card.appendChild(text); group.appendChild(card);
  }
  function clearGroup(group) { group.replaceChildren(); group._value = ''; }
  function populateResource(data) {
    var info = data && data.region ? data.region : data || {};
    var country = info.country_name || data.country_name || info.country_code || data.country_code || '—';
    var city = info.city_name || data.city_name || info.city_code || data.city_code || '—';
    region.textContent = country + (city && city !== '—' ? ' - ' + city : '');
    isp.textContent = data.isp_name || (Number(data.isp_type) === 2 ? '原生 IP' : Number(data.isp_type) === 1 ? '广播 IP' : '—');
  }
  function populateCidrs() {
    var current = valueOf(cidr), selected = options.find(function (item) { return item.tag === valueOf(line); });
    var availableCidrs = selected && Array.isArray(selected.cidrs) ? selected.cidrs : [];
    var validCurrent = current === '' || availableCidrs.some(function (item) { return item.cidr === current; });
    var effective = validCurrent ? current : '';
    clearGroup(cidr); choice(cidr, 'ipipd-cidr', '', '随机分配（上游选择）', null, effective === '');
    availableCidrs.forEach(function (item) {
      choice(cidr, 'ipipd-cidr', item.cidr, item.cidr, item.available_count, item.cidr === effective);
    });
    cidr._value = effective;
    setDisabled(cidr, !selected || !selected.cidrs || !selected.cidrs.length); refreshChoiceStyles(cidr);
  }
  function populateIspTypes(data) {
    var fallbackType=Number(data.isp_type)===1||Number(data.isp_type)===2?Number(data.isp_type):2;
    var fallback=[{isp_type:fallbackType,isp_name:data.isp_name|| (fallbackType===2?'原生 IP':'广播 IP'),options:Array.isArray(data.options)?data.options:[]}];
    typeOptions=Array.isArray(data.isp_types)&&data.isp_types.length?data.isp_types:fallback;
    var current=Number(valueOf(ispTypeGroup)); clearGroup(ispTypeGroup);
    var defaultType=Number(data.default_isp_type)||current||fallbackType;
    if (!typeOptions.some(function(item){return Number(item.isp_type)===defaultType;})) defaultType=Number(typeOptions[0].isp_type);
    typeOptions.forEach(function(item){ var type=Number(item.isp_type); choice(ispTypeGroup,'ipipd-isp-type',String(type),item.isp_name||(type===2?'原生 IP':'广播 IP'),null,type===defaultType); });
    ispTypeGroup._value=String(defaultType); setDisabled(ispTypeGroup,typeOptions.length<1); refreshChoiceStyles(ispTypeGroup);
    isp.textContent=(typeOptions.find(function(item){return Number(item.isp_type)===defaultType;})||{}).isp_name||'—';
  }
  function populateLines(data) {
    var selectedType=typeOptions.find(function(item){return Number(item.isp_type)===Number(valueOf(ispTypeGroup));});
    options = selectedType && Array.isArray(selectedType.options) ? selectedType.options : (Array.isArray(data.options) ? data.options : []);
    var current = valueOf(line); clearGroup(line);
    options.forEach(function (item) {
      var tag = item.tag;
      var title = item.line_name || item.tag_name || tag;
      choice(line, 'ipipd-line', tag, title, item.available_count, tag === current);
    });
    var defaultTag = data.default_tag && options.some(function (item) { return item.tag === data.default_tag; }) ? data.default_tag : (options[0] && options[0].tag);
    Array.from(line.querySelectorAll ? line.querySelectorAll('input') : []).forEach(function (input) { input.checked = input.value === (current && options.some(function (item) { return item.tag === current; }) ? current : defaultTag); });
    line._value = defaultTag || '';
    setDisabled(line, !options.length); refreshChoiceStyles(line);
    populateCidrs();
    optionsStatus.textContent = options.length ? '已读取 ' + options.length + ' 条上游线路；网段库存随上游变化。' : '当前商品没有可用线路。';
  }
  async function loadOptions() {
    try {
      var response = await window.Axios.get('/ipipd/public/product/' + id + '/options');
      if (!response || !response.data || response.data.status !== 200 || !response.data.data) throw new Error('Unavailable');
      populateResource(response.data.data);
      populateIspTypes(response.data.data);
      populateLines(response.data.data);
      if (!salesEnabled) {
        status.textContent = '线路可正常展示；当前 IPIPD 销售开关关闭，不能加入购物车。';
        add.disabled = true;
        return;
      }
      quote();
    } catch (_) {
      optionsStatus.textContent = '上游线路暂时无法读取，请刷新页面重试。';
      setDisabled(line, true); setDisabled(cidr, true); add.disabled = true;
      status.textContent = '当前线路不可用，暂不能购买。';
    }
  }
  async function quote() {
    var current = ++sequence; accepted = false; add.disabled = true;
    status.textContent = '正在查询报价…';
    try {
      var response = await window.Axios.post('/product/' + id + '/config_option', config());
      if (current !== sequence) return;
      if (!response || !response.data || response.data.status !== 200 || !response.data.data) throw new Error('Unavailable');
      var data = response.data.data;
      var price = Number(data.price), total = data.price_total === undefined ? price : Number(data.price_total);
      if (!Number.isFinite(price) || price <= 0 || !Number.isFinite(total) || total !== price) throw new Error('Unsupported price');
      status.textContent = '当前报价：' + price.toFixed(2) + '（网站结算币种） / ' + (data.billing_cycle || '原生周期');
      accepted = true; add.disabled = adding;
    } catch (error) {
      if (current === sequence) {
        var message = error && error.data && typeof error.data.msg === 'string' ? error.data.msg : '';
        status.textContent = message || '该线路或周期暂不可购买，请联系管理员';
      }
    }
  }
  line.addEventListener('change', function () { line._value = valueOf(line); refreshChoiceStyles(line); populateCidrs(); if (salesEnabled) quote(); });
  ispTypeGroup.addEventListener('change', function () { ispTypeGroup._value=valueOf(ispTypeGroup); refreshChoiceStyles(ispTypeGroup); isp.textContent=(typeOptions.find(function(item){return Number(item.isp_type)===Number(ispTypeGroup._value);})||{}).isp_name||'—'; populateLines({}); if (salesEnabled) quote(); });
  cidr.addEventListener('change', function () { cidr._value = valueOf(cidr); refreshChoiceStyles(cidr); if (salesEnabled) quote(); });
  add.addEventListener('click', async function () {
    if (!accepted || adding) return;
    adding = true; add.disabled = true;
    try {
      var response = await window.Axios.post('/cart', config());
      if (!response || !response.data || response.data.status !== 200) throw new Error('Unavailable');
      accepted = false; status.textContent = '已加入购物车，请前往购物车核对并结算';
    } catch (error) {
      accepted = false; status.textContent = '未能确认加入结果，请先到购物车查看，勿重复提交';
    } finally { adding = false; }
  });
  if (!/^[1-9][0-9]{0,9}$/.test(id) || !window.Axios) { status.textContent = '页面环境未就绪，请重新登录后刷新'; return; }
  add.disabled = true; loadOptions();
}());
