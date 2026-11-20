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
  const state = { token: '', serverId: '', currency: 'CNY', rows: [] };
  let directory = null, directoryServer = '', directoryRequest = 0, stopped = false, previewRequest = 0, operation = 0;
  let directoryCities = [], inventoryLocations = { countries: [], cities: [] }, resultScope = '';
  let mappedProducts = [];
  const showExistingProducts = () => {
    element('existing-products').replaceChildren();
    for (const p of mappedProducts.filter(p => String(p.server_id) === element('server').value)) option(element('existing-products'), p.product_id, '#' + p.product_id + ' ' + p.name);
  };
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
    master.disabled = !state.token || !candidates.length;
    master.checked = !!candidates.length && selected === candidates.length;
    master.indeterminate = selected > 0 && selected < candidates.length;
    element('selection-summary').textContent = candidates.length ? '已选 ' + selected + '/' + candidates.length + ' 项' +
      (selected > 100 ? '；每批最多 100 项，请取消部分勾选后导入。' : '；每批最多导入 100 项。') : '';
    element('apply-pricing').disabled = !state.token || !selectedNew;
    element('import').disabled = !state.token || !selected || selected > 100;
  };
  const invalidate = (clearLocations = false) => {
    previewRequest++;
    state.token = ''; state.rows = []; element('rows').replaceChildren(); element('import').disabled = true;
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
  };
  const clearInventoryFilters = () => {
    inventoryLocations = { countries: [], cities: [] };
    for (const field of ['country', 'city']) {
      element(field).replaceChildren(); option(element(field), '', '选择接口后自动加载');
      element(field).value = ''; element(field).disabled = true;
    }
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
    cities();
    element('city').value = inventoryLocations.cities.some(item => item.code === selectedCity && (!element('country').value || item.country_code === element('country').value)) ? selectedCity : '';
    element('city').disabled = !inventoryLocations.cities.length;
    element('directory-summary').textContent = '上游可用地区摘要：' + inventoryLocations.countries.length + ' 个国家 / 地区、' + directoryCities.length + ' 个城市。未逐国扫描，尚未生成资源预览；请选择地区后预览。';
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
    element('tag').replaceChildren(); option(element('tag'), '', '全部渠道标签（逐项查询）');
    for (const item of data.tags) option(element('tag'), item.code, item.name || item.code);
    element('tag').value = data.tags.some(t => t.code === tag) ? tag : '';
    populateDirectoryFilters();
    message(data.countries.length ? '可用地区已加载，请选择国家或城市后查询并预览资源。' : '当前接口和线路、标签下没有有库存地区；未扫描其他国家。');
    return true;
  };
  const renderRows = (rows, token, expires) => {
    for (const row of rows) {
      const variants = Array.isArray(row.variants) && row.variants.length ? row.variants : [{
        key: row.key,
        businessType: row.resource.businessType,
        ispType: row.resource.ispType,
        tag: row.resource.tag,
        available_count: row.available_count,
        upstream_price: row.upstream_price,
        currency: row.currency
      }];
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
        pricingMode: 'profit_percent', pricingValue: '0.00' };
      rowState.variants.forEach((variant, index) => { variant.priceNode = variantViews[index] && variantViews[index].priceNode; });
      state.rows.push(rowState);
      refreshRowVariantPrices(rowState);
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
  element('country').addEventListener('input', () => { cities(); invalidate(); message('已选择国家，请点击查询并预览资源；尚未请求详细库存。'); });
  element('city').addEventListener('input', () => { invalidate(); message('已选择城市，请点击查询并预览资源；尚未请求详细库存。'); });
  const handleServerChange = () => {
    showExistingProducts(); directory = null; directoryServer = ''; directoryRequest++;
    invalidate(true); operation++;
    message(element('server').value ? '接口已切换，正在自动读取可用地区摘要…' : '请先选择上游接口');
    if (element('server').value) return run(() => loadDirectory(serverId()));
    element('fields').disabled = false;
  };
  element('server').addEventListener('change', handleServerChange);
  for (const field of ['isp', 'tag']) element(field).addEventListener('input', () => {
    directory = null; directoryServer = ''; directoryRequest++; invalidate(true);
    if (element('server').value) return run(() => loadDirectory(serverId()));
  });
  element('create-menu').addEventListener('click', () => run(async () => {
    const name = element('menu-name').value.trim();
    if (!name) throw new Error('请填写新栏目名称');
    if (!window.confirm('新增客户中心栏目“' + name + '”。原生空范围会显示 IPIPD 模块全部已购产品，仍按客户隔离；不开放销售。继续？')) return;
    const data = await request('post', 'client_menu', { name });
    if (!Array.from(element('menu').options).some(o => o.value === String(data.id))) option(element('menu'), data.id, data.name);
    element('menu').value = String(data.id); message('已选择栏目。导入时会保存关联；已有商品可在下方多选后补关联。');
  }));
  element('assign-menu').addEventListener('click', () => run(async () => {
    const product_ids = Array.from(element('existing-products').selectedOptions).map(o => Number(o.value));
    if (!element('menu').value || !product_ids.length) throw new Error('请选择目标栏目和已有商品');
    if (!window.confirm('只补充所选商品的客户中心栏目关联，不改价、不采购。确认？')) return;
    await request('post', 'server/' + serverId() + '/client_menu', { client_menu_id: element('menu').value, product_ids });
    message('栏目关联已保存。请使用已购买该商品的客户账号，从左侧栏目核验。');
  }));
  element('initialize').addEventListener('click', () => {
    if (!window.confirm('仅创建缺失的 IPIPD 模块表，不删除已有数据。确定执行？')) return;
    run(async () => { await request('post', 'initialize', {}); message('模块表初始化完成；可以查询资源。'); });
  });
  element('dictionaries').addEventListener('click', () => run(async () => { invalidate(true); await loadDirectory(serverId()); }));
  element('stop').addEventListener('click', () => { stopped = true; message('正在停止；等待当前只读请求结束。已显示的部分结果不能导入。'); });
  async function queryInventory() {
    const selectedCountry = element('country').value, selectedCity = element('city').value;
    invalidate(); const id = serverId();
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
    const tags = element('tag').value ? [element('tag').value] : directory.tags.map(t => t.code);
    const isps = element('isp').value ? [element('isp').value] : ['1', '2'];
    const total = scopes.length * tags.length * isps.length;
    if (!total) throw new Error('上游没有返回可查询的地区或分类');
    const scope = (selectedCityName ? selectedCityName.country_name + '-' + selectedCityName.name : (selectedCountryName ? selectedCountryName.name : '全部上游地区')) + '；' +
      (element('isp').value === '2' ? '原生' : element('isp').value === '1' ? '广播' : '全部线路') + '；' +
      (element('tag').value ? '标签 ' + element('tag').value : '全部标签') + '；不按业务类型展开';
    let done = 0, omittedUnpriced = 0; const seen = new Set(), collected = new Map(); stopped = false; element('stop').hidden = false;
    const fetchQuery = async query => {
        if (stopped) throw new Error('查询已停止（' + done + '/' + total + '）。当前仅为部分结果，不允许导入；可缩小筛选范围重新查询。');
        message('正在查询 ' + (done + 1) + '/' + total + '；已找到 ' + collected.size + ' 个商品组。范围：' + scope + '。可点击右下角停止。');
        let data;
        try { data = await request('post', 'server/' + id + '/preview', query); }
        catch (error) { throw new Error('查询未完成（' + done + '/' + total + '），不能导入部分结果。' + errorMessage(error)); }
        done++;
        if (done < total) await new Promise(resolve => setTimeout(resolve, 200));
        return data;
    };
    try {
      for (const geography of scopes) for (const isp of isps) for (const tag of tags) {
        // One request per region/ISP/tag. Keep the upstream-selected business code in
        // the immutable preview for procurement; never enumerate business types.
        const data = await fetchQuery(Object.assign({}, geography, { ispType: isp, tag }));
        if (revision !== previewRequest || String(id) !== String(element('server').value)) return;
        omittedUnpriced += Number(data.omitted_unpriced_variants) || 0;
        for (const row of data.rows) {
          const variants = Array.isArray(row.variants) && row.variants.length ? row.variants : [{
            key: row.key, businessType: row.resource.businessType, ispType: row.resource.ispType,
            tag: row.resource.tag, available_count: row.available_count,
            upstream_price: row.upstream_price, currency: row.currency
          }];
          let group = collected.get(row.key);
          if (!group) {
            group = {...row, variants: [], preview_tokens: [], expires_at: data.expires_at};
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
          for (const variant of variants) {
            if (seen.has(variant.key)) throw new Error('上游返回重复线路，已停止汇总');
            seen.add(variant.key); group.variants.push(variant);
            group.available_count = Math.max(group.available_count || 0, variant.available_count);
            const cost = Number(variant.upstream_price);
            if (!Number.isFinite(cost) || cost < 0) throw new Error('上游线路价格格式异常，已停止汇总');
            group.upstream_price = Math.max(Number(group.upstream_price) || 0, cost).toFixed(2);
            if (group.currency && variant.currency && group.currency !== variant.currency) throw new Error('同一商品组的线路币种不一致');
            group.currency = variant.currency || group.currency;
          }
        }
        if (seen.size > 10000) throw new Error('线路超过本页安全上限，未完成查询，请缩小范围');
      }
      if (stopped) throw new Error('查询已停止，部分结果不能导入');
      renderRows(Array.from(collected.values()));
      state.token = 'complete'; state.serverId = id; element('import').disabled = !state.rows.length;
      for (const row of state.rows) row.checkbox.disabled = false;
      updateSelectAll();
      message('查询完成 ' + done + '/' + total + '，合并为 ' + state.rows.length + ' 个有库存商品组。范围：' + scope + '。' +
        (omittedUnpriced ? '已跳过 ' + omittedUnpriced + ' 条缺少可信上游价格的线路，这些线路不会导入。' : '') +
        '未查询其他环境。库存不预留；过期的所选商品组会在导入前重新核实。');
    } finally { if (revision === previewRequest) element('stop').hidden = true; }
  }
  element('preview').addEventListener('click', () => run(queryInventory));
  element('import').addEventListener('click', () => run(async () => {
    if (!state.token) throw new Error('请先查询预览');
    if (!element('group').value) throw new Error('请选择二级商品分组');
    if (!element('menu').value) throw new Error('请选择客户中心展示栏目');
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
      preview_tokens: previewTokens, product_group_id: element('group').value, client_menu_id: element('menu').value, selected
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
    const refreshed = await request('get', 'options'); mappedProducts = refreshed.mapped_products || []; showExistingProducts();
  }));
  run(async () => {
    invalidate(true);
    const data = await request('get', 'options');
    state.currency = data.currency_code || 'CNY'; element('currency-label').textContent = state.currency;
    for (const server of data.servers) option(element('server'), server.id, server.name + ' — ' + server.url);
    for (const group of data.groups) option(element('group'), group.id, (group.parent_name ? group.parent_name + ' / ' : '') + group.name + ' (#' + group.id + ')');
    for (const menu of data.client_menus || []) option(element('menu'), menu.id, menu.name + ' (#' + menu.id + ')');
    mappedProducts = data.mapped_products || [];
    if (data.servers.some(server => String(server.id) === root.dataset.serverId)) element('server').value = root.dataset.serverId;
    showExistingProducts();
    message(data.servers.length ? '选择接口会自动读取有库存地区；选择国家或城市后，再点击预览。导入仍需手动确认。' : '请先在接口管理中新增并启用 IPIPD 接口。');
    if (element('server').value) await loadDirectory(serverId());
  });
}());
