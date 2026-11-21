<?php
namespace server\ipipd\logic;
use think\facade\Db;
use server\ipipd\lib\ProductGroup;
use server\ipipd\lib\PurchaseApi;
use server\ipipd\lib\RenewalGateway;
use server\ipipd\lib\RenewalRules;

/** One durable operation per native renewal bill. No financial state is trusted from the browser. */
class RenewalService
{
    private $factory,$clock,$billCreator;
    public function __construct(callable $factory,callable $clock=null,callable $billCreator=null)
    {
        $this->factory=$factory; $this->clock=$clock ?: function(){return time();};
        $this->billCreator=$billCreator ?: function($param){return (new \app\common\model\OrderModel())->createOrderBase($param);};
    }
    private function now(){return (int)call_user_func($this->clock);}
    private function table(){return Db::name('module_ipipd_renewal');}
    private function context($hostId,$clientId,$lock=false,$requireOperational=true,$allowNativeExtension=false)
    {
        if ($clientId<=0 || $hostId<=0) throw new \DomainException('请登录并选择本人的产品');
        $h=Db::name('host')->where('id',$hostId)->where('client_id',$clientId)->lock($lock)->find();
        $s=Db::name('module_ipipd_snapshot')->where('host_id',$hostId)->find();
        $d=Db::name('module_ipipd_delivery')->where('host_id',$hostId)->find();
        $op=Db::name('module_ipipd_operation')->where('host_id',$hostId)->find();
        if (!$h || !$s || !$d || !$op || $op['state']!=='delivered' || $h['status']!=='Active' || (int)$h['is_delete']!==0 ||
            (int)$h['is_sub']!==0 || (int)$h['is_ontrial']!==0 || (int)$h['client_id']!==(int)$s['client_id'] ||
            (int)$h['product_id']!==(int)$s['product_id'] || (int)$h['server_id']!==(int)$s['server_id'] || (int)$h['order_id']!==(int)$s['order_id'] ||
            (int)$d['server_id']!==(int)$s['server_id'] ||
            (!$allowNativeExtension && (int)$h['due_time']!==(int)$d['expires_at'])) throw new \DomainException('产品归属、交付或本地有效期需核实');
        $original=Db::name('order')->where('id',$s['order_id'])->find();
        if (!$original || $original['status']!=='Paid' || $original['refund_amount']!=='0.00' || (int)$original['is_refund']!==0 ||
            (int)$original['is_recycle']!==0 || (int)$original['client_id']!==$clientId) throw new \DomainException('原购买账单需核实');
        $p=Db::name('product')->where('id',$s['product_id'])->find();
        $server=Db::name('server')->where('id',$s['server_id'])->find();
        if (!$p || $p['type']!=='server' || (int)$p['rel_id']!==(int)$s['server_id'] || (int)$p['auto_setup']!==0 || (int)$p['natural_month_prepaid']!==0 ||
            !$server || $server['module']!=='ipipd' ||
            ($requireOperational && ((int)$server['status']!==1 || (int)$server['upstream_use']!==0)) ||
            hash('sha256',rtrim($server['url'],'/')."\n".$server['username'])!==$s['fingerprint']) throw new \DomainException('商品或上游接口已变化');
        $snapshot=json_decode($s['payload'],true);
        if (!is_array($snapshot)) throw new \DomainException('原购买快照无效');
        return [$h,$s,$d,$snapshot];
    }
    public function quote($hostId,$clientId,$days)
    {
        $hostId=(int)$hostId; $clientId=(int)$clientId;
        if (!in_array($days,[30,60,90],true)) throw new \DomainException('仅支持 30/60/90 天');
        list($h,$s,$d,$original)=$this->context($hostId,$clientId);
        if ((int)$d['expires_at']<=$this->now()) throw new \DomainException('首版仅支持到期前手动续费，请联系管理员处理已过期产品');
        $product=Db::name('product')->where('id',$s['product_id'])->find();
        if (!$product) throw new \DomainException('商品不存在');
        $mapping=Db::name('module_ipipd_product')->where('product_id',$s['product_id'])->where('server_id',$s['server_id'])->find();
        if (!$mapping) throw new \DomainException('缺少商品资源映射');
        $pricing=ProductPricing::quoteMapped($product,$mapping,$days);
        $mappingResource=json_decode($mapping['resource'],true);
        if (!is_array($mappingResource)) throw new \DomainException('商品资源映射无效');
        $variantKey=is_string($original['variant_key'] ?? null) ? $original['variant_key'] : '';
        $price=$pricing['price'];
        if ($variantKey!=='' && ProductGroup::isGrouped($mappingResource)) {
            $price=ProductGroup::salePriceForVariant($mappingResource,$variantKey,$price);
        }
        $cost=PurchasePricePolicy::costForOrder($mapping,$days,$price,$variantKey);
        $expected=(int)$d['expires_at']+$days*86400;
        if ($expected>2147483647) throw new \DomainException('到期时间超出系统支持范围');
        return ['host_id'=>$hostId,'client_id'=>$clientId,'product_id'=>(int)$s['product_id'],'server_id'=>(int)$s['server_id'],
            'fingerprint'=>$s['fingerprint'],'proxy_id'=>$d['proxy_id'],'resource'=>$original['resource'],'currency'=>$original['currency'],
            'days'=>$days,'price'=>$price,'before_expiry'=>(int)$d['expires_at'],'expected_expiry'=>$expected,'ip'=>$d['ip'],'port'=>(int)$d['port'],
            'upstream_cost'=>$cost,'minimum_net'=>PurchasePricePolicy::minimumNet($cost),
            'pricing_policy'=>PurchasePricePolicy::VERSION,'field_policy'=>RenewalRules::FIELD_POLICY];
    }
    private function gateway(array $s)
    {
        $g=call_user_func($this->factory,$s['server_id']);
        if (!$g instanceof RenewalGateway || $g->fingerprint()!==$s['fingerprint']) throw new \DomainException('续费接口身份不匹配');
        return $g;
    }
    private function present(array $r)
    {
        $s=json_decode($r['payload'],true);
        return ['id'=>(int)$r['id'],'host_id'=>(int)$r['host_id'],'order_id'=>(int)$r['order_id'],'days'=>$s['days'],'price'=>$s['price'],
            'currency'=>$s['currency'],'state'=>$r['state'],'last_code'=>$r['last_code'],'before_expiry'=>$s['before_expiry'],
            'expected_expiry'=>$s['expected_expiry'],'confirmed_expiry'=>$r['state']==='delivered'?$s['expected_expiry']:null];
    }
    public function history($hostId,$clientId)
    {
        $h=Db::name('host')->where('id',$hostId)->where('client_id',$clientId)->where('is_delete',0)->find();
        if (!$h || $clientId<=0) throw new \DomainException('无权访问该产品');
        return array_map(function($r){return $this->present($r);},$this->table()->where('host_id',$hostId)->where('client_id',$clientId)->order('id','desc')->limit(20)->select()->toArray());
    }
    public function latest($id)
    {
        $r=$this->table()->where('id',(int)$id)->find();
        if(!$r)throw new \DomainException('续费任务不存在');
        return $this->present($r);
    }
    private function nativeOrderItem($hostId,$orderId=0)
    {
        $query=Db::name('order_item')->alias('i')->join('order o','o.id=i.order_id')
            ->where('i.host_id',(int)$hostId)->where('i.type','renew')->where('o.status','Paid')
            ->where('o.is_recycle',0)->field('i.*');
        if($orderId>0)$query->where('i.order_id',(int)$orderId);
        $item=$query->order('i.id','desc')->find();
        if(!$item)throw new \DomainException('未找到已付款的 IDCsmart 原生续费订单');
        return $item;
    }
    /**
     * Adopt a paid IDCsmart native renewal into the durable IPIPD worker.
     * Native renewal already owns billing and local due-time presentation; the
     * module only performs the upstream operation and reconciles delivery.
     */
    public function adoptNative($hostId,$orderId=0)
    {
        $hostId=(int)$hostId; $orderId=(int)$orderId;
        $item=$this->nativeOrderItem($hostId,$orderId);
        $existing=$this->table()->where('item_id',$item['id'])->find();
        if($existing)return $this->present($existing);
        return Db::transaction(function()use($hostId,$item){
            $existing=$this->table()->where('item_id',$item['id'])->lock(true)->find();
            if($existing)return $this->present($existing);
            $clientId=(int)$item['client_id'];
            list($h,$snapshotRow,$delivery,$original)=$this->context($hostId,$clientId,true,true,true);
            $native=Db::name('addon_idcsmart_renew')->where('id',(int)$item['rel_id'])
                ->where('host_id',$hostId)->where('status','Completed')->find();
            if(!$native)throw new \DomainException('IDCsmart 原生续费记录尚未完成');
            $duration=(int)($native['new_billing_cycle_time'] ?? 0);
            if($duration<=0 || $duration%86400!==0)throw new \DomainException('原生续费周期无法识别');
            $days=intdiv($duration,86400);
            if(!in_array($days,[30,60,90],true))throw new \DomainException('上游仅支持 30/60/90 天续费');
            $price=PurchasePricePolicy::amount($item['amount'] ?? null);
            $before=(int)$delivery['expires_at'];
            $expected=(int)$h['due_time'];
            if($before<=0 || $expected<=$before)throw new \DomainException('原生续费后的本地到期时间异常');
            $mapping=Db::name('module_ipipd_product')->where('product_id',(int)$snapshotRow['product_id'])
                ->where('server_id',(int)$snapshotRow['server_id'])->find();
            if(!$mapping)throw new \DomainException('缺少商品资源映射');
            $mappingResource=json_decode($mapping['resource'],true);
            if(!is_array($mappingResource))throw new \DomainException('商品资源映射无效');
            $variantKey=is_string($original['variant_key'] ?? null) ? $original['variant_key'] : '';
            $cost=PurchasePricePolicy::costForOrder($mapping,$days,$price,$variantKey);
            $currency=(string)configuration('currency_code');
            if($currency==='')throw new \DomainException('网站结算币种未配置');
            $raw=random_bytes(16);$raw[6]=chr((ord($raw[6])&0x0f)|0x40);$raw[8]=chr((ord($raw[8])&0x3f)|0x80);
            $requestKey=vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($raw),4));
            $snapshot=[
                'native_order'=>true,'native_renew_id'=>(int)$native['id'],
                'host_id'=>$hostId,'client_id'=>$clientId,'product_id'=>(int)$snapshotRow['product_id'],
                'server_id'=>(int)$snapshotRow['server_id'],'fingerprint'=>$snapshotRow['fingerprint'],
                'proxy_id'=>$delivery['proxy_id'],'resource'=>$original['resource'],'currency'=>$currency,
                'days'=>$days,'price'=>$price,'before_expiry'=>$before,'expected_expiry'=>$expected,
                'ip'=>$delivery['ip'],'port'=>(int)$delivery['port'],'upstream_cost'=>$cost,
                'minimum_net'=>PurchasePricePolicy::minimumNet($cost),
                'pricing_policy'=>PurchasePricePolicy::VERSION,'field_policy'=>RenewalRules::FIELD_POLICY
            ];
            $now=$this->now();
            $id=$this->table()->insertGetId([
                'host_id'=>$hostId,'client_id'=>$clientId,'order_id'=>(int)$item['order_id'],'item_id'=>(int)$item['id'],
                'request_key'=>$requestKey,'payload'=>json_encode($snapshot),'external_no'=>'I2N'.bin2hex(random_bytes(16)),
                'state'=>'ready','attempts'=>0,'polls'=>0,'notice_state'=>'native','next_at'=>$now,
                'create_time'=>$now,'update_time'=>$now
            ]);
            return $this->present($this->table()->where('id',$id)->find());
        });
    }
    public function create($hostId,$clientId,$days,$key,$expectedPrice)
    {
        $hostId=(int)$hostId; $clientId=(int)$clientId;
        if (!is_string($key) || !preg_match('/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$key)) throw new \DomainException('缺少稳定的续费请求标识');
        $previous=$this->table()->where('client_id',$clientId)->where('request_key',$key)->find();
        if ($previous) {
            $s=json_decode($previous['payload'],true);
            if ((int)$previous['host_id']!==$hostId || $s['days']!==$days || $s['price']!==$expectedPrice) throw new \DomainException('同一请求标识不能用于不同续费');
            $this->history($hostId,$clientId); return $this->present($previous);
        }
        $s=$this->quote($hostId,$clientId,$days);
        if (!is_string($expectedPrice) || $expectedPrice!==$s['price']) throw new \DomainException('续费价格已变化，请重新报价');
        // Upstream status, balance, maintenance and write gates are fulfillment
        // concerns. They must not prevent a valid local renewal bill from being
        // created or paid. Preflight runs in step() after payment.
        return Db::transaction(function()use($hostId,$clientId,$days,$key,$s){
            $this->context($hostId,$clientId,true);
            if ($this->quote($hostId,$clientId,$days)!==$s) throw new \DomainException('续费报价或产品状态已变化');
            $previous=$this->table()->where('client_id',$clientId)->where('request_key',$key)->find();
            if ($previous) {
                $prior=json_decode($previous['payload'],true);
                if ((int)$previous['host_id']!==$hostId || $prior['days']!==$days || $prior['price']!==$s['price']) throw new \DomainException('续费请求标识冲突');
                return $this->present($previous);
            }
            $open=$this->table()->where('host_id',$hostId)->whereNotIn('state',['delivered','cancelled'])->lock(true)->find();
            if ($open) {
                $bill=Db::name('order')->where('id',$open['order_id'])->find();
                if ($open['state']==='unpaid' && (int)$open['attempts']===0 && $bill && ($bill['status']==='Cancelled' || (int)$bill['is_recycle']===1)) {
                    $this->table()->where('id',$open['id'])->update(['state'=>'cancelled','update_time'=>$this->now()]);
                } else {
                    $old=json_decode($open['payload'],true);
                    if ($open['state']==='unpaid' && $old['days']===$days && $old['price']===$s['price']) return $this->present($open);
                    throw new \DomainException('该产品已有未完成或待核实续费，请先处理原账单');
                }
            }
            $id=$this->table()->insertGetId(['host_id'=>$hostId,'client_id'=>$clientId,'request_key'=>$key,'payload'=>json_encode($s),
                'external_no'=>'I2R'.bin2hex(random_bytes(16)),'create_time'=>$this->now(),'update_time'=>$this->now()]);
            $bill=(int)call_user_func($this->billCreator,['type'=>'renew','client_id'=>$clientId,'amount'=>$s['price'],'status'=>'Unpaid','credit'=>0,
                'items'=>[['type'=>'ipipd_renew','host_id'=>$hostId,'product_id'=>$s['product_id'],'rel_id'=>$id,'amount'=>$s['price'],
                    'description'=>'IPIPD 手动续费 '.$days.' 天（上游确认后生效）']]]);
            $item=Db::name('order_item')->where('order_id',$bill)->where('type','ipipd_renew')->where('rel_id',$id)->find();
            if (!$item) throw new \DomainException('原生续费账单创建未确认');
            $this->table()->where('id',$id)->update(['order_id'=>$bill,'item_id'=>$item['id']]);
            $r=$this->table()->where('id',$id)->find(); $this->authority($r,false);
            return $this->present($r);
        });
    }
    private function authority(array $r,$paid)
    {
        $s=json_decode($r['payload'],true);
        $o=Db::name('order')->where('id',$r['order_id'])->lock(true)->find();
        $native=!empty($s['native_order']);
        if (!is_array($s) || !$o || $o['status']!==($paid?'Paid':'Unpaid') || (int)$o['client_id']!==$s['client_id'] ||
            bccomp($o['amount'],'0.00',2)<=0 || $o['refund_amount']!=='0.00' || (int)$o['is_refund']!==0 || (int)$o['is_recycle']!==0 ||
            ($paid && $o['amount_unpaid']!=='0.00') || (!$paid && bcadd($o['credit'],$o['amount_unpaid'],2)!==$o['amount'])) throw new \DomainException('续费账单付款、金额或退款状态不匹配');
        if (!$native) {
            $mapping=Db::name('module_ipipd_product')->where('product_id',$s['product_id'])->where('server_id',$s['server_id'])->find();
            if (!$mapping) throw new \DomainException('缺少商品资源映射');
            $minimum=PurchasePricePolicy::minimumForSnapshot($s,$mapping,(int)$s['days'],$s['price']);
        }
        $items=Db::name('order_item')->where('order_id',$r['order_id'])->lock(true)->select()->toArray();
        $total='0.00'; $base=[]; $adjustments='0.00';
        foreach($items as $item){
            $amount=PurchasePricePolicy::amount($item['amount'] ?? null);
            $total=bcadd($total,$amount,2);
            $sameHost=(int)$item['host_id']===(int)$s['host_id'];
            if($native && $sameHost && $item['type']==='renew' && (int)$item['id']===(int)$r['item_id']){
                $base[]=$item;
            }elseif($sameHost && !$native && $item['type']==='ipipd_renew'){
                $base[]=$item;
            }elseif($sameHost && PurchasePricePolicy::isAdjustmentType($item['type'])){
                if((int)$item['client_id']!==(int)$s['client_id'] ||
                    ((int)$item['product_id']!==0 && (int)$item['product_id']!==(int)$s['product_id'])){
                    throw new \DomainException('续费优惠子项归属异常');
                }
                $adjustments=bcadd($adjustments,$amount,2);
            }elseif($sameHost && bccomp($amount,'0.00',2)<0){
                throw new \DomainException('续费账单包含无法核验的负数子项');
            }elseif((int)$item['host_id']===0 && bccomp($amount,'0.00',2)<0){
                throw new \DomainException('续费账单包含未关联产品的优惠子项');
            }
        }
        $expectedRel=$native?(int)$s['native_renew_id']:(int)$r['id'];
        if(bccomp($total,$o['amount'],2)!==0 || count($base)!==1 ||
            (int)$base[0]['id']!==(int)$r['item_id'] || (int)$base[0]['rel_id']!==$expectedRel ||
            (int)$base[0]['client_id']!==$s['client_id'] || (int)$base[0]['product_id']!==$s['product_id'] ||
            $base[0]['amount']!==$s['price']) throw new \DomainException('续费子项不匹配');
        if(!$native){
            $net=bcadd($base[0]['amount'],$adjustments,2);
            if(bccomp($net,$minimum,2)<0) throw new \DomainException('续费优惠后实付金额低于采购成本及最低利润，禁止自动续费');
        }
        list($h,$original,$d)=$this->context($s['host_id'],$s['client_id'],true,false,$native);
        if ($original['fingerprint']!==$s['fingerprint'] || $d['proxy_id']!==$s['proxy_id'] ||
            (int)$d['expires_at']!==$s['before_expiry'] ||
            ($native && (int)$h['due_time']!==$s['expected_expiry']) ||
            (!$native && (int)$d['expires_at']!==(int)$h['due_time'])) throw new \DomainException('续费实例或有效期已变化');
        return $s;
    }
    public function beforePay($orderId,$currency=null)
    {
        $r=$this->table()->where('order_id',$orderId)->find();
        if (!$r) throw new \DomainException('缺少续费快照');
        $s=Db::transaction(function()use($r){if($r['state']!=='unpaid')throw new \DomainException('续费已进入其他流程');return $this->authority($r,false);});
        if($currency!==null && $s['currency']!==$currency)throw new \DomainException('网站币种与续费快照不一致');
        if ($s['before_expiry']<=$this->now()) throw new \DomainException('原有效期已过，请勿支付原续费账单');
        // Payment validates financial authority only. Upstream availability and
        // write gates are checked by the post-payment renewal worker.
    }
    public function paid($orderId)
    {
        Db::transaction(function()use($orderId){
            $r=$this->table()->where('order_id',$orderId)->find(); if(!$r)return;
            // Already accepted operations are never reset by payment-hook replay.
            if($r['state']!=='unpaid')return;
            if(Db::name('order')->where('id',$orderId)->value('status')!=='Paid')return;
            try{$this->authority($r,true);}catch(\Throwable $e){$this->table()->where('id',$r['id'])->where('state','unpaid')->update(['state'=>'manual_review','last_code'=>'PAID_BILL_CONFLICT','update_time'=>$this->now()]);return;}
            $this->table()->where('id',$r['id'])->where('state','unpaid')->update(['state'=>'ready','next_at'=>$this->now(),'update_time'=>$this->now()]);
        });
    }
    private function fenced($id,$token){return $this->table()->where('id',$id)->where('lease_token',$token)->whereIn('state',['submitting','processing','uncertain']);}
    private function finish($id,$token,$state,$code,$extra=[])
    {
        return $this->fenced($id,$token)->update(array_merge(['state'=>$state,'last_code'=>$code,'lease_until'=>0,'update_time'=>$this->now()],$extra));
    }
    public function step($id,$force=false)
    {
        $r=$this->table()->where('id',$id)->find();
        if(!$r || !in_array($r['state'],['ready','submitting','processing','uncertain'],true) ||
            (int)$r['lease_until']>$this->now() || (!$force && (int)$r['next_at']>$this->now()))return;
        $s=json_decode($r['payload'],true); $token=bin2hex(random_bytes(16));
        try {$g=$this->gateway($s);} catch(\Throwable $e){$this->table()->where('id',$id)->where('state',$r['state'])->update(['last_code'=>'SOURCE_UNAVAILABLE','next_at'=>$this->now()+300]);return;}
        if($r['state']==='ready') {
            if(!$g->canSubmit())return;
            try {
                if($s['before_expiry']<=$this->now())throw new \DomainException('expired');
                $g->preflight($s);
            } catch(\UnexpectedValueException $e) {
                $this->table()->where('id',$id)->where('state','ready')->where('attempts',0)->update([
                    'state'=>'manual_review','last_code'=>'UPSTREAM_POLICY_CONFLICT','update_time'=>$this->now()]);
                return;
            } catch(\Throwable $e) {
                // Outage, timeout or temporary account lookup failure keeps the
                // paid intent ready for the next worker/native Open retry.
                $this->table()->where('id',$id)->where('state','ready')->where('attempts',0)->update([
                    'last_code'=>'SOURCE_CHECK_PENDING','next_at'=>$this->now()+300,'update_time'=>$this->now()]);
                return;
            }
            try {
                $claimed=Db::transaction(function()use($r,$id,$token){$this->authority($r,true);return $this->table()->where('id',$id)->where('state','ready')->where('attempts',0)->update([
                    'state'=>'submitting','attempts'=>1,'lease_token'=>$token,'lease_until'=>$this->now()+120,'submitted_at'=>$this->now(),'next_at'=>$this->now()+120,'update_time'=>$this->now()])===1;});
            } catch(\Throwable $e) {
                $this->table()->where('id',$id)->where('state','ready')->where('attempts',0)->update([
                    'state'=>'manual_review','last_code'=>'AUTHORITY_REJECTED','update_time'=>$this->now()]);
                return;
            }
            if(!$claimed)return;
            try {$number=PurchaseApi::identifier($g->renew($s,$r['external_no']));$this->finish($id,$token,'processing','ACCEPTED',['upstream_no'=>$number,'next_at'=>$this->now()+60]);}
            catch(\Throwable $e){$this->finish($id,$token,'uncertain','SUBMIT_UNKNOWN',['next_at'=>$this->now()+60]);}
            return;
        }
        $claimed=$this->table()->where('id',$id)->whereIn('state',['submitting','processing','uncertain'])->where('lease_until','<=',$this->now())
            ->update(['lease_token'=>$token,'lease_until'=>$this->now()+120])===1;
        if(!$claimed)return;
        try {
            $result=$g->lookupRenewal($s,$r['external_no'],$r['upstream_no']);
            $state=RenewalRules::outcome($s,$result,$r['external_no'],$r['upstream_no']);
            if($result!==null)$this->fenced($id,$token)->update(['upstream_no'=>PurchaseApi::identifier($result['order']['orderNo'])]);
            if($state==='delivered') {
                Db::transaction(function()use($r,$s,$id,$token){
                    $this->authority($r,true);
                    if(!$this->fenced($id,$token)->lock(true)->find())return;
                    if($s['expected_expiry']<=$this->now())throw new \DomainException('expired result');
                    Db::name('module_ipipd_delivery')->where('host_id',$s['host_id'])->where('proxy_id',$s['proxy_id'])->update(['expires_at'=>$s['expected_expiry']]);
                    // Do not overwrite native identifier, state, credentials, billing cycle or renewal price.
                    Db::name('host')->where('id',$s['host_id'])->update(['due_time'=>$s['expected_expiry'],'update_time'=>$this->now()]);
                    $this->finish($id,$token,'delivered','RENEWED',['notice_state'=>!empty($s['native_order'])?'native':'pending']);
                });
            } elseif($state==='failed_confirmed') {$this->finish($id,$token,$state,'UPSTREAM_FAILED');}
            else {$this->wait($r,$token,$state);}
        } catch(\UnexpectedValueException $e) {$this->finish($id,$token,'manual_review','RESPONSE_CONFLICT');}
        catch(\Throwable $e) {$this->wait($r,$token,'uncertain');}
    }
    private function wait(array $r,$token,$state)
    {
        $polls=(int)$r['polls']+1;
        if($polls>=48 || $this->now()-(int)$r['submitted_at']>=86400) {$this->finish($r['id'],$token,'manual_review','RECONCILIATION_LIMIT',['polls'=>$polls]);return;}
        $this->finish($r['id'],$token,$state,'AWAITING_CONFIRMATION',['polls'=>$polls,'next_at'=>$this->now()+min(1800,60*(2**min($polls,5)))]);
    }
    public function tick()
    {
        foreach($this->table()->alias('r')->join('order o','o.id=r.order_id')->where('r.state','unpaid')->where('o.status','Paid')->order('r.id')->limit(20)->column('r.order_id') as $orderId) {
            if(Db::name('order')->where('id',$orderId)->value('status')==='Paid') {try{$this->paid($orderId);}catch(\Throwable $e){/* Holds safely; no new order. */}}
        }
        $ids=$this->table()->whereIn('state',['ready','submitting','processing','uncertain'])->where('next_at','<=',$this->now())->where('lease_until','<=',$this->now())->order('next_at')->limit(5)->column('id');
        $start=microtime(true);foreach($ids as $id){if(microtime(true)-$start>40)break;try{$this->step($id);}catch(\Throwable $e){error_log('IPIPD renewal worker requires local review');}}
    }
}
