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
  const state = { token: '', serverId: '', rows: [] };
  let directory = null, directoryServer = '', directoryRequest = 0, stopped = false, previewRequest = 0, operation = 0;
  let directoryCities = [], inventoryLocations = { countries: [], cities: [] }, resultScope = '';
  let mappedProducts = [];
  const showExistingProducts = () => {
    element('existing-products').replaceChildren();
    for (const p of mappedProducts.filter(p => String(p.server_id) === element('server').value)) option(element('existing-products'), p.product_id, '#' + p.product_id + ' ' + p.name);
  };
  const message = text => { element('message').textContent = text; };
  const updateSelectAll = () => {
    const master = element('select-all');
    const candidates = state.rows.filter(row => !row.tr.hidden && !row.checkbox.disabled);
    const selected = candidates.filter(row => row.checkbox.checked).length;
    master.disabled = !state.token || !candidates.length;
    master.checked = !!candidates.length && selected === candidates.length;
    master.indeterminate = selected > 0 && selected < candidates.length;
    element('selection-summary').textContent = candidates.length ? '已选 ' + selected + '/' + candidates.length + ' 项' +
      (selected > 100 ? '；每批最多 100 项，请取消部分勾选后导入。' : '；每批最多导入 100 项。') : '';
    element('import').disabled = !state.token || !selected || selected > 100;
  };
  const invalidate = (clearLocations = false) => {
    previewRequest++;
    state.token = ''; state.rows = []; element('rows').replaceChildren(); element('import').disabled = true;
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
    catch (error) { if (current === operation) message((error && error.data && error.data.msg) || (error && error.message) || '操作失败，请重新检查输入'); }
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
      const tag = directory && directory.tags.find(t => t.code === row.resource.tag);
      const resourceCell = cell([placeName, row.resource.ispType === 2 ? '原生' : '广播', tag ? tag.name : row.resource.tag].join(' / '));
      resourceCell.setAttribute('title', [row.resource.countryCode,row.resource.cityCode,row.resource.businessType,row.resource.ispType,row.resource.tag].join(' / '));
      cell(String(row.available_count));
      const upstreamPrice = !row.existing_product_id && row.upstream_price && row.currency
        ? '上游价 ' + row.currency + ' ' + row.upstream_price + ' / 30 天；导入后隐藏'
        : '未导入；等待上游价格';
      const productCell = cell(row.existing_product_id ? '' : upstreamPrice);
      if (row.existing_product_id) pricingLink(productCell, row.existing_product_id, '#' + row.existing_product_id + ' 商品基本信息 / 定价');
      element('rows').appendChild(tr); state.rows.push({ key: row.key, checkbox, name, preserve, token, expires, tr,
        countryCode: row.resource.countryCode, cityCode: row.resource.cityCode, countryName, cityName,
        query: { cityCode: row.resource.cityCode, ispType: row.resource.ispType, tag: row.resource.tag, businessType: row.resource.businessType } });
    }
    updateSelectAll();
  };
  element('select-all').addEventListener('change', () => {
    if (!state.token) { updateSelectAll(); return; }
    const checked = !!element('select-all').checked;
    for (const row of state.rows) if (!row.tr.hidden && !row.checkbox.disabled) row.checkbox.checked = checked;
    updateSelectAll();
  });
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
    let done = 0; const seen = new Set(); stopped = false; element('stop').hidden = false;
    const fetchQuery = async query => {
        if (stopped) throw new Error('查询已停止（' + done + '/' + total + '）。当前仅为部分结果，不允许导入；可缩小筛选范围重新查询。');
        message('正在查询 ' + (done + 1) + '/' + total + '；已找到 ' + state.rows.length + ' 项。范围：' + scope + '。可点击右下角停止。');
        let data;
        try { data = await request('post', 'server/' + id + '/preview', query); }
        catch (error) { throw new Error('查询未完成（' + done + '/' + total + '），不能导入部分结果。' + error.message); }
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
        for (const row of data.rows) { if (seen.has(row.key)) throw new Error('上游返回重复资源，已停止汇总'); seen.add(row.key); }
        if (seen.size > 10000) throw new Error('资源超过本页安全上限，未完成查询，请缩小范围');
        renderRows(data.rows, data.preview_token, data.expires_at);
      }
      if (stopped) throw new Error('查询已停止，部分结果不能导入');
      state.token = 'complete'; state.serverId = id; element('import').disabled = !state.rows.length;
      for (const row of state.rows) row.checkbox.disabled = false;
      updateSelectAll();
      message('查询完成 ' + done + '/' + total + '，找到 ' + state.rows.length + ' 项有库存资源。范围：' + scope + '。未查询其他环境。库存不预留；过期的所选资源会在导入前重新核实。');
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
      return { key: row.key, name: row.name.value.trim() };
    });
    if (!selected.length || selected.length > 100) throw new Error('每批请选择 1–100 项资源');
    if (!window.confirm('确认处理 ' + selected.length + ' 项资源并关联所选客户中心栏目？新商品隐藏并按预览上游价初始化 30 天售价，已有商品价格/分组不变。不会向 IPIPD 采购。')) return;
    const refreshSelected = selectedRows.some(row => !row.expires || row.expires * 1000 <= Date.now() + 60000);
    for (const row of selectedRows) {
      if (refreshSelected) {
        message('正在重新核实所选过期资源的库存，不会下单…');
        const fresh = await request('post', 'server/' + state.serverId + '/preview', row.query);
        if (!fresh.rows.some(r => r.key === row.key)) throw new Error('所选资源已无库存或条件发生变化；未导入，请重新查询');
        row.token = fresh.preview_token; row.expires = fresh.expires_at;
      }
    }
    const data = await request('post', 'server/' + state.serverId + '/import', {
      preview_tokens: Array.from(new Set(selectedRows.map(row => row.token))), product_group_id: element('group').value, client_menu_id: element('menu').value, selected
    });
    message(data.items.map(item => '#' + item.product_id + '：' + (item.action === 'created_published'
      ? '已创建并上架商品，上游价 ' + item.currency + ' ' + item.price + ' / 30 天'
      : '保留已有商品')).join('\n'));
    element('imported-products').replaceChildren();
    for (const item of data.items) {
      const p = document.createElement('p');
      pricingLink(p, item.product_id, '#' + item.product_id + ' → 前往商品基本信息设置价格');
      element('imported-products').appendChild(p);
    }
    invalidate();
    const refreshed = await request('get', 'options'); mappedProducts = refreshed.mapped_products || []; showExistingProducts();
  }));
  run(async () => {
    invalidate(true);
    const data = await request('get', 'options');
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
