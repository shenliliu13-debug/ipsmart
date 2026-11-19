<?php
// Test-only upstream/auth/render boundary. Production Runtime/Service/controller stay unchanged.
namespace server\ipipd\logic {
    function aes_password_decode($value){return 'fixture-only';}
}
namespace server\ipipd\controller\admin {
    function get_admin_id(){return 1;}
    function json($data,$status=200,$headers=[]){return $data;}
}
namespace server\ipipd\lib {
    class PurchaseApi implements PurchaseGateway {
        private $fingerprint,$writes;
        public function __construct($url,$app,$secret,$writes=false){
            if(getenv('IPIPD_SCHEDULER_FIXTURE')!=='1'||$url!=='https://api-sandbox.ipipd.com'||$app!=='scheduler-fixture')throw new \RuntimeException('fixture scope');
            $this->fingerprint=hash('sha256',$url."\n".$app);$this->writes=$writes;
        }
        public static function identifier($s){if(!is_string($s)||!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$/D',$s))throw new \UnexpectedValueException('identifier');return $s;}
        public function fingerprint(){return $this->fingerprint;}
        public function canSubmit(){return $this->writes;}
        public function preflight(array $s){if($s['currency']!=='CNY'||$s['days']!==30)throw new \RuntimeException('invalid fixture');}
        public function create(array $s,$external){
            if(!$this->writes)throw new \RuntimeException('writes closed');
            $db=\think\facade\Db::class;
            $op=$db::name('module_ipipd_operation')->where('external_no',$external)->find();
            $kind=$db::name('scheduler_cases')->where('host_id',$op['host_id'])->value('kind');
            if($db::name('scheduler_upstream')->where('external_no',$external)->find()){
                $db::name('scheduler_upstream')->where('external_no',$external)->inc('calls')->update();throw new \RuntimeException('duplicate non-idempotent purchase');
            }
            $proxy='SCHED_PROXY_'.$op['host_id'];$number='SCHED_ORDER_'.$op['host_id'];$now=time();
            $instance=['proxyId'=>$proxy,'status'=>2,'countryCode'=>'USA','cityCode'=>'NYC','ispType'=>2,'ip'=>'192.0.2.42','port'=>1080,'username'=>'fixture','password'=>'fixture-only-password','activatedAt'=>(string)($now*1000),'expiresAt'=>(string)(($now+2592000)*1000)];
            if($kind==='conflict')$instance['autoRenew']=true;
            $result=['order'=>['externalOrderNo'=>$external,'orderNo'=>$number,'type'=>1,'status'=>3,'quantity'=>1,'days'=>30,'currency'=>'CNY','instances'=>[['proxyId'=>$proxy]]],'instance'=>$instance];
            $db::name('scheduler_upstream')->insert(['external_no'=>$external,'payload'=>json_encode($result),'calls'=>1]);
            if($kind==='crash')exit(73); // Upstream committed; process dies before local acknowledgement.
            if($kind==='lost')throw new \RuntimeException('response lost');
            return $number;
        }
        public function lookup(array $s,$external,$number){
            $row=\think\facade\Db::name('scheduler_upstream')->where('external_no',$external)->find();
            return $row?json_decode($row['payload'],true):null;
        }
        public function lookupByOrderNo(array $s,$number){
            foreach(\think\facade\Db::name('scheduler_upstream')->select()->toArray() as $row){
                $payload=json_decode($row['payload'],true);
                if(($payload['order']['orderNo']??null)===$number)return $payload;
            }
            return null;
        }
    }
}
