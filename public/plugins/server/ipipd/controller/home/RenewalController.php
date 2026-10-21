<?php
namespace server\ipipd\controller\home;
use app\event\controller\BaseController;
use server\ipipd\logic\RenewalRuntime;
class RenewalController extends BaseController
{
    private function run($action)
    {
        $headers=['Cache-Control'=>'no-store, private','Pragma'=>'no-cache'];
        try {
            $id=$this->request->param('host_id');
            if(!is_scalar($id) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$id) || (int)$id>2147483647 || get_client_id()<=0)throw new \DomainException('无效产品或登录身份');
            if(!RenewalRuntime::enabled()) {
                if($action!=='history')throw new \DomainException('IPIPD 手动续费尚未开放');
                return json(['status'=>200,'data'=>['enabled'=>false,'items'=>[]]],200,$headers);
            }
            $service=RenewalRuntime::service(); $client=(int)get_client_id();
            if($action==='history')$data=['enabled'=>true,'can_bill'=>RenewalRuntime::writes(),'items'=>$service->history((int)$id,$client)];
            else {
                $body=$this->request->post(); $allowed=$action==='quote'?['days']:['days','request_key','expected_price'];
                if(array_diff(array_keys($body),$allowed))throw new \DomainException('不接受客户端金额、实例或上游编号覆盖');
                $days=$body['days']??null;
                if(!is_scalar($days) || !in_array((string)$days,['30','60','90'],true))throw new \DomainException('无效续费周期');
                $q=$service->quote((int)$id,$client,(int)$days);
                if($q['currency']!==configuration('currency_code'))throw new \DomainException('网站币种已变化，需核实续费价格');
                if($action==='quote')$data=array_intersect_key($q,array_flip(['host_id','days','price','currency','before_expiry','expected_expiry']));
                else $data=$service->create((int)$id,$client,(int)$days,$body['request_key']??null,$body['expected_price']??null);
            }
            return json(['status'=>200,'data'=>$data],200,$headers);
        }catch(\DomainException $e){return json(['status'=>400,'msg'=>$e->getMessage()],200,$headers);}
        catch(\UnexpectedValueException $e){return json(['status'=>400,'msg'=>'上游实例、到期时间或自动续费状态未通过校验，未生成账单。请联系管理员核实。'],200,$headers);}
        catch(\Throwable $e){return json(['status'=>400,'msg'=>'续费结果待核实，请刷新账单记录；不要重复付款。'],200,$headers);}
    }
    public function history(){return $this->run('history');}
    public function quote(){return $this->run('quote');}
    public function create(){return $this->run('create');}
}
