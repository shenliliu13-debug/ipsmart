<?php
namespace server\ipipd\logic;

use think\facade\Db;
use server\ipipd\lib\CatalogRules;
use server\ipipd\lib\CredentialVault;
use server\ipipd\lib\ProductGroup;
use server\ipipd\lib\PurchaseApi;
use server\ipipd\lib\PurchaseGateway;
use server\ipipd\lib\PurchaseRejectedException;
use server\ipipd\lib\CredentialResetUnverifiedException;

/** Durable new-purchase workflow. Never called from a customer-provided payment result. */
class PurchaseService
{
    // Operator-confirmed upstream semantics: auto-renew is unavailable/default off.
    // Freeze the policy only in NEW server-side purchase snapshots; never rewrite old orders.
    const FIELD_POLICY='ipipd-purchase-manual-defaults-20260921';
    private $gatewayFactory,$vault,$clock;
    public function __construct(callable $gatewayFactory,CredentialVault $vault,callable $clock=null)
    {
        $this->gatewayFactory=$gatewayFactory; $this->vault=$vault; $this->clock=$clock ?: function () { return time(); };
    }
    private function now() { return (int)call_user_func($this->clock); }
    private function table($name) { return Db::name('module_ipipd_'.$name); }
    private function snapshot($id)
    {
        $row=$this->table('snapshot')->where('host_id',$id)->find();
        if (!$row) { throw new \DomainException('缺少付款前采购快照，禁止自动采购'); }
        $row['data']=json_decode($row['payload'],true);
        if (!is_array($row['data'])) { throw new \DomainException('采购快照无效'); }
        return $row;
    }
    /** Must run during trusted order creation, BEFORE payment, never reconstruct after payment. */
    public function capture($hostId,$currency,array $custom=[])
    {
        return $this->captureInternal($hostId,$currency,$custom,false);
    }
    /**
     * One-time recovery for a legacy paid order that predates snapshots. The
     * immutable native order/host item remains authoritative; this only records
     * the already-paid selection so a later native "Open" or "Pull" can work.
     */
    public function capturePaidLegacy($hostId,$currency,array $custom=[])
    {
        return $this->captureInternal($hostId,$currency,$custom,true);
    }
    private function captureInternal($hostId,$currency,array $custom,$paidLegacy)
    {
        if (!is_string($currency) || !preg_match('/^[A-Z]{3}$/D',$currency)) { throw new \DomainException('网站币种未明确'); }
        return Db::transaction(function () use ($hostId,$currency,$custom,$paidLegacy) {
            $host=Db::name('host')->where('id',$hostId)->lock(true)->find();
            if (!$host || (int)$host['is_delete']!==0 || (int)$host['is_sub']!==0 || (int)$host['is_ontrial']!==0 ||
                ($paidLegacy ? !in_array($host['status'],['Unpaid','Pending','Failed'],true) : $host['status']!=='Unpaid')) {
                throw new \DomainException('只接受订单所属的独立正式产品');
            }
            // The native after_host_create hook receives the outer settle
            // payload, not the selected cart row. Recover only the IPIPD line
            // fields from the host row that native core already persisted.
            $persisted=json_decode((string)($host['base_config_options'] ?? ''),true);
            if(is_array($persisted)) {
                foreach(['ipipd_variant_key','ipipd_isp_type','ipipd_line_tag','ipipd_cidr'] as $field) {
                    if(!array_key_exists($field,$custom)&&array_key_exists($field,$persisted))$custom[$field]=$persisted[$field];
                }
            }
            $existing=$this->table('snapshot')->where('host_id',$hostId)->find();
            if ($existing) { return; } // Never replace an immutable quote with current product settings.
            $order=Db::name('order')->where('id',$host['order_id'])->lock(true)->find();
            if (!$order || $order['status']!==($paidLegacy ? 'Paid' : 'Unpaid') ||
                (int)$order['client_id']!==(int)$host['client_id'] || (int)$host['client_id']<=0 ||
                ($paidLegacy && ($order['amount_unpaid']!=='0.00' || $order['refund_amount']!=='0.00' ||
                    (int)$order['is_refund']!==0 || (int)$order['is_recycle']!==0))) {
                throw new \DomainException('订单状态或归属不匹配');
            }
            if ($paidLegacy) {
                $items=Db::name('order_item')->where('order_id',$order['id'])->lock(true)->select()->toArray();
                $total='0.00';
                foreach($items as $billItem) {
                    $total=bcadd($total,PurchasePricePolicy::amount($billItem['amount'] ?? null),2);
                }
                $hostItems=array_values(array_filter($items,function($item) use($host) {
                    return $item['type']==='host' && (int)$item['host_id']===(int)$host['id'];
                }));
                if (count($hostItems)!==1 || bccomp($total,$order['amount'],2)!==0 ||
                    (int)$hostItems[0]['client_id']!==(int)$host['client_id'] ||
                    (int)$hostItems[0]['product_id']!==(int)$host['product_id'] ||
                    (int)$hostItems[0]['rel_id']!==(int)$host['id'] ||
                    PurchasePricePolicy::amount($hostItems[0]['amount'] ?? null)!==$host['first_payment_amount']) {
                    throw new \DomainException('历史订单子项或付款金额不完整');
                }
            }
            $mapping=$this->table('product')->where('product_id',$host['product_id'])->find();
            $product=Db::name('product')->where('id',$host['product_id'])->find();
            if (!$mapping || !$product || $product['type']!=='server' || (int)$product['rel_id']!==(int)$mapping['server_id'] ||
                (int)$host['server_id']!==(int)$mapping['server_id'] || (int)$product['auto_setup']!==0 ||
                (int)$product['natural_month_prepaid']!==0 || $host['billing_cycle']!=='recurring_prepayment') { throw new \DomainException('商品接口或计费设置不满足独立采购条件'); }
            $seconds=(int)$host['billing_cycle_time'];
            if (!in_array($seconds,[2592000,5184000,7776000],true)) { throw new \DomainException('仅支持精确 30/60/90 天'); }
            $days=(int)($seconds/86400); $pricing=ProductPricing::quoteMapped($product,$mapping,$days);
            $unitPrice=$pricing['price'];
            $resource=json_decode($mapping['resource'],true);
            if (!is_array($resource)) { throw new \DomainException('资源映射无效'); }
            $mappingResource=$resource;
            $variantKey='';
            if(ProductGroup::isGrouped($mappingResource)) {
                if(!is_string($custom['ipipd_variant_key'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D',$custom['ipipd_variant_key'])) {
                    throw new \DomainException('缺少商品线路选择');
                }
                $variantKey=$custom['ipipd_variant_key'];
                $variant=ProductGroup::variant($mappingResource,$variantKey);
                $resource=ProductGroup::resourceForVariant($mappingResource,$variant);
                $unitPrice=ProductGroup::salePriceForVariant($mappingResource,$variantKey,$pricing['price']);
            } else {
                foreach(['businessType','ispType','tag'] as $field) {
                    if(!array_key_exists($field,$resource))throw new \DomainException('资源映射无效');
                }
                if (array_key_exists('ipipd_isp_type',$custom)) {
                    if (!is_scalar($custom['ipipd_isp_type']) || !in_array((string)$custom['ipipd_isp_type'],['1','2'],true)) throw new \DomainException('IP 类型参数无效');
                    $resource['ispType']=(int)$custom['ipipd_isp_type'];
                }
            }
            if ($unitPrice!==$host['first_payment_amount']) { throw new \DomainException('所选线路售价在报价后发生变化，请重新下单'); }
            $ispType=(int)$resource['ispType'];
            $normalized=CatalogRules::rows((int)$mapping['server_id'],['cityCode'=>$resource['cityCode'],'ispType'=>$resource['ispType'],
                'tag'=>$resource['tag'],'businessType'=>$resource['businessType']],[array_merge($resource,['availableCount'=>1])]);
            $server=Db::name('server')->where('id',$mapping['server_id'])->lock(true)->find();
            $source=$this->table('source')->where('server_id',$mapping['server_id'])->find();
            if (!$server || $server['module']!=='ipipd') { throw new \DomainException('上游接口不存在'); }
            $fingerprint=$source && is_string($source['fingerprint'] ?? null) && preg_match('/^[a-f0-9]{64}$/D',$source['fingerprint'])
                ? $source['fingerprint'] : hash('sha256',rtrim($server['url'],'/')."\n".$server['username']);
            $lineTag=$resource['tag']; $cidr='';
            if (array_key_exists('ipipd_line_tag',$custom)) {
                if (!is_scalar($custom['ipipd_line_tag'])) throw new \DomainException('线路参数无效');
                $lineTag=(string)$custom['ipipd_line_tag'];
            }
            if (array_key_exists('ipipd_cidr',$custom)) {
                if (!is_scalar($custom['ipipd_cidr'])) throw new \DomainException('网段参数无效');
                $cidr=trim((string)$custom['ipipd_cidr']);
            }
            // Freeze the selected values without contacting the upstream. Stock,
            // account balance, credentials and line availability are checked only
            // by the post-payment fulfillment task. This keeps customer payment
            // available during upstream maintenance or insufficient balance.
            $resource['tag']=$lineTag;
            if ($cidr!=='') { $resource['cidr']=$cidr; }
            $cost=PurchasePricePolicy::costForOrder($mapping,$days,$pricing['price'],$variantKey);
            $data=['resource'=>$normalized[0]['resource'],'days'=>$days,'currency'=>$currency,'unit_price'=>$unitPrice,
                'upstream_cost'=>$cost,'variant_key'=>$variantKey,'minimum_net'=>PurchasePricePolicy::minimumNet($cost),
                'pricing_policy'=>PurchasePricePolicy::VERSION,'field_policy'=>self::FIELD_POLICY];
            if ($paidLegacy) {
                $data['captured_after_payment']=true;
                $data['legacy_paid_recovery']='ipipd-paid-recovery-20261119';
            }
            // Keep the selected line/CIDR in the immutable purchase snapshot;
            // the local product mapping remains the operator's default.
            $data['resource']=$resource;
            $this->table('snapshot')->insert(['host_id'=>$hostId,'order_id'=>$host['order_id'],'product_id'=>$host['product_id'],
                'client_id'=>$host['client_id'],'server_id'=>$mapping['server_id'],'fingerprint'=>$fingerprint,
                'payload'=>json_encode($data),'create_time'=>$this->now()]);
        });
    }
    /** Revalidate durable platform authority, not browser fields or just a hook payload. */
    private function authority(array $s,$beforePayment=false)
    {
        $order=Db::name('order')->where('id',$s['order_id'])->lock(true)->find();
        $host=Db::name('host')->where('id',$s['host_id'])->lock(true)->find();
        $product=Db::name('product')->where('id',$s['product_id'])->find();
        if (!$product || $product['type']!=='server' || (int)$product['rel_id']!==(int)$s['server_id'] ||
            (int)$product['auto_setup']!==0 || (int)$product['natural_month_prepaid']!==0) { throw new \DomainException('商品已改用其他开通或计费流程'); }
        if (!$order || !$host || $order['status']!==($beforePayment ? 'Unpaid' : 'Paid') || (!$beforePayment && $order['amount_unpaid']!=='0.00') ||
            $order['refund_amount']!=='0.00' || (int)$order['is_refund']!==0 || (int)$order['is_recycle']!==0 ||
            (int)$order['client_id']!==(int)$s['client_id'] || (int)$host['client_id']!==(int)$s['client_id'] ||
            (int)$host['order_id']!==(int)$s['order_id'] || (int)$host['product_id']!==(int)$s['product_id'] ||
            (int)$host['server_id']!==(int)$s['server_id'] || (int)$host['is_delete']!==0 ||
            (int)$host['is_sub']!==0 || (int)$host['is_ontrial']!==0 ||
            $host['billing_cycle']!=='recurring_prepayment' || (int)$host['billing_cycle_time']!==$s['data']['days']*86400 ||
            $host['first_payment_amount']!==$s['data']['unit_price']) { throw new \DomainException('订单付款、退款、计费或产品归属需人工核实'); }
        // Native promotions and manual adjustments may lower the order, but every
        // IPIPD item must still cover its frozen upstream cost and minimum margin.
        $mapping=$this->table('product')->where('product_id',$s['product_id'])->find();
        if (!$mapping) { throw new \DomainException('商品资源映射缺失，禁止自动采购'); }
        $minimum=PurchasePricePolicy::minimumForSnapshot($s['data'],$mapping,(int)$s['data']['days'],$s['data']['unit_price']);
        $allItems=Db::name('order_item')->where('order_id',$s['order_id'])->lock(true)->select()->toArray();
        $total='0.00'; $items=[]; $adjustments='0.00';
        foreach ($allItems as $billItem) {
            $amount=PurchasePricePolicy::amount($billItem['amount'] ?? null);
            $total=bcadd($total,$amount,2);
            $sameHost=(int)$billItem['host_id']===(int)$s['host_id'];
            if ($sameHost && $billItem['type']==='host') {
                $items[]=$billItem;
            } elseif ($sameHost && PurchasePricePolicy::isAdjustmentType($billItem['type'])) {
                if ((int)$billItem['client_id']!==(int)$s['client_id'] ||
                    ((int)$billItem['product_id']!==0 && (int)$billItem['product_id']!==(int)$s['product_id'])) {
                    throw new \DomainException('优惠子项归属异常，禁止自动采购');
                }
                $adjustments=bcadd($adjustments,$amount,2);
            } elseif ($sameHost && bccomp($amount,'0.00',2)<0) {
                throw new \DomainException('订单包含无法核验的负数子项，禁止自动采购');
            } elseif ((int)$billItem['host_id']===0 && bccomp($amount,'0.00',2)<0) {
                throw new \DomainException('订单包含未关联产品的优惠子项，需人工核实');
            }
        }
        if (bccomp($total,$order['amount'],2)!==0) { throw new \DomainException('订单总额与子项不一致，禁止采购'); }
        if (count($items)!==1 || (int)$items[0]['rel_id']!==(int)$s['host_id'] || (int)$items[0]['client_id']!==(int)$s['client_id'] ||
            (int)$items[0]['product_id']!==(int)$s['product_id'] || $items[0]['amount']!==$s['data']['unit_price']) { throw new \DomainException('付款子项缺失、重复或金额不匹配'); }
        $net=bcadd($items[0]['amount'],$adjustments,2);
        if (bccomp($net,$minimum,2)<0) {
            throw new \DomainException('优惠后实付金额低于采购成本及最低利润，禁止自动采购；请人工核实');
        }
        return [$host,$items[0]];
    }
    /** Called by the native payment entry BEFORE credit deduction or gateway creation. */
    public function beforePayment($orderId)
    {
        return Db::transaction(function () use ($orderId) {
            $order=Db::name('order')->where('id',$orderId)->lock(true)->find();
            if (!$order || $order['status']!=='Unpaid' || bccomp($order['amount'],'0.00',2)<=0 ||
                bccomp(bcadd($order['credit'],$order['amount_unpaid'],2),$order['amount'],2)!==0 ||
                bccomp($order['credit'],'0.00',2)<0 || bccomp($order['amount_unpaid'],'0.00',2)<0) {
                throw new \DomainException('订单待付金额或余额分配异常');
            }
            $hosts=Db::name('host')->alias('h')->join('server s','s.id=h.server_id')
                ->where('h.order_id',$orderId)->where('s.module','ipipd')->lock(true)
                ->field('h.*')->select()->toArray();
            if (!$hosts) { throw new \DomainException('缺少 IPIPD 产品'); }
            $allItems=Db::name('order_item')->where('order_id',$orderId)->lock(true)->select()->toArray();
            $total='0.00';
            foreach ($allItems as $item) { $total=bcadd($total,PurchasePricePolicy::amount($item['amount'] ?? null),2); }
            if (bccomp($total,$order['amount'],2)!==0) { throw new \DomainException('订单总额与子项不一致'); }
            foreach ($hosts as $host) {
                $id=(int)$host['id'];
                $items=Db::name('order_item')->where('order_id',$orderId)->where('host_id',$id)
                    ->where('type','host')->lock(true)->select()->toArray();
                if (count($items)!==1 || (int)$items[0]['client_id']!==(int)$order['client_id'] ||
                    (int)$items[0]['product_id']!==(int)$host['product_id'] ||
                    (int)$items[0]['rel_id']!==$id || bccomp(PurchasePricePolicy::amount($items[0]['amount'] ?? null),'0.00',2)<=0) {
                    throw new \DomainException('产品付款子项异常');
                }
                if ($host['status']!=='Unpaid' || (int)$host['client_id']!==(int)$order['client_id'] ||
                    (int)$host['is_delete']!==0 || (int)$host['is_sub']!==0 ||
                    $this->table('operation')->where('host_id',$id)->find()) {
                    throw new \DomainException('产品已进入其他履约流程');
                }
                $snapshot=$this->table('snapshot')->where('host_id',$id)->find();
                if ($snapshot) {
                    $data=json_decode((string)$snapshot['payload'],true);
                    if (!is_array($data) || (int)$snapshot['order_id']!==(int)$orderId ||
                        (int)$snapshot['client_id']!==(int)$order['client_id'] ||
                        (int)$snapshot['product_id']!==(int)$host['product_id'] ||
                        (int)$snapshot['server_id']!==(int)$host['server_id'] ||
                        ($data['unit_price'] ?? null)!==$host['first_payment_amount']) {
                        throw new \DomainException('付款前商品快照不一致');
                    }
                }
            }
            return count($hosts);
        });
    }
    public function paid($orderId)
    {
        $ids=$this->table('snapshot')->where('order_id',$orderId)->column('host_id');
        foreach ($ids as $id) {
            Db::transaction(function () use ($id) {
                $s=$this->snapshot($id); list($host,$item)=$this->authority($s);
                $op=$this->table('operation')->where('host_id',$id)->lock(true)->find();
                if ($op) {
                    if ((int)$op['item_id']!==(int)$item['id']) { throw new \DomainException('采购已关联其他付款子项'); }
                    if ($op['state']==='delivered') {
                        $d=$this->table('delivery')->where('host_id',$id)->find();
                        // Core replay also changes Suspended to Pending BEFORE order_paid.
                        // Pending alone therefore cannot prove it is safe to restore Active.
                        if ($d && $host['status']==='Pending') {
                            $this->table('operation')->where('host_id',$id)->update(['last_code'=>'NATIVE_REPLAY_REVIEW','updated_at'=>$this->now()]);
                        }
                    }
                    return;
                }
                if (!in_array($host['status'],['Unpaid','Pending'],true)) { throw new \DomainException('产品已被其他流程处理'); }
                $this->table('operation')->insert(['host_id'=>$id,'item_id'=>$item['id'],'external_no'=>'I2C'.bin2hex(random_bytes(16)),
                    'state'=>'ready','next_at'=>$this->now(),'created_at'=>$this->now(),'updated_at'=>$this->now()]);
                Db::name('host')->where('id',$id)->update(['status'=>'Pending','active_time'=>0,'due_time'=>0]);
            });
        }
        return count($ids);
    }

    /**
     * Before the native administrator creates a new upstream order, reconcile
     * any existing order for this host's idempotency key. A paid/processing or
     * completed upstream order is synchronized and never purchased a second time.
     */
    public function prepareNativeOpen($id)
    {
        $s=$this->snapshot($id);
        $this->authority($s);
        $op=$this->table('operation')->where('host_id',$id)->find();
        if (!$op) { return ['state'=>'missing','last_code'=>'','upstream_no'=>'']; }
        $state=(string)$op['state'];
        if ($state==='delivered' && $this->table('delivery')->where('host_id',$id)->find()) {
            return $this->nativeOpenState($id);
        }
        if (in_array($state,['submitting','processing','uncertain','manual_review'],true)) {
            // An administrator click is an explicit request to reconcile now.
            // Only the existing order is queried; create is never called here.
            $this->table('operation')->where('host_id',$id)->where('state',$state)->where('lease_until','<=',$this->now())
                ->update(['next_at'=>$this->now()]);
            try { $this->step($id); } catch (\Throwable $e) {}
            return $this->nativeOpenState($id);
        }
        if ($state!=='ready' || (int)$op['attempts']!==0) {
            return $this->nativeOpenState($id);
        }
        list($host)=$this->authority($s);
        $gateway=$this->gateway($s);
        try {
            $result=$gateway->lookup($s['data'],$op['external_no'],$op['upstream_no']);
        } catch (\Throwable $e) {
            // The generated host identifier proves that this module has never
            // stored an upstream order number. In that one case a transient
            // read failure must not block the administrator's first submit.
            if (preg_match('/^ser[0-9]{12}$/D',(string)$host['name'])) {
                return $this->nativeOpenState($id);
            }
            // Without authoritative read evidence it is unsafe to submit again.
            return ['state'=>'lookup_unavailable','last_code'=>'PREOPEN_LOOKUP_UNAVAILABLE','upstream_no'=>(string)$op['upstream_no']];
        }
        if ($result===null) { return $this->nativeOpenState($id); }
        $token=bin2hex(random_bytes(16));
        $claimed=Db::transaction(function () use ($id,$s,$token) {
            list($host,$item)=$this->authority($s);
            $op=$this->table('operation')->where('host_id',$id)->lock(true)->find();
            if (!$op || $op['state']!=='ready' || (int)$op['attempts']!==0 || (int)$op['lease_until']>$this->now() ||
                !in_array($host['status'],['Pending','Failed'],true) || (int)$op['item_id']!==(int)$item['id'] ||
                $this->table('delivery')->where('host_id',$id)->find()) { return false; }
            $this->table('operation')->where('host_id',$id)->where('state','ready')->where('attempts',0)->update([
                'state'=>'processing','attempts'=>1,'polls'=>0,'next_at'=>$this->now(),
                'lease_token'=>$token,'lease_until'=>$this->now()+120,'submitted_at'=>$this->now(),
                'updated_at'=>$this->now(),'last_code'=>'PREOPEN_EXISTING_ORDER',
            ]);
            Db::name('host')->where('id',$id)->where('status','Failed')
                ->update(['status'=>'Pending','active_time'=>0,'due_time'=>0,'update_time'=>$this->now()]);
            return true;
        });
        if (!$claimed) { return $this->nativeOpenState($id); }
        // Re-read after the claim so the reconciliation timer uses the actual
        // submission time instead of the stale ready-row (submitted_at=0).
        $claimedOp=$this->table('operation')->where('host_id',$id)->find();
        $this->lookupExisting($s,$claimedOp,$gateway,$token);
        return $this->nativeOpenState($id);
    }
    private function nativeOpenState($id)
    {
        $op=$this->table('operation')->where('host_id',$id)->find();
        return [
            'state'=>(string)($op['state'] ?? 'missing'),
            'last_code'=>(string)($op['last_code'] ?? ''),
            'upstream_no'=>(string)($op['upstream_no'] ?? ''),
        ];
    }

    /**
     * Prepare a new purchase attempt only after the previous upstream order was
     * authoritatively marked failed. Unknown, processing, or manual-review
     * results must be pulled/reconciled first; they are never retried here.
     */
    public function retryFailed($id,$actor='native_create')
    {
        if (!is_string($actor) || !preg_match('/^[a-zA-Z0-9:_-]{1,96}$/D',$actor)) {
            throw new \DomainException('无效操作者');
        }
        $s=$this->snapshot($id);
        return Db::transaction(function () use ($id,$s,$actor) {
            list($host,$item)=$this->authority($s);
            $server=Db::name('server')->where('id',$s['server_id'])->lock(true)->find();
            $source=$this->table('source')->where('server_id',$s['server_id'])->find();
            if (!$server || !$source || $server['module']!=='ipipd' || (int)$server['status']!==1 ||
                (int)$server['upstream_use']!==0 || hash('sha256',rtrim($server['url'],'/')."\n".$server['username'])!==$s['fingerprint']) {
                throw new \DomainException('上游接口身份或启用状态已变化');
            }
            $op=$this->table('operation')->where('host_id',$id)->lock(true)->find();
            if (!$op || (int)$op['lease_until']>$this->now() ||
                !in_array($host['status'],['Pending','Failed'],true) ||
                $this->table('delivery')->where('host_id',$id)->find()) {
                throw new \DomainException('当前产品没有可重新发起的开通任务，请刷新状态');
            }
            $ready=$op['state']==='ready' && (int)$op['attempts']===0;
            $failed=$op['state']==='failed_confirmed' && (int)$op['attempts']===1;
            if (!$ready && !$failed) {
                throw new \DomainException('上游结果仍在处理中；请点击“拉取”核实，不能重复开通');
            }
            if ($ready) {
                $this->table('operation')->where('host_id',$id)->update([
                    'next_at'=>$this->now(),'lease_until'=>0,'last_code'=>'MANUAL_OPEN_READY','updated_at'=>$this->now(),
                ]);
                Db::name('host')->where('id',$id)->where('status','Failed')
                    ->update(['status'=>'Pending','active_time'=>0,'due_time'=>0,'update_time'=>$this->now()]);
                return ['state'=>'ready','external_no'=>$op['external_no'],'previous_upstream_no'=>$op['upstream_no'],'actor'=>$actor];
            }
            // Keep the failed order number in the native host name until a new
            // upstream number is confirmed; the operation gets a fresh idempotency key.
            if ($op['upstream_no']!=='') { PurchaseApi::identifier($op['upstream_no']); }
            $external='I2C'.bin2hex(random_bytes(16));
            $this->table('operation')->where('host_id',$id)->update([
                'external_no'=>$external,'upstream_no'=>'','state'=>'ready','attempts'=>0,'polls'=>0,
                'next_at'=>$this->now(),'lease_token'=>'','lease_until'=>0,'submitted_at'=>0,
                'updated_at'=>$this->now(),'last_code'=>'MANUAL_RETRY_READY'
            ]);
            Db::name('host')->where('id',$id)->update(['status'=>'Pending','active_time'=>0,'due_time'=>0,'update_time'=>$this->now()]);
            return ['state'=>'ready','external_no'=>$external,'previous_upstream_no'=>$op['upstream_no'],'actor'=>$actor];
        });
    }
    private function gateway(array $s)
    {
        $g=call_user_func($this->gatewayFactory,(int)$s['server_id']);
        if (!$g instanceof PurchaseGateway || $g->fingerprint()!==$s['fingerprint']) { throw new \DomainException('上游身份不匹配'); }
        return $g;
    }
    /** Run at most ten due operations per bounded scheduler invocation. No frontend execution. */
    public function tick()
    {
        $ids=$this->table('operation')->whereIn('state',['ready','submitting','processing','uncertain'])->where('next_at','<=',$this->now())
            ->where('lease_until','<=',$this->now())->order('next_at')->limit(10)->column('host_id');
        $started=microtime(true);
        foreach ($ids as $id) {
            if (microtime(true)-$started>40) { break; }
            try { $this->step($id); }
            catch (\Throwable $e) {
                // Isolate poison jobs; never log SQL, gateway exceptions or decrypted payloads.
                $this->table('operation')->where('host_id',$id)->whereIn('state',['ready','submitting','processing','uncertain'])
                    ->update(['next_at'=>$this->now()+300,'last_code'=>'LOCAL_REVIEW_REQUIRED']);
            }
        }
        return count($ids);
    }
    public function step($id)
    {
        $op=$this->table('operation')->where('host_id',$id)->find();
        if (!$op || !in_array($op['state'],['ready','submitting','processing','uncertain'],true) || (int)$op['next_at']>$this->now() || (int)$op['lease_until']>$this->now()) { return; }
        $s=$this->snapshot($id);
        try { $gateway=$this->gateway($s); }
        catch (\Throwable $e) { $this->table('operation')->where('host_id',$id)->where('state',$op['state'])->update(['next_at'=>$this->now()+300,'last_code'=>'SOURCE_UNAVAILABLE']); return; }
        if ($op['state']==='ready') {
            if (!$gateway->canSubmit()) { return; } // Do not consume a purchase claim while write gate is closed.
            try { $gateway->preflight($s['data']); }
            catch (\Throwable $e) { $this->table('operation')->where('host_id',$id)->where('state','ready')->update(['next_at'=>$this->now()+300,'last_code'=>'PREFLIGHT_HELD']); return; }
            $token=bin2hex(random_bytes(16));
            $claimed=Db::transaction(function () use ($id,$s,$token) {
                list($host,$item)=$this->authority($s);
                if ($host['status']!=='Pending') { return false; }
                $server=Db::name('server')->where('id',$s['server_id'])->lock(true)->find();
                if (!$server || $server['module']!=='ipipd' || (int)$server['status']!==1 || (int)$server['upstream_use']!==0 ||
                    hash('sha256',rtrim($server['url'],'/')."\n".$server['username'])!==$s['fingerprint']) { return false; }
                return $this->table('operation')->where('host_id',$id)->where('item_id',$item['id'])->where('state','ready')->where('attempts',0)->update([
                    'state'=>'submitting','attempts'=>1,'submitted_at'=>$this->now(),'updated_at'=>$this->now(),
                    'lease_token'=>$token,'lease_until'=>$this->now()+120,'next_at'=>$this->now()+120])===1;
            });
            if (!$claimed) { return; }
            // This point is intentionally outside a transaction. A crash must never revert submitting to ready.
            try {
                $number=PurchaseApi::identifier($gateway->create($s['data'],$op['external_no']));
                $this->recordUpstream($id,$token,$number,['state'=>'processing','lease_until'=>0,'next_at'=>$this->now()+60,'updated_at'=>$this->now(),'last_code'=>'ACCEPTED']);
            } catch (PurchaseRejectedException $e) {
                // The documented business response explicitly rejected this
                // create. It is safe to offer one fresh attempt after the
                // administrator resolves the cause (for example insufficient balance).
                $this->fenced($id,$token)->update([
                    'state'=>'failed_confirmed','attempts'=>1,'lease_until'=>0,
                    'next_at'=>$this->now(),'updated_at'=>$this->now(),'last_code'=>$e->safeCode(),
                ]);
            } catch (\Throwable $e) {
                // Transport loss, timeout, 5xx or malformed data remains unknown.
                // Do not create a second order until an authoritative lookup finishes.
                $this->fenced($id,$token)->update(['state'=>'uncertain','lease_until'=>0,'next_at'=>$this->now()+60,'updated_at'=>$this->now(),'last_code'=>'SUBMIT_UNKNOWN']);
            }
            return;
        }
        $token=bin2hex(random_bytes(16));
        $claimed=$this->table('operation')->where('host_id',$id)->whereIn('state',['submitting','processing','uncertain'])->where('lease_until','<=',$this->now())
            ->update(['lease_token'=>$token,'lease_until'=>$this->now()+120]);
        if (!$claimed) { return; }
        $this->lookupExisting($s,$op,$gateway,$token);
    }
    /** Explicit operator recovery of an EXISTING order only. Never calls preflight/create/step.
     * For legacy snapshots without a confirmed field policy, the missing autoRenew
     * exception is permitted only for a documented sandbox test, never production.
     * The exception is scoped to this synchronous lease; crash/retry defaults back to strict.
     */
    public function recoverExisting($id,$actor,$reason,$sandboxMissing=false)
    {
        if (!is_string($actor) || !preg_match('/^[a-zA-Z0-9:_-]{1,96}$/D',$actor) ||
            !is_string($reason) || trim($reason)==='' || strlen($reason)>500 || !preg_match('//u',$reason) || !is_bool($sandboxMissing)) {
            throw new \DomainException('恢复操作必须记录操作者及核实原因');
        }
        $s=$this->snapshot($id); $gateway=$this->gateway($s); $token=bin2hex(random_bytes(16));
        $claim=Db::transaction(function () use ($id,$s,$actor,$reason,$sandboxMissing,$token) {
            list($host,$item)=$this->authority($s);
            $server=Db::name('server')->where('id',$s['server_id'])->lock(true)->find();
            if (!$server || $server['module']!=='ipipd' || (int)$server['status']!==1 || (int)$server['upstream_use']!==0 ||
                hash('sha256',rtrim($server['url'],'/')."\n".$server['username'])!==$s['fingerprint'] ||
                ($sandboxMissing && $server['url']!=='https://api-sandbox.ipipd.com')) { throw new \DomainException('恢复接口身份无效或不是沙箱'); }
            $op=$this->table('operation')->where('host_id',$id)->lock(true)->find();
            if ($op && $op['state']==='delivered' && $this->table('delivery')->where('host_id',$id)->find()) { return null; }
            if (!$op || $op['state']!=='manual_review' || (int)$op['lease_until']>$this->now() || (int)$op['attempts']!==1 ||
                (int)$op['item_id']!==(int)$item['id'] || $host['status']!=='Pending' || $this->table('delivery')->where('host_id',$id)->find()) {
                throw new \DomainException('仅允许恢复已提交一次且等待人工核实的现有订单');
            }
            PurchaseApi::identifier($op['upstream_no']); PurchaseApi::identifier($op['external_no']);
            $audit=$this->table('recovery')->insertGetId(['host_id'=>$id,'actor'=>$actor,'reason'=>$reason,
                'sandbox_missing_autorenew'=>$sandboxMissing?1:0,'previous_code'=>$op['last_code'],'created_at'=>$this->now()]);
            $this->table('operation')->where('host_id',$id)->update(['state'=>'processing','lease_token'=>$token,
                'lease_until'=>$this->now()+120,'updated_at'=>$this->now(),'last_code'=>'RECOVERY_LOOKUP']);
            return [$op,$audit];
        });
        if ($claim===null) { return 'delivered'; }
        $this->lookupExisting($s,$claim[0],$gateway,$token,$sandboxMissing);
        $state=$this->table('operation')->where('host_id',$id)->value('state');
        $this->table('recovery')->where('id',$claim[1])->update(['outcome'=>$state]);
        return $state;
    }
    /**
     * Attach an order created manually in the IPIPD console. The administrator
     * enters the upstream order number into the native host identifier and
     * clicks Pull. Read-only lookup and local snapshot checks still apply.
     */
    public function attachUpstream($id,$orderNo,$actor='admin_manual')
    {
        if (!is_string($actor) || !preg_match('/^[a-zA-Z0-9:_-]{1,96}$/D',$actor)) throw new \DomainException('无效操作者');
        $orderNo=PurchaseApi::identifier($orderNo);
        $s=$this->snapshot($id);
        list($host,$item)=$this->authority($s);
        if ($host['status']!=='Pending' || $this->table('delivery')->where('host_id',$id)->find()) {
            throw new \DomainException('仅等待开通的产品可以关联手工上游订单');
        }
        $op=$this->table('operation')->where('host_id',$id)->find();
        if ($op && !(($op['state']==='ready' && (int)$op['attempts']===0) ||
            ($op['state']==='failed_confirmed' && (int)$op['attempts']===1))) {
            throw new \DomainException('已有自动开通记录，请先使用“拉取”核实，不能重复关联');
        }
        $duplicate=$this->table('operation')->where('upstream_no',$orderNo)->where('host_id','<>',$id)->find();
        if ($duplicate) throw new \DomainException('该上游订单已关联其他产品');
        $gateway=$this->gateway($s);
        if (!method_exists($gateway,'lookupByOrderNo')) throw new \DomainException('当前接口不支持按上游订单号拉取');
        $result=$gateway->lookupByOrderNo($s['data'],$orderNo);
        if ($result===null) throw new \DomainException('没有查询到该上游订单，请核对产品标识');
        $order=$result['order'] ?? [];
        if (($order['orderNo'] ?? null)!==$orderNo || ($order['type'] ?? null)!==1 ||
            ($order['quantity'] ?? null)!==1 || ($order['days'] ?? null)!==$s['data']['days'] ||
            ($order['currency'] ?? null)!==$s['data']['currency']) {
            throw new \DomainException('上游订单的周期、币种、数量或类型与本地账单不一致');
        }
        $token=bin2hex(random_bytes(16));
        $audit=0;
        $row=Db::transaction(function () use ($id,$s,$item,$orderNo,$actor,$token,&$audit) {
            list($current,$currentItem)=$this->authority($s);
            if ($current['status']!=='Pending' || (int)$currentItem['id']!==(int)$item['id'] ||
                $this->table('delivery')->where('host_id',$id)->find()) {
                throw new \DomainException('产品状态已变化，请刷新后重试');
            }
            $op=$this->table('operation')->where('host_id',$id)->lock(true)->find();
            if ($op && !(($op['state']==='ready' && (int)$op['attempts']===0) ||
                ($op['state']==='failed_confirmed' && (int)$op['attempts']===1))) {
                throw new \DomainException('已有自动开通记录，请使用“拉取”核实');
            }
            $duplicate=$this->table('operation')->where('upstream_no',$orderNo)->where('host_id','<>',$id)->find();
            if ($duplicate) throw new \DomainException('该上游订单已关联其他产品');
            $external='MANUAL-'.bin2hex(random_bytes(12));
            if ($op) {
                $previous=$op['last_code'];
                $this->table('operation')->where('host_id',$id)->update([
                    'external_no'=>$external,'upstream_no'=>$orderNo,'state'=>'processing','attempts'=>1,'polls'=>0,
                    'next_at'=>$this->now()+60,'lease_token'=>$token,'lease_until'=>$this->now()+120,
                    'submitted_at'=>$this->now(),'updated_at'=>$this->now(),'last_code'=>'MANUAL_UPSTREAM_LINKED',
                ]);
                $row=array_merge($op,['external_no'=>$external,'upstream_no'=>$orderNo,'state'=>'processing','attempts'=>1,
                    'last_code'=>'MANUAL_UPSTREAM_LINKED']);
            } else {
                $previous='NO_OPERATION';
                $this->table('operation')->insert([
                    'host_id'=>$id,'item_id'=>(int)$item['id'],'external_no'=>$external,'upstream_no'=>$orderNo,
                    'state'=>'processing','attempts'=>1,'polls'=>0,'next_at'=>$this->now()+60,
                    'lease_token'=>$token,'lease_until'=>$this->now()+120,'created_at'=>$this->now(),
                    'submitted_at'=>$this->now(),'updated_at'=>$this->now(),'last_code'=>'MANUAL_UPSTREAM_LINKED',
                ]);
                $row=$this->table('operation')->where('host_id',$id)->find();
            }
            $audit=$this->table('recovery')->insertGetId(['host_id'=>$id,'actor'=>$actor,
                'reason'=>'IDCsmart 原生拉取：手工关联上游订单 '.$orderNo,'sandbox_missing_autorenew'=>0,
                'previous_code'=>$previous,'created_at'=>$this->now()]);
            return $row;
        });
        $this->lookupExisting($s,$row,$gateway,$token,false);
        $state=$this->table('operation')->where('host_id',$id)->value('state');
        $this->table('recovery')->where('id',$audit)->update(['outcome'=>$state]);
        return ['state'=>$state,'delivery'=>$this->table('delivery')->where('host_id',$id)->find()];
    }
    /**
     * Native admin host sync: query an existing upstream order/instance and
     * copy its current connection, credentials and documented status back to
     * the native host. This path never creates or renews an upstream order.
     */
    public function syncExisting($id,$actor='native_sync')
    {
        if (!is_string($actor) || !preg_match('/^[a-zA-Z0-9:_-]{1,96}$/D',$actor)) throw new \DomainException('无效操作者');
        $s=$this->snapshot($id); $gateway=$this->gateway($s);
        $host=Db::name('host')->where('id',$id)->where('is_delete',0)->find();
        if (!$host || (int)$host['client_id']!==(int)$s['client_id'] || (int)$host['product_id']!==(int)$s['product_id'] ||
            (int)$host['server_id']!==(int)$s['server_id'] || (int)$host['order_id']!==(int)$s['order_id']) {
            throw new \DomainException('IPIPD 产品与付款前订单关联不一致');
        }
        $op=$this->table('operation')->where('host_id',$id)->find();
        $delivery=$this->table('delivery')->where('host_id',$id)->find();
        if ($delivery) {
            if (!$op || $op['state']!=='delivered' || !in_array($host['status'],['Pending','Active','Suspended','Failed'],true)) throw new \DomainException('交付状态需核实');
            if ((int)$delivery['server_id']!==(int)$s['server_id']) { throw new \DomainException('IPIPD 交付接口关联不一致'); }
            if (!method_exists($gateway,'inspect')) { throw new \DomainException('当前接口不支持实例查询'); }
            $instance=$gateway->inspect($delivery['proxy_id']);
            if ($instance===null) {
                throw new \DomainException('上游未查到该产品实例；可能尚未开通，请稍后重新拉取');
            }
            if (!is_array($instance) || ($instance['proxyId']??null)!==$delivery['proxy_id'] ||
                !is_int($instance['status']??null) || !in_array($instance['status'],[0,1,2,3,4,5],true)) {
                throw new \UnexpectedValueException('上游实例身份或状态不一致');
            }
            $upstreamStatus=(int)$instance['status'];
            $hostStatus=[0=>'Pending',1=>'Pending',2=>'Active',3=>'Suspended',4=>'Failed',5=>'Failed'][$upstreamStatus];
            // A paid native renewal extends the IDCsmart due time before the
            // asynchronous upstream operation is confirmed. Reconcile that
            // state before interpreting host/delivery expiry as an anomaly.
            $pendingRenewal=Db::name('module_ipipd_renewal')->alias('r')->join('order b','b.id=r.order_id')
                ->where('r.host_id',$id)->where('b.status','Paid')->where('r.state','<>','delivered')
                ->field('r.id,r.order_id,r.state,r.last_code')->order('r.id','desc')->find();
            if($pendingRenewal) {
                return ['state'=>'renewal_pending','delivery'=>null,
                    'renewal_state'=>(string)$pendingRenewal['state'],
                    'renewal_code'=>(string)$pendingRenewal['last_code']];
            }
            $deliveryChanges=[]; $hostChanges=['status'=>$hostStatus,'update_time'=>$this->now()];
            if ($upstreamStatus===2) {
                if (!is_string($instance['ip']??null) || !filter_var($instance['ip'],FILTER_VALIDATE_IP) ||
                    !is_int($instance['port']??null) || $instance['port']<1 || $instance['port']>65535) {
                    throw new \UnexpectedValueException('上游实例连接信息无效');
                }
                foreach (['username','password'] as $key) {
                    if (!is_string($instance[$key]??null) || $instance[$key]==='' || strlen($instance[$key])>512 ||
                        !preg_match('//u',$instance[$key]) || preg_match('/[\x00-\x1f\x7f]/',$instance[$key])) {
                        throw new \UnexpectedValueException('上游实例账号密码无效');
                    }
                }
                $active=$this->millis($instance['activatedAt']??null);
                $expires=$this->millis($instance['expiresAt']??null);
                if ($expires<=$this->now() || $active>$this->now()+300 || $expires-$active<$s['data']['days']*86400-300) {
                    throw new \UnexpectedValueException('上游实例有效期无效');
                }
                if (abs($expires-(int)$host['due_time'])>60 || abs($expires-(int)$delivery['expires_at'])>60) {
                    return ['state'=>'expiry_mismatch','delivery'=>null];
                }
                $credentials=$delivery['credentials'];
                try {
                    $old=$this->vault->open($credentials,$this->context($id,$delivery['server_id'],$delivery['proxy_id']));
                } catch (\Throwable $e) { $old=null; }
                if (!is_array($old) || ($old['username']??null)!==$instance['username'] || ($old['password']??null)!==$instance['password']) {
                    $credentials=$this->vault->seal(
                        ['username'=>$instance['username'],'password'=>$instance['password']],
                        $this->context($id,$delivery['server_id'],$delivery['proxy_id'])
                    );
                }
                $deliveryChanges=[
                    'ip'=>$instance['ip'],'port'=>$instance['port'],'credentials'=>$credentials,
                    'activated_at'=>$active,'expires_at'=>$expires,
                ];
                $hostChanges['active_time']=$active;
                $hostChanges['due_time']=$expires;
            } elseif ($upstreamStatus===3 && array_key_exists('expiresAt',$instance)) {
                $expires=$this->millis($instance['expiresAt']);
                if ($expires>0) {
                    $deliveryChanges['expires_at']=$expires;
                    $hostChanges['due_time']=$expires;
                }
            }
            // Recheck after the network read. A concurrent paid renewal must
            // still prevent this read-only path from overwriting either time.
            $check=function () use ($id) {
                return Db::name('module_ipipd_renewal')->alias('r')->join('order b','b.id=r.order_id')
                    ->where('r.host_id',$id)->where('b.status','Paid')->where('r.state','<>','delivered')->count();
            };
            if ($check()) return ['state'=>'renewal_pending','delivery'=>null];
            $delivery=Db::transaction(function () use ($id,$host,$delivery,$deliveryChanges,$hostChanges,$check,$upstreamStatus,$instance) {
                $current=Db::name('host')->where('id',$id)->lock(true)->find();
                $locked=$this->table('delivery')->where('host_id',$id)->lock(true)->find();
                if (!$current || $locked!==$delivery || $check()) throw new \DomainException('交付或续费处理中，请重新核实');
                foreach (['status','is_delete','client_id','server_id','product_id','order_id','due_time'] as $key) {
                    if ($current[$key]!==$host[$key]) throw new \DomainException('本地产品已变化，请重新拉取');
                }
                if ($deliveryChanges) $this->table('delivery')->where('host_id',$id)->update($deliveryChanges);
                Db::name('host')->where('id',$id)->update($hostChanges);
                if ($upstreamStatus===2) {
                    NativeConnection::write($id,$instance['ip'],$instance['port'],$instance['username'],$instance['password'],$this->now());
                }
                return $this->table('delivery')->where('host_id',$id)->find();
            });
            return ['state'=>'delivered','delivery'=>$delivery,'host_status'=>$hostStatus];
        }
        if (!$op || ($op['state']==='ready' && (int)$op['attempts']===0)) {
            // The untouched generated native identifier is not an upstream
            // order number. Pull only links a manually created upstream order
            // after the administrator replaces it with the real order number.
            if (preg_match('/^ser[0-9]{12}$/D',(string)$host['name'])) {
                return ['state'=>'not_submitted','delivery'=>null];
            }
            return $this->attachUpstream($id,(string)$host['name'],$actor);
        }
        if (!$op || ($op['state']==='failed_confirmed' && (int)$op['attempts']===1)) {
            return $this->attachUpstream($id,(string)$host['name'],$actor);
        }
        if (!$op || !in_array($op['state'],['submitting','processing','uncertain','manual_review'],true) ||
            (int)$op['attempts']!==1 || (int)$op['lease_until']>$this->now()) {
            throw new \DomainException('没有可拉取的已提交上游订单，请先核对订单状态');
        }
        $token=bin2hex(random_bytes(16));
        $audit=0;
        $claimed=Db::transaction(function () use ($id,$s,$token,$actor,&$audit) {
            list($current,$item)=$this->authority($s);
            $row=$this->table('operation')->where('host_id',$id)->lock(true)->find();
            if (!$row || (int)$row['attempts']!==1 || (int)$row['lease_until']>$this->now() ||
                !in_array($current['status'],['Pending','Failed'],true) || (int)$row['item_id']!==(int)$item['id'] || $this->table('delivery')->where('host_id',$id)->find() ||
                !in_array($row['state'],['submitting','processing','uncertain','manual_review'],true)) { return null; }
            $audit=$this->table('recovery')->insertGetId(['host_id'=>$id,'actor'=>$actor,'reason'=>'IDCsmart 原生拉取：仅核验已有订单',
                'sandbox_missing_autorenew'=>0,'previous_code'=>$row['last_code'],'created_at'=>$this->now()]);
            $this->table('operation')->where('host_id',$id)->update(['state'=>'processing','lease_token'=>$token,'lease_until'=>$this->now()+120,'updated_at'=>$this->now(),'last_code'=>'NATIVE_SYNC_LOOKUP']);
            return $row;
        });
        if (!$claimed) { throw new \DomainException('上游查询正在进行，请稍后重试'); }
        $this->lookupExisting($s,$claimed,$gateway,$token,false);
        $state=$this->table('operation')->where('host_id',$id)->value('state');
        $this->table('recovery')->where('id',$audit)->update(['outcome'=>$state]);
        return ['state'=>$state,'delivery'=>$this->table('delivery')->where('host_id',$id)->find()];
    }
    private function lookupExisting(array $s,array $op,PurchaseGateway $gateway,$token,$sandboxMissing=false)
    {
        $id=$s['host_id'];
        try {
            $manual=strpos((string)$op['external_no'],'MANUAL-')===0;
            $result=$manual
                ? $gateway->lookupByOrderNo($s['data'],$op['upstream_no'])
                : $gateway->lookup($s['data'],$op['external_no'],$op['upstream_no']);
            if ($result===null) { $this->waiting($op,$token,'ORDER_NOT_FOUND'); return; }
            $order=$result['order'];
            if ((!$manual && ($order['externalOrderNo'] ?? null)!==$op['external_no']) ||
                ($op['upstream_no']!=='' && ($order['orderNo'] ?? null)!==$op['upstream_no']) ||
                ($order['type'] ?? null)!==1 || ($order['quantity'] ?? null)!==1 || ($order['days'] ?? null)!==$s['data']['days'] ||
                ($order['currency'] ?? null)!==$s['data']['currency']) { throw new \UnexpectedValueException('identity_mismatch'); }
            $number=PurchaseApi::identifier($order['orderNo']);
            $this->recordUpstream($id,$token,$number);
            if (($order['status'] ?? null)===4 || ($order['status'] ?? null)===5) { $this->terminal($id,$token,'failed_confirmed','UPSTREAM_FAILED'); return; }
            if (in_array($order['status'] ?? null,[6,7,8],true)) { $this->terminal($id,$token,'manual_review','UPSTREAM_REVERSED'); return; }
            if (($order['status'] ?? null)===0) { $this->waiting($op,$token,'UPSTREAM_UNPAID'); return; }
            if (($order['status'] ?? null)===1) { $this->waiting($op,$token,'UPSTREAM_PAID'); return; }
            if (($order['status'] ?? null)===2) { $this->waiting($op,$token,'UPSTREAM_PROCESSING'); return; }
            if (($order['status'] ?? null)!==3) { throw new \UnexpectedValueException('unknown_order_state'); }
            if ($result['instance']===null) { $this->waiting($op,$token,'INSTANCE_PENDING'); return; }
            $delivery=$this->validateDelivery($s,$order,$result['instance'],$sandboxMissing);
            $this->deliver($id,$token,$s,$delivery);
        } catch (\UnexpectedValueException $e) {
            $code=$e->getMessage()==='unverified_auto_renew' ? 'AUTORENEW_UNVERIFIED' : 'RESPONSE_CONFLICT';
            $this->terminal($id,$token,'manual_review',$code);
        }
        catch (\Throwable $e) { $this->waiting($op,$token,'LOOKUP_OR_LOCAL_FAILURE'); }
    }
    private function recordUpstream($id,$token,$number,array $changes=[])
    {
        Db::transaction(function () use ($id,$token,$number,$changes) {
            // Same lock order as delivery/recovery. A revoked lease cannot rename any host.
            Db::name('host')->where('id',$id)->lock(true)->find();
            $op=$this->fenced($id,$token)->lock(true)->find();
            if (!$op) { return; }
            $this->fenced($id,$token)->update(array_merge($changes,['upstream_no'=>$number]));
            // Only the first persisted order number changes the native display identifier.
            // Later polling leaves any subsequent administrator rename alone.
            if ($op['upstream_no']!==$number) { UpstreamIdentifier::sync($id); }
        });
    }
    private function fenced($id,$token) { return $this->table('operation')->where('host_id',$id)->where('lease_token',$token)->whereIn('state',['submitting','processing','uncertain']); }
    private function terminal($id,$token,$state,$code)
    {
        $this->fenced($id,$token)->update(['state'=>$state,'last_code'=>$code,'lease_until'=>0,'updated_at'=>$this->now()]);
    }
    private function waiting(array $op,$token,$code)
    {
        $polls=(int)$op['polls']+1;
        if ($this->now()-(int)$op['submitted_at']>=86400 || $polls>=48) { $this->terminal($op['host_id'],$token,'manual_review','RECONCILIATION_LIMIT'); return; }
        $state=in_array($code,['UPSTREAM_UNPAID','UPSTREAM_PAID','UPSTREAM_PROCESSING','INSTANCE_PENDING'],true) ? 'processing' : 'uncertain';
        $this->fenced($op['host_id'],$token)->update(['state'=>$state,'polls'=>$polls,'next_at'=>$this->now()+min(1800,60*(2**min($polls,5))),
            'lease_until'=>0,'last_code'=>$code,'updated_at'=>$this->now()]);
    }
    private function millis($value)
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]{12}$/D',(string)$value)) { throw new \UnexpectedValueException('expected_millisecond_timestamp'); }
        $seconds=(int)floor((int)$value/1000);
        if ($seconds>2147483647) { throw new \UnexpectedValueException('native_timestamp_out_of_range'); }
        return $seconds;
    }
    private function validateDelivery(array $s,array $order,array $i,$sandboxMissing=false)
    {
        $proxy=PurchaseApi::identifier($i['proxyId'] ?? null); $r=$s['data']['resource'];
        if (!isset($order['instances']) || !is_array($order['instances']) || count($order['instances'])!==1 || ($order['instances'][0]['proxyId'] ?? null)!==$proxy) {
            throw new \UnexpectedValueException('instance_identity_mismatch');
        }
        // Both endpoints document StaticInstanceV2DTO. Real sandbox search omits ispType,
        // but the authenticated order's SAME proxyId includes it. Never infer from our request.
        $embedded=$order['instances'][0];
        foreach (['countryCode','cityCode','status','ip','port','ispType','autoRenew'] as $field) {
            if (array_key_exists($field,$i) && array_key_exists($field,$embedded) && $i[$field]!==$embedded[$field]) {
                throw new \UnexpectedValueException('conflicting_instance_evidence');
            }
        }
        foreach (['ispType','autoRenew'] as $field) {
            if (!array_key_exists($field,$i) && array_key_exists($field,$embedded)) { $i[$field]=$embedded[$field]; }
        }
        // Only omission is covered by the confirmed, frozen new-purchase policy.
        // Explicit null/true/invalid values and contradictory evidence stay fail-closed.
        // Old snapshots retain strict semantics, except the existing audited sandbox recovery.
        $manualDefaults=($s['data']['field_policy'] ?? null)===self::FIELD_POLICY;
        $unknown=!array_key_exists('autoRenew',$i);
        if ((!$unknown && !is_bool($i['autoRenew'])) || ($unknown && !$manualDefaults && !$sandboxMissing)) { throw new \UnexpectedValueException('unverified_auto_renew'); }
        if (
            ($i['status'] ?? null)!==2 || (!$unknown && $i['autoRenew']!==false) || ($i['countryCode'] ?? null)!==$r['countryCode'] ||
            ($i['cityCode'] ?? null)!==$r['cityCode'] || ($i['ispType'] ?? null)!==$r['ispType'] ||
            !is_string($i['ip'] ?? null) || !filter_var($i['ip'],FILTER_VALIDATE_IP) || !is_int($i['port'] ?? null) || $i['port']<1 || $i['port']>65535) { throw new \UnexpectedValueException('instance_identity_or_connection_mismatch'); }
        foreach (['username','password'] as $key) {
            if (!is_string($i[$key] ?? null) || $i[$key]==='' || strlen($i[$key])>512 || !preg_match('//u',$i[$key]) || preg_match('/[\x00-\x1f\x7f]/',$i[$key])) { throw new \UnexpectedValueException('invalid_credentials'); }
        }
        $active=$this->millis($i['activatedAt'] ?? null); $expiry=$this->millis($i['expiresAt'] ?? null);
        if ($expiry<=$this->now() || $active>$this->now()+300 || $expiry-$active < $s['data']['days']*86400-300) { throw new \UnexpectedValueException('invalid_instance_expiry'); }
        return ['host_id'=>$s['host_id'],'server_id'=>$s['server_id'],'proxy_id'=>$proxy,'ip'=>$i['ip'],'port'=>$i['port'],
            'credentials'=>$this->vault->seal(['username'=>$i['username'],'password'=>$i['password']],$this->context($s['host_id'],$s['server_id'],$proxy)),
            'activated_at'=>$active,'expires_at'=>$expiry,'native_username'=>$i['username'],'native_password'=>$i['password']];
    }
    private function context($host,$server,$proxy) { return 'ipipd:'.$host.':'.$server.':'.$proxy; }
    private function deliver($id,$token,array $s,array $delivery)
    {
        Db::transaction(function () use ($id,$token,$s,$delivery) {
            list($host,$item)=$this->authority($s);
            if (!in_array($host['status'],['Pending','Failed'],true)) { $this->terminal($id,$token,'manual_review','HOST_STATE_CONFLICT'); return; }
            $locked=$this->fenced($id,$token)->lock(true)->find();
            if (!$locked || (int)$locked['item_id']!==(int)$item['id']) { return; }
            $username=$delivery['native_username'];
            $password=$delivery['native_password'];
            unset($delivery['native_username'],$delivery['native_password']);
            $this->table('delivery')->insert($delivery);
            Db::name('host')->where('id',$id)->update(['status'=>'Active','active_time'=>$delivery['activated_at'],'due_time'=>$delivery['expires_at'],'update_time'=>$this->now()]);
            NativeConnection::write($id,$delivery['ip'],$delivery['port'],$username,$password,$this->now());
            $this->table('outbox')->insert(['host_id'=>$id,'event'=>'host_active','state'=>'pending','created_at'=>$this->now()]);
            $this->terminal($id,$token,'delivered','DELIVERED');
        });
    }
    /**
     * Rotate one delivered instance's upstream username/password and replace the
     * encrypted local delivery record. The upstream POST is issued at most once.
     */
    public function resetCredentials($hostId,$clientId,array $options=[])
    {
        if ((int)$clientId<=0) { throw new \DomainException('请先登录'); }
        $request=$this->credentialResetRequest($options);
        $lock=''; $locked=false;
        try {
            list($snapshot,$host,$delivery)=$this->credentialResetTarget($hostId,$clientId);
            $gateway=$this->gateway($snapshot);
            if (!method_exists($gateway,'resetCredentials') || !method_exists($gateway,'currentCredentials')) {
                throw new \DomainException('当前接口不支持账号密码重置');
            }
            $old=$this->vault->open($delivery['credentials'],$this->context($hostId,$delivery['server_id'],$delivery['proxy_id']));
            $lock='ipipd-reset-'.(int)$hostId;
            $got=Db::query('SELECT GET_LOCK(?,10) AS acquired',[$lock]);
            if (!is_array($got) || !isset($got[0]['acquired']) || (int)$got[0]['acquired']!==1) {
                throw new \DomainException('该产品正在重置账号密码，请勿重复操作');
            }
            $locked=true;

            // Recheck ownership, state and upstream identity after acquiring the
            // process-wide product lock but before the single write request.
            list($current,$currentHost,$currentDelivery)=$this->credentialResetTarget($hostId,$clientId);
            if ($current['fingerprint']!==$snapshot['fingerprint'] || $currentDelivery['proxy_id']!==$delivery['proxy_id'] ||
                !hash_equals($delivery['credentials'],$currentDelivery['credentials']) || $currentHost['status']!=='Active') {
                throw new \DomainException('产品状态已变化，请刷新后再试');
            }

            try {
                $fresh=$gateway->resetCredentials($currentDelivery['proxy_id'],$request);
            } catch (\Throwable $writeError) {
                // The write may have succeeded even if its response was lost. A
                // read-only instance lookup distinguishes changed from unchanged
                // credentials without issuing a second write.
                try { $observed=$gateway->currentCredentials($currentDelivery['proxy_id']); }
                catch (\Throwable $readError) {
                    $this->credentialResetUnverified($hostId);
                    throw new CredentialResetUnverifiedException(
                        '修改结果暂未确认，请稍后点击“刷新”完成核对'
                    );
                }
                if (hash_equals($old['username'],$observed['username']) && hash_equals($old['password'],$observed['password'])) {
                    throw new \DomainException($this->credentialResetWriteMessage($writeError));
                }
                $fresh=$observed;
            }
            foreach (['username','password'] as $field) {
                if (!is_string($fresh[$field] ?? null) || !preg_match('/^[A-Za-z0-9]{8,32}$/D',$fresh[$field])) {
                    throw new \DomainException('返回的新账号密码格式无效，请点击“刷新”核对');
                }
            }
            if (!$request['random'] &&
                (!hash_equals($request['username'],$fresh['username']) ||
                 !hash_equals($request['password'],$fresh['password']))) {
                throw new \DomainException('账号密码修改结果异常，请点击“刷新”核对');
            }
            if (hash_equals($old['username'],$fresh['username']) && hash_equals($old['password'],$fresh['password'])) {
                throw new \DomainException('未检测到新的账号密码，请刷新后再试');
            }
            $sealed=$this->vault->seal(['username'=>$fresh['username'],'password'=>$fresh['password']],
                $this->context($hostId,$delivery['server_id'],$delivery['proxy_id']));

            Db::transaction(function () use ($hostId,$clientId,$snapshot,$delivery,$sealed,$fresh) {
                list($current)=$this->authority($snapshot);
                if ((int)$current['client_id']!==(int)$clientId || $current['status']!=='Active' ||
                    (int)$current['is_delete']!==0) {
                    throw new \DomainException('产品状态已变化，未保存新账号密码');
                }
                $row=$this->table('delivery')->where('host_id',$hostId)->lock(true)->find();
                if (!$row || $row['proxy_id']!==$delivery['proxy_id'] ||
                    !hash_equals($delivery['credentials'],$row['credentials'])) {
                    throw new \DomainException('交付记录已变化，未覆盖新账号密码');
                }
                $updated=$this->table('delivery')->where('host_id',$hostId)
                    ->where('proxy_id',$delivery['proxy_id'])->where('credentials',$delivery['credentials'])
                    ->update(['credentials'=>$sealed]);
                if ($updated!==1) { throw new \DomainException('新账号密码保存失败'); }
                $saved=$this->table('delivery')->where('host_id',$hostId)->find();
                $check=$saved ? $this->vault->open($saved['credentials'],
                    $this->context($hostId,$saved['server_id'],$saved['proxy_id'])) : null;
                if (!is_array($check) || !hash_equals($fresh['username'],$check['username']) ||
                    !hash_equals($fresh['password'],$check['password'])) {
                    throw new \DomainException('新账号密码完整性校验失败');
                }
                NativeConnection::write($hostId,$delivery['ip'],$delivery['port'],$fresh['username'],$fresh['password'],$this->now());
            });
            // Best-effort audit for customer-visible reset time and administrator
            // review. Credentials and response bodies are never recorded.
            try {
                $this->table('recovery')->insert(['host_id'=>$hostId,'actor'=>'customer:self',
                    'reason'=>'客户主动重置连接账号密码','sandbox_missing_autorenew'=>0,
                    'previous_code'=>'CREDENTIAL_RESET','outcome'=>'delivered','created_at'=>$this->now()]);
            } catch (\Throwable $auditError) {}
            return ['host_id'=>(int)$hostId,'reset'=>true];
        } finally {
            if ($locked) {
                try { Db::query('SELECT RELEASE_LOCK(?) AS released',[$lock]); } catch (\Throwable $e) {}
            }
        }
    }
    /**
     * Read-only recovery after an uncertain credential write. It adopts the
     * current upstream credentials only when they differ from the local value.
     */
    public function reconcileCredentials($hostId,$clientId)
    {
        if ((int)$clientId<=0) { throw new \DomainException('请先登录'); }
        $pending=$this->pendingCredentialReset($hostId);
        if (!$pending) { throw new \DomainException('当前没有需要确认的连接信息'); }
        $lock=''; $locked=false;
        try {
            list($snapshot,$host,$delivery)=$this->credentialResetTarget($hostId,$clientId,true);
            $gateway=$this->gateway($snapshot);
            if (!method_exists($gateway,'currentCredentials')) {
                throw new \DomainException('当前接口不支持连接信息核对');
            }
            $lock='ipipd-reset-'.(int)$hostId;
            $got=Db::query('SELECT GET_LOCK(?,10) AS acquired',[$lock]);
            if (!is_array($got) || !isset($got[0]['acquired']) || (int)$got[0]['acquired']!==1) {
                throw new \DomainException('该产品正在处理连接信息，请稍后再试');
            }
            $locked=true;
            list($current,$currentHost,$currentDelivery)=$this->credentialResetTarget($hostId,$clientId,true);
            if ($current['fingerprint']!==$snapshot['fingerprint'] ||
                $currentDelivery['proxy_id']!==$delivery['proxy_id'] ||
                !hash_equals($delivery['credentials'],$currentDelivery['credentials']) ||
                $currentHost['status']!=='Active') {
                throw new \DomainException('产品状态已变化，请刷新后再试');
            }
            try {
                $observed=$gateway->currentCredentials($currentDelivery['proxy_id']);
            } catch (\Throwable $readError) {
                throw new \DomainException('连接信息暂时无法更新，请稍后再试');
            }
            $old=$this->vault->open($delivery['credentials'],
                $this->context($hostId,$delivery['server_id'],$delivery['proxy_id']));
            if (hash_equals($old['username'],$observed['username']) &&
                hash_equals($old['password'],$observed['password'])) {
                $this->table('recovery')->where('id',$pending['id'])->update([
                    'outcome'=>'reconciled_unchanged','reason'=>'客户核对连接信息：未发生变更',
                ]);
                return ['host_id'=>(int)$hostId,'changed'=>false];
            }
            $sealed=$this->vault->seal($observed,
                $this->context($hostId,$delivery['server_id'],$delivery['proxy_id']));
            Db::transaction(function () use ($hostId,$clientId,$snapshot,$delivery,$sealed,$observed,$pending) {
                list($current)=$this->authority($snapshot);
                if ((int)$current['client_id']!==(int)$clientId || $current['status']!=='Active' ||
                    (int)$current['is_delete']!==0) {
                    throw new \DomainException('产品状态已变化，请刷新后再试');
                }
                $row=$this->table('delivery')->where('host_id',$hostId)->lock(true)->find();
                if (!$row || $row['proxy_id']!==$delivery['proxy_id'] ||
                    !hash_equals($delivery['credentials'],$row['credentials'])) {
                    throw new \DomainException('交付记录已变化，请刷新后再试');
                }
                $updated=$this->table('delivery')->where('host_id',$hostId)
                    ->where('proxy_id',$delivery['proxy_id'])->where('credentials',$delivery['credentials'])
                    ->update(['credentials'=>$sealed]);
                if ($updated!==1) { throw new \DomainException('连接信息保存失败，请稍后再试'); }
                $saved=$this->table('delivery')->where('host_id',$hostId)->find();
                $check=$saved ? $this->vault->open($saved['credentials'],
                    $this->context($hostId,$saved['server_id'],$saved['proxy_id'])) : null;
                if (!is_array($check) || !hash_equals($observed['username'],$check['username']) ||
                    !hash_equals($observed['password'],$check['password'])) {
                    throw new \DomainException('连接信息完整性校验失败，请稍后再试');
                }
                $this->table('recovery')->where('id',$pending['id'])->update([
                    'outcome'=>'reconciled_changed','reason'=>'客户核对连接信息：已同步新凭证',
                ]);
                NativeConnection::write($hostId,$delivery['ip'],$delivery['port'],$observed['username'],$observed['password'],$this->now());
            });
            return ['host_id'=>(int)$hostId,'changed'=>true];
        } finally {
            if ($locked) {
                try { Db::query('SELECT RELEASE_LOCK(?) AS released',[$lock]); } catch (\Throwable $e) {}
            }
        }
    }
    private function credentialResetUnverified($hostId)
    {
        $this->table('recovery')->insert([
            'host_id'=>(int)$hostId,
            'actor'=>'customer:self',
            'reason'=>'账号密码修改结果待客户核对',
            'sandbox_missing_autorenew'=>0,
            'previous_code'=>'CREDENTIAL_RESET_UNVERIFIED',
            'outcome'=>'uncertain',
            'created_at'=>$this->now(),
        ]);
    }
    private function pendingCredentialReset($hostId)
    {
        return $this->table('recovery')->where('host_id',(int)$hostId)
            ->where('previous_code','CREDENTIAL_RESET_UNVERIFIED')
            ->where('outcome','uncertain')->order('id','desc')->find();
    }
    private function credentialResetRequest(array $options)
    {
        $random=$options['random'] ?? true;
        if ($random===true || $random===1 || $random==='1' || $random==='true') {
            return ['random'=>true];
        }
        if (!in_array($random,[false,0,'0','false'],true)) {
            throw new \DomainException('请选择账号密码修改方式');
        }
        $username=$options['username'] ?? null;
        $password=$options['password'] ?? null;
        if (!is_string($username) || !preg_match('/^[A-Za-z0-9]{8,32}$/D',$username)) {
            throw new \DomainException('用户名需为 8–32 位字母或数字');
        }
        if (!is_string($password) || !preg_match('/^[A-Za-z0-9]{8,32}$/D',$password)) {
            throw new \DomainException('密码需为 8–32 位字母或数字');
        }
        return ['random'=>false,'username'=>$username,'password'=>$password];
    }
    private function credentialResetWriteMessage(\Throwable $e)
    {
        return '账号密码未修改，请稍后重试；如持续失败请联系管理员';
    }
    private function credentialResetTarget($hostId,$clientId,$allowPending=false)
    {
        if (!$allowPending && $this->pendingCredentialReset($hostId)) {
            throw new \DomainException('请先点击“刷新”，确认上次修改结果');
        }
        $snapshot=$this->snapshot($hostId);
        list($host)=$this->authority($snapshot);
        if ((int)$host['client_id']!==(int)$clientId || $host['status']!=='Active' || (int)$host['is_delete']!==0) {
            throw new \DomainException('仅使用中的已交付产品可以重置账号密码');
        }
        $operation=$this->table('operation')->where('host_id',$hostId)->find();
        $delivery=$this->table('delivery')->where('host_id',$hostId)->find();
        if (!$operation || $operation['state']!=='delivered' || !$delivery ||
            (int)$delivery['server_id']!==(int)$snapshot['server_id'] || (int)$delivery['expires_at']<=$this->now()) {
            throw new \DomainException('仅使用中的已交付产品可以重置账号密码');
        }
        $server=Db::name('server')->where('id',$snapshot['server_id'])->find();
        $source=$this->table('source')->where('server_id',$snapshot['server_id'])->find();
        if (!$server || !$source || $server['module']!=='ipipd' || (int)$server['status']!==1 ||
            (int)$server['upstream_use']!==0 ||
            hash('sha256',rtrim($server['url'],'/')."\n".$server['username'])!==$snapshot['fingerprint'] ||
            $source['fingerprint']!==$snapshot['fingerprint']) {
            throw new \DomainException('上游接口身份或启用状态已变化');
        }
        return [$snapshot,$host,$delivery];
    }
    /** Ownership is checked before reading/decrypting any proxy credentials. */
    public function customer($hostId,$clientId,$reveal=false)
    {
        if ((int)$clientId<=0) { throw new \DomainException('请先登录'); }
        $host=Db::name('host')->where('id',$hostId)->where('client_id',$clientId)->where('is_delete',0)->find();
        $s=$this->snapshot($hostId);
        if (!$host || (int)$s['client_id']!==(int)$clientId || (int)$host['product_id']!==(int)$s['product_id'] || (int)$host['server_id']!==(int)$s['server_id']) { throw new \DomainException('无权访问该产品'); }
        $op=$this->table('operation')->where('host_id',$hostId)->find();
        $state=$op ? $op['state'] : 'waiting_payment';
        $product=Db::name('product')->where('id',$s['product_id'])->find();
        $result=['host_id'=>(int)$hostId,'state'=>$state,'credentials_available'=>false,'credentials_reset_available'=>false,
            'product_name'=>$product ? $product['name'] : '', 'host_status'=>$host['status'],
            'order_id'=>(int)$host['order_id'],'billing_cycle'=>$host['billing_cycle_name'],
            'created_at'=>(int)$host['create_time']];
        if ($state==='manual_review') {
            $result['review_message']=($op['last_code']==='AUTORENEW_UNVERIFIED') ? '上游自动续费状态未明确，等待管理员核实；请勿重复购买。' : '上游结果或本地状态需要管理员核实；请勿重复购买。';
        }
        if ($state!=='delivered') { return $result; }
        $d=$this->table('delivery')->where('host_id',$hostId)->find();
        if (!$d) { throw new \DomainException('交付记录需核实'); }
        if ($host['status']==='Pending') { $result['state']='local_review'; }
        $result['ip']=$d['ip']; $result['port']=(int)$d['port'];
        // Customer-visible expiry is the native IDCsmart entitlement. Delivery
        // expiry remains the last upstream-confirmed value for fulfillment and
        // expiry-anomaly checks; native renewal may legitimately extend due_time
        // before the asynchronous upstream renewal has been confirmed.
        $result['expires_at']=(int)$host['due_time']>0 ? (int)$host['due_time'] : (int)$d['expires_at'];
        $exception=$this->table('recovery')->where('host_id',$hostId)->where('sandbox_missing_autorenew',1)->whereIn('outcome',['claimed','delivered'])->find();
        if ($exception) { $result['notice']='沙箱测试订单：自动续费字段未返回，状态仍未知；已按本次测试授权交付，不代表已关闭自动续费。'; }
        $pendingReset=$this->pendingCredentialReset($hostId);
        $result['credentials_reconcile_required']=!empty($pendingReset);
        $result['credentials_available']=$host['status']==='Active' && (int)$result['expires_at']>$this->now();
        $result['credentials_reset_available']=$result['credentials_available'] && !$pendingReset;
        $lastReset=$this->table('recovery')->where('host_id',$hostId)
            ->where('previous_code','CREDENTIAL_RESET')->order('id','desc')->value('created_at');
        if ($lastReset) { $result['credentials_reset_at']=(int)$lastReset; }
        if ($reveal) {
            if (!$result['credentials_available']) { throw new \DomainException('当前状态不能读取连接凭证'); }
            if ($pendingReset) { throw new \DomainException('连接信息待确认，请先重新读取'); }
            $result['credentials']=$this->vault->open($d['credentials'],$this->context($hostId,$d['server_id'],$d['proxy_id']));
        }
        return $result;
    }
}
