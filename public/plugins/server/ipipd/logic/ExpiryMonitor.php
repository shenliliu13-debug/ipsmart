<?php
namespace server\ipipd\logic;
use think\facade\Db;
use think\facade\Cache;
use server\ipipd\lib\ExpiryApi;
use server\ipipd\lib\ExpiryRules;

/** No business-table writes, scheduling, payment hooks, or fulfillment actions. */
class ExpiryMonitor
{
    private $factory,$readCache,$writeCache;
    public function __construct(callable $factory=null,callable $readCache=null,callable $writeCache=null)
    {
        $this->factory=$factory ?: function($s){return new ExpiryApi($s['url'],$s['username'],aes_password_decode($s['password']));};
        $this->readCache=$readCache ?: function($key){return Cache::get($key);};
        $this->writeCache=$writeCache ?: function($key,$value){Cache::set($key,$value,60);};
    }
    private function hosts()
    {
        return Db::name('host')->alias('h')->join('server v','v.id=h.server_id')->where('v.module','ipipd')
            ->whereIn('h.status',['Active','Suspended']);
    }
    private function upstreamName($api,$fingerprint,$serverId,$productId)
    {
        $mapping=Db::name('module_ipipd_product')->where('server_id',(int)$serverId)->where('product_id',(int)$productId)->field('resource')->find();
        if(!$mapping)return null;
        $resource=json_decode($mapping['resource'],true);
        if(!is_array($resource)||!is_string($resource['cityCode']??null))return null;
        $key='ipipd_expiry_locations_v2_'.hash('sha256',$fingerprint.'|'.$serverId);
        $entry=call_user_func($this->readCache,$key);
        if(!is_array($entry)||($entry['checked_at']??0)<=time()-60){
            try {
                $directory=\server\ipipd\lib\CatalogDirectory::locations($api->locations());$safe=['cities'=>[],'checked_at'=>time()];
                foreach($directory['cities'] as $city){
                    // Recursive parser supports country > province > city. Never replace missing names with codes.
                    if($city['name']===$city['code']||$city['country_name']===$city['country_code'])continue;
                    $safe['cities'][$city['code']]=['country_code'=>$city['country_code'],'name'=>$city['country_name'].'-'.$city['name']];
                }
                $entry=$safe;
            }catch(\Throwable $e){$entry=['cities'=>[],'checked_at'=>time()];}
            call_user_func($this->writeCache,$key,$entry);
        }
        $place=$entry['cities'][$resource['cityCode']]??null;
        return $place&&($place['country_code']??null)===($resource['countryCode']??null)?$place['name']:null;
    }
    public function inventory($after=0,$until=0)
    {
        // Freeze an upper bound for this manual scan so newly purchased hosts cannot make it endless.
        if (!$until) $until=(int)$this->hosts()->max('h.id');
        $ids=$this->hosts()->where('h.id','>',$after)->where('h.id','<=',$until)->order('h.id')->limit(51)->column('h.id');
        $more=count($ids)>50; $ids=array_slice($ids,0,50);
        return ['host_ids'=>array_map('intval',$ids),'next_after'=>$more?(int)end($ids):0,'until'=>$until,
            'total'=>(int)$this->hosts()->where('h.id','<=',$until)->count(),'tolerance_seconds'=>ExpiryRules::TOLERANCE];
    }
    public function check($id)
    {
        $h=$this->hosts()->where('h.id',$id)->field('h.id,h.client_id,h.product_id,h.server_id,h.name,h.due_time')->find();
        if (!$h) throw new \DomainException('产品不存在、非 IPIPD 产品或不在使用中／已暂停范围内');
        $s=Db::name('module_ipipd_snapshot')->where('host_id',$id)->field('client_id,product_id,server_id,fingerprint')->find();
        $d=Db::name('module_ipipd_delivery')->where('host_id',$id)->field('server_id,proxy_id,ip,port')->find();
        // Read the native bill status, even if its paid callback never reached the renewal worker.
        $pending=Db::name('module_ipipd_renewal')->alias('r')->join('order b','b.id=r.order_id')
            ->where('r.host_id',$id)->where('b.status','Paid')->where('r.state','<>','delivered')
            ->field('r.id,r.order_id,r.state,r.last_code')->order('r.id','desc')->select()->toArray();
        $local=['host_id'=>(int)$h['id'],'client_id'=>(int)$h['client_id'],'product_name'=>(string)Db::name('product')->where('id',$h['product_id'])->value('name'),
            'client_name'=>(string)Db::name('client')->where('id',$h['client_id'])->value('username'),'host_name'=>(string)$h['name'],
            'ip'=>(string)($d['ip']??''),'port'=>(int)($d['port']??0),'proxy_id'=>(string)($d['proxy_id']??''),'local_expiry'=>(int)$h['due_time']];
        $server=Db::name('server')->where('id',$h['server_id'])->find();
        $result=null; $error=''; $checked=time(); $cached=false;
        if (!$s || !$d || (int)$s['client_id']!==(int)$h['client_id'] || (int)$s['product_id']!==(int)$h['product_id'] ||
            (int)$s['server_id']!==(int)$h['server_id'] || (int)$d['server_id']!==(int)$h['server_id']) $error='BINDING_INVALID';
        else {
            try {
                if (!$server || $server['module']!=='ipipd' || (int)$server['status']!==1 || (int)$server['upstream_use']!==0) throw new \DomainException('disabled');
                $api=call_user_func($this->factory,$server);
                if ($api->fingerprint()!==$s['fingerprint']) { $error='BINDING_INVALID'; }
                else {
                    $key='ipipd_expiry_v1_'.hash('sha256',$s['fingerprint'].'|'.$h['server_id'].'|'.$d['proxy_id']);
                    $entry=call_user_func($this->readCache,$key);
                    if (is_array($entry) && ($entry['checked_at']??0)>time()-60) { $cached=true; }
                    else {
                        try {
                            $raw=$api->inspect($d['proxy_id']);
                            // Whitelist before caching: never store proxy passwords, usernames or raw API replies.
                            $safe=$raw===null ? null : array_intersect_key($raw,array_flip(['proxyId','ip','port','expiresAt']));
                            $entry=['instance'=>$safe,'error'=>'','checked_at'=>time()];
                        } catch (\Throwable $e) { $entry=['instance'=>null,'error'=>'QUERY_UNVERIFIED','checked_at'=>time()]; }
                        call_user_func($this->writeCache,$key,$entry);
                    }
                    $result=$entry['instance'];$error=$entry['error'];$checked=$entry['checked_at'];
                    $local['upstream_name']=$this->upstreamName($api,$s['fingerprint'],$h['server_id'],$h['product_id']);
                }
            } catch (\Throwable $e) { $error='QUERY_UNVERIFIED'; }
        }
        if(!isset($local['upstream_name']))$local['upstream_name']=null;
        return $local+ExpiryRules::evaluate($local,$result,$pending,$error)+[
            'pending_bills'=>$pending,'checked_at'=>$checked,'cached'=>$cached,'tolerance_seconds'=>ExpiryRules::TOLERANCE];
    }
}
