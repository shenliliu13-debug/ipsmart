(function initializeCatalog() {
  'use strict';
  // Native addon pages load the authenticated Axios client in the footer.
  // Product module fragments are injected after DOMContentLoaded and initialize immediately.
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initializeCatalog, { once: true });
    return;
  }
  const root = document.getElementById('ipipd-catalog');
  if (!root || root.dataset.initialized) return;
  root.dataset.initialized = '1';
  const element = name => root.querySelector('#ipipd-' + name);
  const state = { token: '', serverId: '', currency: 'CNY', rows: [], mode: 'catalog' };
  let directory = null, directoryServer = '', directoryRequest = 0, stopped = false, previewRequest = 0, operation = 0;
  let autoQueryTimer = 0;
  let directoryCities = [], inventoryLocations = { countries: [], cities: [] }, resultScope = '';
  const message = text => { element('message').textContent = text; };
  const errorMessage = error => {
    // IDCsmart's Axios wrapper rejects with the complete response object, so
    // the business error is in data.msg rather than error.message.
    const payload = (error && error.data) || (error && error.response && error.response.data);
    if (payload && typeof payload.msg === 'string' && payload.msg.trim()) return payload.msg.trim();
    if (error && typeof error.message === 'string' && error.message.trim()) return error.message.trim();
    return '请求未完成，请重新检查输入后重试';
  };
  const formatMoney = value => {
    if (String(value === undefined || value === null ? '' : value).trim() === '') throw new Error('价格尚未读取');
    const number = Number(value);
    if (!Number.isFinite(number)) throw new Error('价格格式异常');
    return (Math.round((number + Number.EPSILON) * 100) / 100).toFixed(2);
  };
  const parsePrice = (value, label) => {
    const raw = String(value === undefined || value === null ? '' : value).trim();
    if (!/^(0|[1-9][0-9]{0,5})(\.[0-9]{1,2})?$/.test(raw)) throw new Error(label + '需填写大于 0 且最多两位小数的金额');
    const number = Number(raw);
    if (!Number.isFinite(number) || number <= 0 || number > 999999.99) throw new Error(label + '需在 0.01–999999.99 之间');
    return { number, text: number.toFixed(2) };
  };
  const saleAtPercent = (cost, percent) => {
    const sale = Math.ceil((cost * (1 + percent / 100) + Number.EPSILON) * 100) / 100;
    if (!Number.isFinite(sale) || sale <= 0 || sale > 999999.99) throw new Error('按利润比例计算后的销售价超出允许范围');
    return sale;
  };
  const refreshRowVariantPrices = row => {
    if (!row || !row.variants) return;
    let fixed = null;
    try { fixed = row.price ? parsePrice(row.price.value, '固定价格').number : null; } catch (_) { fixed = null; }
    for (const variant of row.variants) {
      if (!variant.priceNode) continue;
      const cost = parsePrice(variant.upstreamPrice, '线路成本').number;
      let sale = null;
      if (!row.preserve && row.pricingMode === 'profit_percent') {
        try { sale = saleAtPercent(cost, Number(row.pricingValue || 0)); } catch (_) { sale = null; }
      } else if (!row.preserve && row.pricingMode === 'fixed') {
        sale = fixed;
      }
      variant.priceNode.textContent = '成本 ' + row.currency + ' ' + cost.toFixed(2) +
        (sale === null ? '' : ' → 售价 ' + row.currency + ' ' + sale.toFixed(2));
    }
  };
  const newRouteSale = (row, variant) => {
    const cost = parsePrice(variant.upstreamPrice, '新增线路成本').number;
    let sale = null, blocked = '';
    if (row.pricingMode === 'profit_percent') {
      try { sale = saleAtPercent(cost, Number(row.pricingValue || 0)); }
      catch (error) { blocked = error.message; }
    } else if (row.pricingMode === 'fixed') {
      try { sale = parsePrice(row.pricingValue, '当前固定售价').number; }
      catch (error) { blocked = error.message; }
      if (sale !== null && sale < cost) blocked = '当前固定售价低于该线路成本';
    } else {
      blocked = '已有商品缺少计价规则';
    }
    return { cost, sale, blocked };
  };
  const renderNewRoutes = row => {
    if (!row.newRouteRow) {
      row.newRouteRow = document.createElement('tr');
      row.newRouteRow.className = 'ipipd-new-routes-row';
    }
    row.newRouteRow.replaceChildren();
    if (!row.newVariants.length) {
      row.newRouteRow.hidden = true;
      return;
    }
    const appendRoutes = async variants => {
      if (!state.token) throw new Error('请先检测新增线路');
      if (!variants.length) throw new Error('请选择要添加的新增线路');
      if (variants.length > 100) throw new Error('每批最多添加 100 条线路');
      const data = await request('post', 'server/' + state.serverId + '/append', {
        preview_tokens: row.tokens,
        selected: [{ key: row.key, variants: variants.map(variant => variant.key) }]
      });
      const item = (data.items || []).find(entry => entry.key === row.key);
      if (!item) throw new Error('添加线路未返回结果，请重新检测');
      const added = new Set(variants.map(variant => variant.key));
      row.newVariants = row.newVariants.filter(entry => !added.has(entry.key));
      if (state.mode === 'detect' && !row.newVariants.length) row.tr.hidden = true;
      renderNewRoutes(row);
      message('已向商品 #' + item.product_id + ' 添加 ' + item.appended + ' 条新线路；现有线路、售价和订单保持不变。');
    };
    row.newRouteRow.hidden = false;
    const cell = document.createElement('td');
    cell.colSpan = 6;
    const box = document.createElement('div');
    box.className = 'ipipd-new-routes';
    const heading = document.createElement('strong');
    heading.textContent = '新增线路';
    box.appendChild(heading);
    for (const variant of row.newVariants) {
      const line = document.createElement('div');
      line.className = 'ipipd-new-route';
      const tag = directory && directory.tags.find(item => item.code === variant.tag);
      const label = document.createElement('span');
      label.className = 'ipipd-new-route-name';
      label.textContent = [
        Number(variant.ispType) === 2 ? '原生' : Number(variant.ispType) === 1 ? '广播' : '未知',
        tag ? tag.name : (variant.tag || variant.businessType),
        '可用 ' + variant.availableCount
      ].join(' / ');
      const price = document.createElement('span');
      price.className = 'ipipd-new-route-price';
      const calculated = newRouteSale(row, variant);
      price.textContent = '成本 ' + row.currency + ' ' + calculated.cost.toFixed(2) +
        (calculated.sale === null ? '' : ' → 售价 ' + row.currency + ' ' + calculated.sale.toFixed(2));
      if (calculated.blocked) price.textContent += '（' + calculated.blocked + '）';
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'ipipd-button ipipd-button-primary ipipd-append-route';
      button.textContent = '添加线路';
      button.disabled = !!calculated.blocked;
      button.setAttribute('aria-label', '添加线路 ' + label.textContent);
      button.addEventListener('click', () => run(() => appendRoutes([variant])));
      line.appendChild(label);
      line.appendChild(price);
      line.appendChild(button);
      box.appendChild(line);
    }
    const eligible = row.newVariants.filter(variant => !newRouteSale(row, variant).blocked);
    if (eligible.length > 1) {
      const actions = document.createElement('div');
      actions.className = 'ipipd-new-routes-actions';
      const all = document.createElement('button');
      all.type = 'button';
      all.className = 'ipipd-button ipipd-append-route-all';
      all.textContent = '全部添加（' + eligible.length + '）';
      all.disabled = eligible.length > 100;
      all.setAttribute('aria-label', '添加全部可添加的新增线路');
      all.addEventListener('click', () => run(() => appendRoutes(eligible)));
      actions.appendChild(all);
      box.appendChild(actions);
    }
    cell.appendChild(box);
    row.newRouteRow.appendChild(cell);
  };
  const selectedNewRows = () => state.rows.filter(row => !row.tr.hidden && row.checkbox.checked && !row.preserve);
  const applySelectedPricing = () => {
    const rows = selectedNewRows();
    if (!rows.length) throw new Error('请先勾选本次要导入的新商品');
    const values = [];
    if (element('profit-mode').checked) {
      const raw = String(element('profit-percent').value || '').trim();
      if (!/^(0|[1-9][0-9]{0,5})(\.[0-9]{1,2})?$/.test(raw)) throw new Error('利润比例需填写 0 或最多两位小数的正数');
      const percent = Number(raw);
      if (!Number.isFinite(percent) || percent < 0 || percent > 999999) throw new Error('利润比例需在 0–999999% 之间');
      for (const row of rows) {
        const sales = row.variants.map(variant => saleAtPercent(parsePrice(variant.upstreamPrice, '线路成本').number, percent));
        values.push([row, Math.min(...sales).toFixed(2), percent.toFixed(2)]);
      }
      for (const [row, sale, value] of values) {
        row.price.value = sale; row.pricingMode = 'profit_percent'; row.pricingValue = value;
        refreshRowVariantPrices(row);
      }
      element('pricing-summary').textContent = '已按每条线路自己的成本加 ' + percent.toFixed(2) + '% 计算售价；商品起售价取组内最低线路售价。';
      return;
    }
    const fixed = parsePrice(element('fixed-price').value, '固定价格');
    for (const row of rows) {
      const upstream = parsePrice(row.upstreamPrice, '上游价格');
      if (fixed.number < upstream.number) throw new Error('固定价格不得低于已选商品的上游价格');
      values.push(row);
    }
    for (const row of values) {
      row.price.value = fixed.text; row.pricingMode = 'fixed'; row.pricingValue = fixed.text;
      refreshRowVariantPrices(row);
    }
    element('pricing-summary').textContent = '已将 ' + rows.length + ' 个新商品组设置为整组固定价 ' + state.currency + ' ' + fixed.text + '。';
  };
  const updateSelectAll = () => {
    const master = element('select-all');
    const candidates = state.rows.filter(row => !row.tr.hidden && !row.checkbox.disabled);
    const selected = candidates.filter(row => row.checkbox.checked).length;
    const selectedNew = selectedNewRows().length;
    master.disabled = state.mode === 'detect' || !state.token || !candidates.length;
    master.checked = !!candidates.length && selected === candidates.length;
    master.indeterminate = selected > 0 && selected < candidates.length;
    element('selection-summary').textContent = candidates.length ? '已选 ' + selected + '/' + candidates.length + ' 项' +
      (selected > 100 ? '；每批最多 100 项，请取消部分勾选后导入。' : '；每批最多导入 100 项。') : '';
    element('apply-pricing').disabled = state.mode === 'detect' || !state.token || !selectedNew;
    element('import').disabled = state.mode === 'detect' || !state.token || !selected || selected > 100;
  };
  const invalidate = (clearLocations = false) => {
    previewRequest++;
    state.token = ''; state.mode = 'catalog'; state.rows = []; element('rows').replaceChildren(); element('import').disabled = true;
    element('apply-pricing').disabled = true;
    element('pricing-summary').textContent = '尚未应用批量计价；新商品按各线路成本作为售价。';
    if (clearLocations) { clearInventoryFilters(); element('directory-summary').textContent = '等待当前接口的可用地区摘要。'; }
    updateSelectAll();
  };
  const request = async (method, path, data) => {
    if (typeof Axios === 'undefined') throw new Error('请从 IDCsmart 后台“IPIPD 上游管理”或商品模块配置页打开本页');
    const response = await Axios({ method, url: '/ipipd/' + path, data });
    if (!response || !response.data || response.data.status !== 200) throw new Error((response && response.data && response.data.msg) || '请求未成功');
    return response.data.data;
  };
  const run = async action => {
    const current = ++operation;
    element('fields').disabled = true;
    try { await action(); }
    catch (error) {
      if (current === operation) {
        message(errorMessage(error));
        if (typeof element('message').scrollIntoView === 'function') {
          element('message').scrollIntoView({ block: 'center', behavior: 'smooth' });
        }
      }
    }
    finally { if (current === operation) element('fields').disabled = false; }
  };
  const option = (parent, value, label) => {
    const node = document.createElement('option'); node.value = String(value); node.textContent = label; parent.appendChild(node);
  };
  const searchable = {
    country: { input: 'country-search', list: 'country-options', active: -1 },
    city: { input: 'city-search', list: 'city-options', active: -1 }
  };
  const closeSearchable = name => {
    const control = searchable[name];
    if (!control) return;
    control.active = -1;
    element(control.input).setAttribute('aria-expanded', 'false');
    element(control.input).setAttribute('aria-activedescendant', '');
    element(control.list).hidden = true;
  };
  const syncSearchable = name => {
    const control = searchable[name];
    if (!control) return;
    const select = element(name), input = element(control.input), list = element(control.list);
    const selected = Array.from(select.children).find(item => String(item.value) === String(select.value));
    input.disabled = !!select.disabled;
    input.value = selected && selected.value ? selected.textContent : '';
    input.placeholder = select.disabled
      ? '选择接口后可搜索' + (name === 'country' ? '国家 / 地区' : '城市')
      : (name === 'country' ? '搜索或选择国家 / 地区' : '搜索或选择城市');
    list.replaceChildren();
    closeSearchable(name);
  };
  const chooseSearchable = (name, choice) => {
    if (!choice) return;
    const select = element(name), input = element(searchable[name].input);
    const value = choice.dataset ? choice.dataset.value : choice.getAttribute('data-value');
    select.value = value;
    input.value = value ? choice.textContent : '';
    closeSearchable(name);
    if (typeof Event === 'function') {
      select.dispatchEvent(new Event('input', { bubbles: true }));
      select.dispatchEvent(new Event('change', { bubbles: true }));
    }
  };
  const renderSearchable = (name, keyword = '') => {
    const control = searchable[name];
    const select = element(name), input = element(control.input), list = element(control.list);
    if (select.disabled) {
      closeSearchable(name);
      return;
    }
    const query = String(keyword || '').trim().toLocaleLowerCase();
    const matches = Array.from(select.children).filter(item => {
      if (!query) return true;
      return String(item.textContent || '').toLocaleLowerCase().includes(query);
    });
    list.replaceChildren();
    control.active = -1;
    if (!matches.length) {
      const empty = document.createElement('span');
      empty.className = 'ipipd-searchable-empty';
      empty.textContent = '没有匹配的地区';
      list.appendChild(empty);
    }
    matches.forEach((item, index) => {
      const choice = document.createElement('span');
      choice.className = 'ipipd-searchable-option';
      choice.setAttribute('role', 'option');
      choice.setAttribute('data-value', String(item.value));
      choice.dataset.value = String(item.value);
      choice.setAttribute('aria-selected', String(String(item.value) === String(select.value)));
      choice.textContent = item.textContent;
      const choose = event => {
        if (event && typeof event.preventDefault === 'function') event.preventDefault();
        chooseSearchable(name, choice);
      };
      choice.addEventListener('mousedown', choose);
      choice.addEventListener('click', choose);
      if (index === control.active) choice.className += ' is-active';
      list.appendChild(choice);
    });
    list.hidden = false;
    input.setAttribute('aria-expanded', 'true');
    input.setAttribute('aria-activedescendant', '');
  };
  const moveSearchable = (name, direction) => {
    const control = searchable[name];
    const list = element(control.list);
    const choices = Array.from(list.children).filter(item => item.className && String(item.className).includes('ipipd-searchable-option'));
    if (!choices.length) return;
    control.active = direction > 0
      ? (control.active + 1) % choices.length
      : (control.active <= 0 ? choices.length - 1 : control.active - 1);
    choices.forEach((choice, index) => {
      choice.className = 'ipipd-searchable-option' + (index === control.active ? ' is-active' : '');
    });
    const active = choices[control.active];
    active.setAttribute('id', 'ipipd-' + name + '-option-' + control.active);
    element(control.input).setAttribute('aria-activedescendant', active.id);
  };
  const chooseActiveSearchable = name => {
    const control = searchable[name];
    const list = element(control.list);
    const choices = Array.from(list.children).filter(item => item.className && String(item.className).includes('ipipd-searchable-option'));
    if (!choices.length) return;
    const target = control.active >= 0 ? choices[control.active] : choices[0];
    chooseSearchable(name, target);
  };
  Object.entries(searchable).forEach(([name, control]) => {
    const input = element(control.input);
    input.addEventListener('focus', () => {
      if (!input.disabled) renderSearchable(name, '');
      if (input.value && typeof input.select === 'function') input.select();
    });
    input.addEventListener('click', () => {
      if (!input.disabled) renderSearchable(name, '');
      if (input.value && typeof input.select === 'function') input.select();
    });
    input.addEventListener('input', () => {
      if (!input.disabled) renderSearchable(name, input.value);
    });
    input.addEventListener('keydown', event => {
      if (event.key === 'ArrowDown') {
        event.preventDefault();
        if (element(control.list).hidden) renderSearchable(name, '');
        moveSearchable(name, 1);
      } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        if (element(control.list).hidden) renderSearchable(name, '');
        moveSearchable(name, -1);
      } else if (event.key === 'Enter') {
        event.preventDefault();
        chooseActiveSearchable(name);
      } else if (event.key === 'Escape') {
        event.preventDefault();
        closeSearchable(name);
      }
    });
    input.addEventListener('blur', () => closeSearchable(name));
  });
  const pricingLink = (parent, id, label) => {
    if (!/^[1-9][0-9]*$/.test(String(id))) return;
    const link = document.createElement('a');
    const path = window.location && window.location.pathname ? window.location.pathname.split('/')[1] : 'gkctlrjs';
    link.href = '/' + path + '/product_detail.htm?id=' + id;
    link.textContent = label; parent.appendChild(link);
  };
  const serverId = () => {
    const value = element('server').value;
    if (!/^[1-9][0-9]*$/.test(value)) throw new Error('请先选择已配置的 IPIPD 接口');
    return value;
  };
  const cities = () => {
    const selected = element('city').value;
    element('city').replaceChildren(); option(element('city'), '', element('country').value ? '不限城市（当前国家）' : '请选择城市（可选）');
    for (const city of inventoryLocations.cities.filter(c => !element('country').value || c.country_code === element('country').value)) {
      option(element('city'), city.code, city.country_name + '-' + city.name);
    }
    element('city').value = inventoryLocations.cities.some(c => c.code === selected && (!element('country').value || c.country_code === element('country').value)) ? selected : '';
    syncSearchable('city');
  };
  const clearInventoryFilters = () => {
    inventoryLocations = { countries: [], cities: [] };
    for (const field of ['country', 'city']) {
      element(field).replaceChildren(); option(element(field), '', '选择接口后自动加载');
      element(field).value = ''; element(field).disabled = true;
    }
    syncSearchable('country');
    syncSearchable('city');
  };
  const populateDirectoryFilters = () => {
    if (!directory) return;
    directoryCities = Array.isArray(directory.cities) ? directory.cities.slice() : [];
    inventoryLocations = { countries: Array.isArray(directory.countries) ? directory.countries.slice() : [], cities: directoryCities.slice() };
    const selectedCountry = element('country').value, selectedCity = element('city').value;
    element('country').replaceChildren(); option(element('country'), '', '请选择国家 / 地区');
    for (const item of inventoryLocations.countries) option(element('country'), item.code, item.name || item.code);
    element('country').value = inventoryLocations.countries.some(item => item.code === selectedCountry) ? selectedCountry : '';
    element('country').disabled = !inventoryLocations.countries.length;
    syncSearchable('country');
    cities();
    element('city').value = inventoryLocations.cities.some(item => item.code === selectedCity && (!element('country').value || item.country_code === element('country').value)) ? selectedCity : '';
    element('city').disabled = !inventoryLocations.cities.length;
    syncSearchable('city');
    element('directory-summary').textContent = '上游可用地区摘要：' + inventoryLocations.countries.length + ' 个国家 / 地区、' + directoryCities.length + ' 个城市。选择国家或城市后会自动查询全部线路。';
  };
  const loadDirectory = async id => {
    const requestId = ++directoryRequest;
    message('正在读取当前接口的可用地区摘要…');
    const data = await request('get', 'server/' + id + '/directory?ispType=' + encodeURIComponent(element('isp').value) + '&tag=' + encodeURIComponent(element('tag').value));
    // A fast interface switch can leave two directory requests in flight. Never
    // let the slower response from the old interface overwrite the current one.
    if (requestId !== directoryRequest || String(id) !== String(element('server').value)) return false;
    if (data.source !== 'available_locations_summary') throw new Error('可用地区摘要尚未就绪，请更新 IPIPD 模块；不会退回全量地区扫描');
    const tag = element('tag').value;
    directory = data; directoryServer = id;
    element('tag').replaceChildren(); option(element('tag'), '', '全部渠道标签');
    for (const item of data.tags) option(element('tag'), item.code, item.name || item.code);
    element('tag').value = data.tags.some(t => t.code === tag) ? tag : '';
    populateDirectoryFilters();
    message(data.countries.length ? '可用地区已加载，请选择国家或城市；随后会自动查询全部线路。' : '当前接口和线路、标签下没有有库存地区；未扫描其他国家。');
    return true;
  };
  const renderRows = (rows, token, expires) => {
    for (const row of rows) {
      let variants = Array.isArray(row.variants) ? row.variants.slice() : [];
      if (!variants.length && !row.existing_product_id && !row.legacy_migration) {
        variants = [{
          key: row.key,
          businessType: row.resource.businessType,
          ispType: row.resource.ispType,
          tag: row.resource.tag,
          available_count: row.available_count,
          upstream_price: row.upstream_price,
          currency: row.currency
        }];
      }
      if (!Number.isInteger(row.available_count) || row.available_count <= 0 || row.active === false) continue;
      const tr = document.createElement('tr');
      const cell = text => { const td = document.createElement('td'); if (text !== undefined) td.textContent = text; tr.appendChild(td); return td; };
      const checkbox = document.createElement('input'); checkbox.type = 'checkbox'; checkbox.setAttribute('aria-label', '选择 ' + row.name); cell().appendChild(checkbox);
      checkbox.addEventListener('change', updateSelectAll);
      checkbox.disabled = true; // Partial or interrupted previews must not be selectable.
      const preserve = !!row.existing_product_id;
      const country = directory && directory.countries.find(c => c.code === row.resource.countryCode);
      const city = directory && directory.cities.find(c => c.code === row.resource.cityCode);
      const countryName = country ? country.name : row.resource.countryCode;
      const cityName = (city && city.name) || row.city_name || row.resource.cityCode;
      const placeName = countryName + '-' + cityName;
      checkbox.setAttribute('aria-label', '选择 ' + placeName);
      const name = document.createElement('input'); name.value = preserve ? (row.existing_product_name || '') : placeName;
      if (preserve && !row.existing_product_name) name.placeholder = '名称未读取，请重新查询';
      name.disabled = preserve; name.maxLength = 100; name.setAttribute('aria-label', '本地商品名称');
      const nameCell = cell(); nameCell.appendChild(name);
      if (preserve) {
        const note = document.createElement('small'); note.className = 'ipipd-name-note';
        note.textContent = '已导入，保留自定义名称'; nameCell.appendChild(note);
      }
      const resourceCell = cell();
      const variantViews = [];
      for (const variant of variants) {
        const tag = directory && directory.tags.find(t => t.code === variant.tag);
        const line = document.createElement('span');
        line.className = 'ipipd-group-variant';
        line.textContent = [
          Number(variant.ispType) === 2 ? '原生' : Number(variant.ispType) === 1 ? '广播' : '未知',
          tag ? tag.name : (variant.tag || variant.businessType),
          '可用 ' + variant.available_count
        ].join(' / ');
        resourceCell.appendChild(line);
        const priceNode = document.createElement('small');
        priceNode.className = 'ipipd-variant-price';
        resourceCell.appendChild(priceNode);
        variantViews.push({ priceNode });
      }
      resourceCell.setAttribute('title', variants.map(variant => [row.resource.countryCode,row.resource.cityCode,variant.businessType,variant.ispType,variant.tag].join(' / ')).join('\n'));
      cell(String(row.available_count));
      const upstreamText = row.upstream_price ? formatMoney(row.upstream_price) : '';
      const rowCurrency = row.currency || state.currency;
      cell(row.existing_product_id ? '—' : rowCurrency + ' ' + upstreamText + ' / 30 天');
      let price = null;
      const priceCell = cell();
      if (row.existing_product_id) {
        pricingLink(priceCell, row.existing_product_id, '#' + row.existing_product_id + ' 已导入，保留原价');
      } else {
        price = document.createElement('input');
        price.type = 'number'; price.min = upstreamText || '0.01'; price.max = '999999.99'; price.step = '0.01';
        price.className = 'ipipd-price-input'; price.value = upstreamText;
        price.setAttribute('aria-label', '销售价格');
        price.addEventListener('input', () => {
          const current = state.rows.find(item => item.key === row.key);
          if (current) {
            current.pricingMode = 'fixed'; current.pricingValue = price.value;
            refreshRowVariantPrices(current);
          }
          element('pricing-summary').textContent = '已手工调整该商品组统一售价；确认导入时以本表最终价格为准。';
        });
        priceCell.appendChild(price);
        const note = document.createElement('small'); note.className = 'ipipd-price-note'; note.textContent = '导入后直接上架';
        priceCell.appendChild(note);
      }
      const tokens = Array.isArray(row.preview_tokens) ? row.preview_tokens.slice() : (token ? [token] : []);
      const rowExpires = row.expires_at || expires;
      element('rows').appendChild(tr);
      const rowState = { key: row.key, checkbox, name, preserve, productId: row.existing_product_id, tokens, token: tokens[0] || '', expires: rowExpires, tr,
        countryCode: row.resource.countryCode, cityCode: row.resource.cityCode, countryName, cityName,
        upstreamPrice: upstreamText, currency: rowCurrency, price,
        variants: variants.map(variant => ({
          key: variant.key, businessType: variant.businessType, ispType: variant.ispType, tag: variant.tag,
          availableCount: variant.available_count, upstreamPrice: formatMoney(variant.upstream_price),
          query: { cityCode: row.resource.cityCode, ispType: variant.ispType, tag: variant.tag, businessType: variant.businessType }
        })),
        newVariants: (Array.isArray(row.new_variants) ? row.new_variants : []).map(variant => ({
          key: variant.key, businessType: variant.businessType, ispType: variant.ispType, tag: variant.tag,
          availableCount: variant.available_count, upstreamPrice: formatMoney(variant.upstream_price)
        })),
        pricingMode: row.existing_product_id && row.pricing ? row.pricing.mode : 'profit_percent',
        pricingValue: row.existing_product_id && row.pricing
          ? String(row.pricing.mode === 'fixed' ? (row.pricing.current_product_price || row.pricing.value) : row.pricing.value)
          : '0.00' };
      rowState.variants.forEach((variant, index) => { variant.priceNode = variantViews[index] && variantViews[index].priceNode; });
      state.rows.push(rowState);
      refreshRowVariantPrices(rowState);
      if (rowState.newVariants.length) {
        renderNewRoutes(rowState);
        element('rows').appendChild(rowState.newRouteRow);
      }
    }
    updateSelectAll();
  };
  element('select-all').addEventListener('change', () => {
    if (!state.token) { updateSelectAll(); return; }
    const checked = !!element('select-all').checked;
    for (const row of state.rows) if (!row.tr.hidden && !row.checkbox.disabled) row.checkbox.checked = checked;
    updateSelectAll();
  });
  element('apply-pricing').addEventListener('click', () => run(() => { applySelectedPricing(); }));
  const clearAutoQuery = () => {
    if (!autoQueryTimer) return;
    clearTimeout(autoQueryTimer);
    autoQueryTimer = 0;
  };
  const scheduleAutoQuery = () => {
    clearAutoQuery();
    if (!element('server').value || (!element('country').value && !element('city').value)) return;
    autoQueryTimer = setTimeout(() => {
      autoQueryTimer = 0;
      run(() => queryInventory('catalog'));
    }, 700);
  };
  element('country').addEventListener('input', () => {
    clearAutoQuery();
    cities();
    invalidate();
    message(element('country').value
      ? '已选择国家，将在 0.7 秒后自动查询；如需查询全国可直接等待。'
      : '请选择国家 / 地区或城市。');
  });
  element('country').addEventListener('change', scheduleAutoQuery);
  element('city').addEventListener('input', () => {
    clearAutoQuery();
    invalidate();
    message(element('city').value
      ? '已选择城市，将在 0.7 秒后自动查询全部 ISP 和渠道标签。'
      : '已切换为不限城市，将查询当前国家的全部城市。');
  });
  element('city').addEventListener('change', scheduleAutoQuery);
  const handleServerChange = () => {
    clearAutoQuery();
    directory = null; directoryServer = ''; directoryRequest++;
    invalidate(true); operation++;
    message(element('server').value ? '接口已切换，正在自动读取可用地区摘要…' : '请先选择上游接口');
    if (element('server').value) return run(() => loadDirectory(serverId()));
    element('fields').disabled = false;
  };
  element('server').addEventListener('change', handleServerChange);
  for (const field of ['isp', 'tag']) element(field).addEventListener('input', () => {
    clearAutoQuery();
    // Filter changes invalidate the price preview, but keep the selected
    // geography. loadDirectory will clear it only when the new filter no
    // longer contains that country or city.
    directory = null; directoryServer = ''; directoryRequest++; invalidate();
    if (element('server').value) return run(() => loadDirectory(serverId()));
  });
  element('dictionaries').addEventListener('click', () => run(async () => { invalidate(true); await loadDirectory(serverId()); }));
  element('stop').addEventListener('click', () => { stopped = true; message('正在停止；等待当前只读请求结束。已显示的部分结果不能导入。'); });
  async function queryInventory(mode = 'catalog') {
    clearAutoQuery();
    const detectOnly = mode === 'detect';
    const selectedCountry = element('country').value, selectedCity = element('city').value;
    invalidate(); state.mode = mode; const id = serverId();
    const revision = previewRequest;
    if (!selectedCountry && !selectedCity) throw new Error('请先选择国家 / 地区或城市，再查询库存；不会自动扫描全部国家');
    if ((!directory || String(directoryServer) !== String(id)) && !await loadDirectory(id)) return;
    const selectedCountryName = directory.countries.find(c => c.code === selectedCountry);
    const selectedCityName = directory.cities.find(c => c.code === selectedCity);
    if ((selectedCountry && !selectedCountryName) || (selectedCity && (!selectedCityName ||
        (selectedCountry && selectedCityName.country_code !== selectedCountry)))) {
      throw new Error('所选地区已不在最新上游目录中或国家与城市不匹配，请重新选择；未请求库存');
    }
    if (!selectedCountry && !selectedCity) throw new Error('请先选择国家 / 地区或城市，再查询库存；不会自动扫描全部国家');
    const scopes = selectedCity ? [{ cityCode: selectedCity }] : [{ countryCode: selectedCountry }];
    if (!scopes.length) throw new Error('上游没有返回可查询的国家 / 地区');
    const tags = element('tag').value
      ? [element('tag').value]
      : (directory.tags.length ? directory.tags.map(t => t.code) : ['NONE']);
    const isps = element('isp').value ? [element('isp').value] : ['1', '2'];
    const total = scopes.length * tags.length * isps.length;
    if (!total) throw new Error('上游没有返回可查询的地区或分类');
    const scope = (selectedCityName ? selectedCityName.country_name + '-' + selectedCityName.name : (selectedCountryName ? selectedCountryName.name : '全部上游地区')) + '；' +
      (element('isp').value === '2' ? '原生' : element('isp').value === '1' ? '广播' : '全部线路') + '；' +
      (element('tag').value ? '标签 ' + element('tag').value : '全部标签') + '；不按业务类型展开';
    let done = 0, omittedUnpriced = 0; const seen = new Set(), collected = new Map(); stopped = false; element('stop').hidden = false;
    const queries = [];
    for (const geography of scopes) for (const isp of isps) for (const tag of tags) {
      queries.push(Object.assign({}, geography, { ispType: isp, tag }));
    }
    const fetchQuery = async (query, batchPosition, batchSize) => {
        if (stopped) throw new Error('查询已停止（' + done + '/' + total + '）。当前仅为部分结果，不允许导入；可缩小筛选范围重新查询。');
        message((detectOnly ? '正在检测新增线路 ' : '正在查询 ') +
          Math.min(done + batchPosition + 1, total) + '/' + total +
          '；本批 ' + batchSize + ' 组并行；已找到 ' + collected.size + ' 个商品组。范围：' + scope + '。可点击右下角停止。');
        let data;
        try { data = await request('post', 'server/' + id + '/preview', query); }
        catch (error) { throw new Error('查询未完成（' + done + '/' + total + '），不能导入部分结果。' + errorMessage(error)); }
        done++;
        return data;
    };
    const absorb = data => {
      omittedUnpriced += Number(data.omitted_unpriced_variants) || 0;
      for (const row of data.rows) {
        let variants = Array.isArray(row.variants) ? row.variants.slice() : [];
        if (!variants.length && !row.existing_product_id && !row.legacy_migration) {
          variants = [{
            key: row.key, businessType: row.resource.businessType, ispType: row.resource.ispType,
            tag: row.resource.tag, available_count: row.available_count,
            upstream_price: row.upstream_price, currency: row.currency
          }];
        }
        let group = collected.get(row.key);
        if (!group) {
          group = {...row, variants: [], new_variants: [], preview_tokens: [], expires_at: data.expires_at};
          collected.set(row.key, group);
        } else if (!group.existing_product_id && row.existing_product_id) {
          group.existing_product_id = row.existing_product_id;
          group.existing_product_name = row.existing_product_name || '';
          group.legacy_migration = !!row.legacy_migration;
          group.legacy_source_key = row.legacy_source_key || '';
        } else if (group.existing_product_id && row.existing_product_id &&
          String(group.existing_product_id) !== String(row.existing_product_id)) {
          throw new Error('该城市有多个旧版分线路商品，已停止汇总，请先人工处理');
        }
        group.preview_tokens.push(data.preview_token);
        group.expires_at = Math.min(group.expires_at, data.expires_at);
        const appendVariant = (target, variant) => {
          if (!variant || typeof variant.key !== 'string' || seen.has(variant.key)) throw new Error('上游返回重复线路，已停止汇总');
          seen.add(variant.key);
          const rawCost = String(variant.upstream_price ?? '').trim();
          const cost = Number(rawCost);
          if (rawCost === '' || !Number.isFinite(cost) || cost <= 0) {
            omittedUnpriced++;
            return;
          }
          target.push(variant);
          group.available_count = Math.max(group.available_count || 0, variant.available_count);
          group.upstream_price = Math.max(Number(group.upstream_price) || 0, cost).toFixed(2);
          if (group.currency && variant.currency && group.currency !== variant.currency) throw new Error('同一商品组的线路币种不一致');
          group.currency = variant.currency || group.currency;
        };
        for (const variant of variants) appendVariant(group.variants, variant);
        for (const variant of Array.isArray(row.new_variants) ? row.new_variants : []) appendVariant(group.new_variants, variant);
        if (!group.variants.length && !group.new_variants.length) collected.delete(row.key);
      }
      if (seen.size > 10000) throw new Error('线路超过本页安全上限，未完成查询，请缩小范围');
    };
    try {
      const concurrency = 2;
      for (let offset = 0; offset < queries.length; offset += concurrency) {
        if (stopped) throw new Error('查询已停止（' + done + '/' + total + '）。当前仅为部分结果，不允许导入；可缩小筛选范围重新查询。');
        const batch = queries.slice(offset, offset + concurrency);
        // One request per region/ISP/tag. Keep the upstream-selected business code in
        // the immutable preview for procurement; never enumerate business types.
        const dataItems = await Promise.all(batch.map((query, index) => fetchQuery(query, index, batch.length)));
        if (revision !== previewRequest || String(id) !== String(element('server').value)) return;
        for (const data of dataItems) absorb(data);
      }
      if (stopped) throw new Error('查询已停止，部分结果不能导入');
      let resultRows = Array.from(collected.values());
      if (detectOnly) resultRows = resultRows.filter(row => row.existing_product_id &&
        Array.isArray(row.new_variants) && row.new_variants.length);
      renderRows(resultRows);
      state.token = 'complete'; state.serverId = id; element('import').disabled = !state.rows.length;
      for (const row of state.rows) row.checkbox.disabled = detectOnly;
      updateSelectAll();
      if (detectOnly) {
        const newCount = resultRows.reduce((count, row) => count + row.new_variants.length, 0);
        message(newCount
          ? '检测完成：发现 ' + resultRows.length + ' 个已导入商品、共 ' + newCount + ' 条新增线路。请手动添加需要的线路。'
          : '检测完成：未发现新增线路。本次只执行了你手动触发的查询。');
      } else {
        message('查询完成 ' + done + '/' + total + '，合并为 ' + state.rows.length + ' 个有库存商品组。范围：' + scope + '。' +
          (omittedUnpriced ? '已跳过 ' + omittedUnpriced + ' 条缺少可信上游价格的线路，这些线路不会导入。' : '') +
          '未查询其他环境。库存不预留；过期的所选商品组会在导入前重新核实。');
      }
    } finally { if (revision === previewRequest) element('stop').hidden = true; }
  }
  element('preview').addEventListener('click', () => run(queryInventory));
  element('detect-new').addEventListener('click', () => run(() => queryInventory('detect')));
  element('import').addEventListener('click', () => run(async () => {
    if (!state.token) throw new Error('请先查询预览');
    if (!element('group').value) throw new Error('请选择二级商品分组');
    const selectedRows = state.rows.filter(row => !row.tr.hidden && row.checkbox.checked);
    const selected = selectedRows.map(row => {
      if (row.preserve) return { key: row.key, preserve: true };
      const sale = parsePrice(row.price.value, '销售价格');
      if (row.pricingMode === 'profit_percent') {
        const percent = Number(row.pricingValue);
        for (const variant of row.variants) {
          const cost = parsePrice(variant.upstreamPrice, '线路成本').number;
          if (saleAtPercent(cost, percent) < cost) throw new Error('线路销售价格不得低于成本：' + row.name.value.trim());
        }
      } else {
        const upstream = parsePrice(row.upstreamPrice, '上游价格');
        if (sale.number < upstream.number) throw new Error('固定价格不得低于组内最高成本：' + row.name.value.trim());
      }
      return { key: row.key, name: row.name.value.trim(), pricing_mode: row.pricingMode || 'fixed', pricing_value: row.pricingValue || sale.text };
    });
    if (!selected.length || selected.length > 100) throw new Error('每批请选择 1–100 个商品组');
    const existing = selectedRows.filter(row => row.preserve);
    const confirmation = existing.length
      ? '所选 ' + selected.length + ' 项中有 ' + existing.length + ' 项已经导入（商品 ' +
        existing.map(row => '#' + row.productId).join('、') +
        '）。是否确认继续？现有名称、价格、分组和上下架状态会保留，不会重复创建商品；新城市商品组按线路售价直接上架。'
      : '确认将 ' + selected.length + ' 个城市商品组导入并直接上架，每个城市只创建一个商品，客户按所选线路结算？';
    if (!window.confirm(confirmation)) return;
    const refreshSelected = selectedRows.some(row => !row.expires || row.expires * 1000 <= Date.now() + 60000);
    for (const row of selectedRows) {
      if (refreshSelected) {
        message('正在重新核实所选过期资源的库存，不会下单…');
        const freshVariants = new Map(), freshTokens = [];
        let freshCurrency = '';
        for (const variant of row.variants) {
          const fresh = await request('post', 'server/' + state.serverId + '/preview', variant.query);
          freshTokens.push(fresh.preview_token);
          const freshRow = fresh.rows.find(item => item.key === row.key);
          if (!freshRow) throw new Error('所选商品组已无库存或条件发生变化；未导入，请重新查询');
          freshCurrency = freshRow.currency || freshCurrency;
          for (const item of freshRow.variants || []) freshVariants.set(item.key, item);
        }
        for (const variant of row.variants) {
          const freshVariant = freshVariants.get(variant.key);
          if (!freshVariant || formatMoney(freshVariant.upstream_price) !== variant.upstreamPrice) {
            throw new Error('上游线路已变化，请重新查询并确认线路售价；本次未导入');
          }
        }
        if ((freshCurrency || state.currency) !== row.currency) throw new Error('上游币种已变化，请重新查询后再导入');
        row.tokens = Array.from(new Set(freshTokens)); row.token = row.tokens[0];
      }
    }
    const previewTokens = Array.from(new Set(selectedRows.flatMap(row => row.tokens && row.tokens.length ? row.tokens : [row.token]).filter(Boolean)));
    const data = await request('post', 'server/' + state.serverId + '/import', {
      preview_tokens: previewTokens, product_group_id: element('group').value,
      client_menu_id: element('menu').value ? Number(element('menu').value) : 0, selected
    });
    message(data.items.map(item => '#' + item.product_id + '：' + (item.action === 'created_published'
      ? '已创建并上架商品，起售价 ' + item.currency + ' ' + item.price + ' / 30 天' +
        (item.price_max && Number(item.price_max) > Number(item.price) ? '，最高线路售价 ' + item.currency + ' ' + item.price_max : '') +
        (item.variant_count ? '，含 ' + item.variant_count + ' 条线路' : '') +
        (item.upstream_price ? '（组内最高成本 ' + item.currency + ' ' + item.upstream_price + '）' : '')
      : item.action === 'migrated_preserved' ? '已将旧版单线路商品升级为城市商品组，名称、售价、分组和上下架状态保持不变'
      : '保留已有商品')).join('\n'));
    element('imported-products').replaceChildren();
    for (const item of data.items) {
      const p = document.createElement('p');
      pricingLink(p, item.product_id, '#' + item.product_id + ' → 前往商品管理');
      element('imported-products').appendChild(p);
    }
    invalidate();
    await request('get', 'options');
  }));
  run(async () => {
    invalidate(true);
    const data = await request('get', 'options');
    state.currency = data.currency_code || 'CNY'; element('currency-label').textContent = state.currency;
    for (const server of data.servers) option(element('server'), server.id, server.name + ' — ' + server.url);
    for (const group of data.groups) option(element('group'), group.id, (group.parent_name ? group.parent_name + ' / ' : '') + group.name + ' (#' + group.id + ')');
    for (const menu of data.client_menus || []) option(element('menu'), menu.id, menu.name + ' (#' + menu.id + ')');
    if (data.servers.some(server => String(server.id) === root.dataset.serverId)) element('server').value = root.dataset.serverId;
    message(data.servers.length ? '选择接口会自动读取有库存地区；选择国家或城市后会自动查询全部 ISP 和渠道标签，导入仍需手动确认。' : '请先在接口管理中新增并启用 IPIPD 接口。');
    if (element('server').value) await loadDirectory(serverId());
  });
}());
