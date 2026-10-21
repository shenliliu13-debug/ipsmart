(function initializeRecovery() {
  'use strict';
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', initializeRecovery, {once:true}); return; }
  const root = document.getElementById('ipipd-recovery');
  if (!root || root.dataset.initialized) return;
  root.dataset.initialized = '1';
  const el = name => root.querySelector('#ipipd-recovery-' + name);
  let rows = [], enabled = false, busy = false, pending = null;
  const states = {manual_review:'需人工核实',delivered:'已交付',ready:'等待采购',submitting:'提交中',processing:'查询交付中',uncertain:'结果待核实',failed_confirmed:'失败'};
  const message = text => { el('message').textContent = text; };
  const selected = () => rows.find(row => String(row.host_id) === el('host').value);
  const invalidate = () => { pending = null; el('confirmation').hidden = true; };
  const controls = () => {
    for (const name of ['host','reason','refresh','confirm','cancel']) el(name).disabled = busy;
    const row = selected();
    el('prepare').disabled = busy || !enabled || !row || !['manual_review','delivered'].includes(row.state);
  };
  const show = () => {
    const r = selected();
    el('detail').textContent = r ? 'Host #' + r.host_id + ' · 本地订单 #' + r.order_id + ' · 客户 #' + r.client_id + '\n上游订单：' + r.upstream_no + '\n状态：' + (states[r.state] || r.state) + ' · 诊断：' + (r.last_code || '无') : '';
    controls();
  };
  const request = async (method,url,data) => {
    const response = await Axios({method,url:'/ipipd/' + url,data});
    if (!response || !response.data || response.data.status !== 200) throw new Error((response && response.data && response.data.msg) || '请求未成功');
    return response.data.data;
  };
  const load = async () => {
    const data = await request('get','operations'); const keep = el('host').value;
    rows = data.items || []; enabled = data.recovery_enabled === true;
    el('host').replaceChildren();
    const option = (value,text) => { const n = document.createElement('option'); n.value=String(value); n.textContent=text; el('host').appendChild(n); };
    option('','请选择采购记录');
    for (const r of rows) option(r.host_id,'Host #' + r.host_id + ' / 订单 #' + r.order_id + ' / ' + (states[r.state] || r.state));
    if (rows.some(r => String(r.host_id) === keep)) el('host').value = keep;
    el('gate').textContent = enabled ? '恢复开关已开启；仅超级管理员可提交。显示最近 ' + rows.length + ' 条采购记录（最多 100 条）。' : '恢复开关未开启，仅可查看记录。';
    show();
  };
  const run = async fn => {
    if (busy) return; busy = true; controls();
    try { await fn(); } catch (error) { message((error && error.data && error.data.msg) || error.message || '结果待核实，请刷新记录；不要重新采购。'); }
    finally { busy = false; controls(); }
  };
  el('host').addEventListener('change', () => { invalidate(); show(); });
  el('reason').addEventListener('input', invalidate);
  el('cancel').addEventListener('click', invalidate);
  el('refresh').addEventListener('click', () => { invalidate(); return run(async () => { await load(); message('采购记录已刷新；没有查询上游或采购。'); }); });
  el('prepare').addEventListener('click', () => {
    const row=selected(), reason=el('reason').value.trim();
    if (busy || !enabled || !row || !['manual_review','delivered'].includes(row.state)) return;
    if (!reason) { message('请先填写核实原因。'); return; }
    pending={id:String(row.host_id),reason};
    el('summary').textContent='确认处理 Host #' + row.host_id + '、本地订单 #' + row.order_id + '、客户 #' + row.client_id + '？上游订单：' + row.upstream_no + '。原因：' + reason;
    el('confirmation').hidden=false;
  });
  el('confirm').addEventListener('click', () => run(async () => {
    if (!pending) return;
    const intent=pending; invalidate();
    const result=await request('post','host/' + intent.id + '/recover',{reason:intent.reason,confirm:true});
    message(result.message + ' 诊断：' + (result.last_code || '无'));
    await load();
  }));
  run(load);
}());
