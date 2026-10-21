<?php
// auto_prepend_file for isolated CLI only: replace the upstream boundary, NOT scheduler/module logic.
namespace {
    if(PHP_SAPI!=='cli'||getenv('IPIPD_CRON_FIXTURE')!=='1')exit(2);
    require_once 'D:/ipipd-local-validation-runtime/cron-test-20260916/config.php';
    require_once 'D:/ipipd-local-validation-runtime/cron-test-20260916/vendor/autoload.php';
    require_once 'D:/ipipd-local-validation-runtime/cron-test-20260916/public/plugins/server/ipipd/lib/RenewalGateway.php';
    $_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_HOST']='127.0.0.1';$_SERVER['REQUEST_METHOD']='GET';$_SERVER['REQUEST_URI']='/';
    ini_set('display_errors','0');
}
namespace app\command {
    // No need to fetch FX from the internet to verify an IPIPD timer. Original Cron is unchanged.
    function getRate(){return [];}
}
namespace server\ipipd\lib {
    class RenewalApi implements RenewalGateway {
        private $identity,$writes;
        public function __construct($url,$app,$secret,$writes=false){$this->identity=hash('sha256',rtrim($url,'/')."\n".$app);$this->writes=$writes===true;}
        private function db(){if(DATABASE_NAME!=='ipipd_validation_20260916_130000_c0a001')throw new \RuntimeException('Not fixture');return \think\facade\Db::class;}
        public function fingerprint(){return $this->identity;}
        public function canSubmit(){return $this->writes;}
        public function preflight(array $s){$this->db();if($s['host_id']!==19||$s['days']!==30)throw new \RuntimeException('Fixture scope');}
        public function renew(array $s,$external){
            $db=$this->db();if(!$this->writes)throw new \RuntimeException('Closed');
            // Deliberately non-idempotent fake: any second write increments calls and fails.
            if($db::table('ipipd_cron_fake_orders')->where('external_no',$external)->find()){$db::table('ipipd_cron_fake_orders')->where('external_no',$external)->inc('calls')->update();throw new \RuntimeException('Duplicate write');}
            $result=['order'=>['orderNo'=>'CRON_FAKE_1','externalOrderNo'=>$external,'type'=>2,'quantity'=>1,'days'=>$s['days'],'currency'=>$s['currency'],'status'=>3,'instances'=>[['proxyId'=>$s['proxy_id']]]],
                'instance'=>['proxyId'=>$s['proxy_id'],'status'=>2,'ip'=>$s['ip'],'port'=>$s['port'],'countryCode'=>$s['resource']['countryCode'],'cityCode'=>$s['resource']['cityCode'],'expiresAt'=>(string)($s['expected_expiry']*1000)]];
            $db::table('ipipd_cron_fake_orders')->insert(['external_no'=>$external,'payload'=>json_encode($result),'created_at'=>time()]);
            // Simulate upstream committed and worker exited before receiving/persisting the response.
            exit(73);
        }
        public function lookupRenewal(array $s,$e,$n){$db=$this->db();$payload=$db::table('ipipd_cron_fake_orders')->where('external_no',$e)->value('payload');return $payload?json_decode($payload,true):null;}
    }
}
