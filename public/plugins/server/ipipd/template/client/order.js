(function () {
  'use strict';
  var root = document.getElementById('ipipd-order');
  if (!root || root.dataset.initialized) return;
  root.dataset.initialized = '1';
  var id = root.dataset.productId, sequence = 0, accepted = false, adding = false;
  var optionsStatus = document.getElementById('ipipd-order-options-status');
  var region = document.getElementById('ipipd-order-region');
  var ispTypeGroup = document.getElementById('ipipd-order-isp-type');
  var line = document.getElementById('ipipd-order-line');
  var cidr = document.getElementById('ipipd-order-cidr');
  var priceElement = document.getElementById('ipipd-order-price');
  var add = document.getElementById('ipipd-order-add');
  var options = [], typeOptions = [], currencyCode = '';
  var purchase = null;
  var cycle = '', reselect = false;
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
  function selectedLine() {
    var key = valueOf(line);
    return options.find(function (item) { return (item.variant_key || item.tag) === key; }) || null;
  }
  function config() {
    var item = selectedLine() || {};
    return {product_id:Number(id),qty:1,config_options:{
      ipipd_variant_key:item.variant_key || '',
      ipipd_isp_type:item.isp_type || valueOf(ispTypeGroup),
      ipipd_line_tag:item.tag || '',
      ipipd_cidr:valueOf(cidr)
    }};
  }
  function choice(group, name, value, titleText, stock, checked, price) {
    var card = document.createElement('label'); card.className = 'ipipd-choice';
    var input = document.createElement('input'); input.type = 'radio'; input.name = name; input.value = value;
    input.checked = !!checked;
    var text = document.createElement('span'); text.className = 'ipipd-choice-text';
    var title = document.createElement('span'); title.className = 'ipipd-choice-name'; title.textContent = titleText || '随机分配';
    var count = document.createElement('span'); count.className = 'ipipd-choice-stock'; count.textContent = stock === null ? '' : '可用：' + stock;
    var amount = document.createElement('span'); amount.className = 'ipipd-choice-price';
    amount.textContent = price !== undefined && price !== null && Number(price) > 0
      ? currencyLabel() + Number(price).toFixed(2) + (cycle ? ' / ' + cycle : '')
      : '';
    text.appendChild(title); if (stock !== null) text.appendChild(count); if (amount.textContent) text.appendChild(amount);
    card.appendChild(input); card.appendChild(text); group.appendChild(card);
  }
  function clearGroup(group) { group.replaceChildren(); group._value = ''; }
  function populateResource(data) {
    var info = data && data.region ? data.region : data || {};
    var country = info.country_name || data.country_name || info.country_code || data.country_code || '—';
    var city = info.city_name || data.city_name || info.city_code || data.city_code || '—';
    region.textContent = data.product_name && city === info.city_code
      ? data.product_name : country + (city && city !== '—' ? ' - ' + city : '');
  }
  function populateCidrs(saved) {
    var current = saved === undefined ? valueOf(cidr) : saved, selected = selectedLine();
    var availableCidrs = selected && Array.isArray(selected.cidrs) ? selected.cidrs : [];
    var validCurrent = current === '' || availableCidrs.some(function (item) { return item.cidr === current; });
    reselect = !!purchase && (!validCurrent || (reselect && saved === undefined));
    var effective = validCurrent ? current : '';
    clearGroup(cidr); choice(cidr, 'ipipd-cidr', '', '随机分配', null, !reselect && effective === '');
    var shown = 0;
    var more = document.createElement('button');
    more.type = 'button'; more.textContent = '显示更多网段';
    function batch() {
      if (more.parentNode) more.remove();
      var limit = shown + 36;
      for (; shown < Math.min(limit, availableCidrs.length); shown++) {
        var item = availableCidrs[shown];
        choice(cidr, 'ipipd-cidr', item.cidr, item.cidr, item.available_count, item.cidr === effective);
      }
      if (shown < availableCidrs.length) cidr.appendChild(more);
      refreshChoiceStyles(cidr);
    }
    more.onclick = batch;
    if (effective) availableCidrs = availableCidrs.filter(function (n) { return n.cidr === effective; })
      .concat(availableCidrs.filter(function (n) { return n.cidr !== effective; }));
    batch();
    cidr._value = effective;
    setDisabled(cidr, !selected || (!reselect && !availableCidrs.length)); refreshChoiceStyles(cidr);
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
  }
  function populateLines(data, saved) {
    var selectedType=typeOptions.find(function(item){return Number(item.isp_type)===Number(valueOf(ispTypeGroup));});
    options = selectedType && Array.isArray(selectedType.options) ? selectedType.options : (Array.isArray(data.options) ? data.options : []);
    var current = saved ? saved.ipipd_variant_key || saved.ipipd_line_tag : valueOf(line); clearGroup(line);
    options.forEach(function (item) {
      var tag = item.tag;
      var title = item.line_name || item.tag_name || tag;
      if (title === tag) title = ({NONE:'普通', RECOMMENDED:'推荐', Premium:'精品'})[tag] || title;
      var key = item.variant_key || tag;
      choice(line, 'ipipd-line', key, title, item.available_count, key === current, item.sale_price);
    });
    var defaultKey = data.default_variant_key && options.some(function (item) { return (item.variant_key || item.tag) === data.default_variant_key; })
      ? data.default_variant_key
      : (options[0] && (options[0].variant_key || options[0].tag));
    var chosenKey = current && options.some(function (item) { return (item.variant_key || item.tag) === current; }) ? current : defaultKey;
    Array.from(line.querySelectorAll ? line.querySelectorAll('input') : []).forEach(function (input) { input.checked = input.value === chosenKey; });
    line._value = chosenKey || '';
    setDisabled(line, !options.length); refreshChoiceStyles(line);
    populateCidrs(saved ? saved.ipipd_cidr || '' : undefined);
    optionsStatus.textContent = options.length ? '' : '当前商品暂无可用配置。';
  }
  function restore(saved) {
    // Old grouped cart items may only contain the variant key. Never
    // substitute a default route when the saved identity is ambiguous.
    var matches = [];
    typeOptions.forEach(function (t) {
      if (saved.ipipd_isp_type && Number(t.isp_type) !== Number(saved.ipipd_isp_type)) return;
      t.options.forEach(function (o) {
        if ((o.variant_key || '') !== (saved.ipipd_variant_key || '')) return;
        if (saved.ipipd_line_tag && o.tag !== saved.ipipd_line_tag) return;
        if (!saved.ipipd_variant_key && !saved.ipipd_line_tag) return;
        matches.push(t);
      });
    });
    if (matches.length !== 1) return false;
    populateIspTypes({isp_types:typeOptions,default_isp_type:matches[0].isp_type});
    populateLines({}, saved);
    return !reselect;
  }
  function selectedStock() {
    var item = selectedLine(), network = valueOf(cidr);
    if (reselect || !item) return null;
    var count = Number(item.available_count);
    if (!network) return count;
    var subnet = (item.cidrs || []).find(function (n) { return n.cidr === network; });
    return subnet ? Math.min(count, Number(subnet.available_count)) : null;
  }
  async function loadOptions() {
    try {
      var response = await window.Axios.get('/ipipd/public/product/' + id + '/options');
      if (!response || !response.data || response.data.status !== 200 || !response.data.data) throw new Error('Unavailable');
      currencyCode = String(response.data.data.currency_code || '');
      cycle = response.data.data.cycle || '30 天';
      populateResource(response.data.data);
      populateIspTypes(response.data.data);
      populateLines(response.data.data);
      var panel = document.getElementById('ipipd-native-panel');
      if (panel && panel.mountPurchase) {
        try {
          purchase = panel.mountPurchase(root, response.data.data, config, optionsStatus, selectedStock);
        } catch (_) { purchase = null; }
        if (purchase) purchase.restoreCart(restore);
      }
      if (!purchase && root.classList) root.classList.remove('ipipd-mounting');
      quote();
    } catch (_) {
      if (root.classList) root.classList.remove('ipipd-mounting');
      optionsStatus.textContent = '配置暂时无法读取，请稍后刷新重试。';
      setDisabled(line, true); setDisabled(cidr, true); add.disabled = true;
    }
  }
  function currencyLabel() {
    var symbols = {CNY:'¥',USD:'$',HKD:'HK$',EUR:'€',GBP:'£',JPY:'¥'};
    return symbols[currencyCode] || (currencyCode ? currencyCode + ' ' : '');
  }
  function showPrice(data, total) {
    var cycle = String(data.billing_cycle || '').trim();
    if (!cycle) {
      var durationDays = Math.round(Number(data.duration) / 86400);
      if (durationDays > 0) cycle = durationDays + ' 天';
    }
    priceElement.textContent = currencyLabel() + total.toFixed(2) + (cycle ? ' / ' + cycle : '');
  }
  async function quote() {
    if (purchase) return purchase.refresh();
    var current = ++sequence; accepted = false; add.disabled = true;
    priceElement.textContent = '正在读取价格…';
    try {
      var response = await window.Axios.post('/product/' + id + '/config_option', config());
      if (current !== sequence) return;
      if (!response || !response.data || response.data.status !== 200 || !response.data.data) throw new Error('Unavailable');
      var data = response.data.data;
      var price = Number(data.price), total = data.price_total === undefined ? price : Number(data.price_total);
      if (!Number.isFinite(price) || price <= 0 || !Number.isFinite(total) || total !== price) throw new Error('Unsupported price');
      showPrice(data, total); accepted = true; add.disabled = adding;
    } catch (_) {
      if (current === sequence) {
        priceElement.textContent = '暂不可购买';
        optionsStatus.textContent = '当前配置暂不可购买，请选择其他配置。';
      }
    }
  }
  line.addEventListener('change', function () { line._value = valueOf(line); refreshChoiceStyles(line); populateCidrs(); quote(); });
  ispTypeGroup.addEventListener('change', function () { ispTypeGroup._value=valueOf(ispTypeGroup); refreshChoiceStyles(ispTypeGroup); populateLines({}); quote(); });
  cidr.addEventListener('change', function () { reselect = false; cidr._value = valueOf(cidr); refreshChoiceStyles(cidr); quote(); });
  add.addEventListener('click', async function () {
    if (!accepted || adding) return;
    adding = true; add.disabled = true;
    try {
      var response = await window.Axios.post('/cart', config());
      if (!response || !response.data || response.data.status !== 200) throw new Error('Unavailable');
      accepted = false; optionsStatus.textContent = '已加入购物车，请前往购物车核对并结算';
    } catch (error) {
      accepted = false; optionsStatus.textContent = '未能确认加入结果，请先到购物车查看，勿重复提交';
    } finally { adding = false; }
  });
  if (!/^[1-9][0-9]{0,9}$/.test(id) || !window.Axios) { optionsStatus.textContent = '页面环境未就绪，请重新登录后刷新'; return; }
  if (document.getElementById('ipipd-native-panel') && root.classList) root.classList.add('ipipd-mounting');
  add.disabled = true; loadOptions();
}());
