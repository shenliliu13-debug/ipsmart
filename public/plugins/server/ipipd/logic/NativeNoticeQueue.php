<?php
namespace server\ipipd\logic;
use app\common\logic\SystemNoticeLogic;
use app\common\model\TaskWaitModel;
use think\facade\Db;

/** Email/SMS queue adapter only. Never executes a worker or passes proxy secrets to templates. */
class NativeNoticeQueue extends SystemNoticeLogic
{
    public function enqueue()
    {
        // Independent notice queue has a different receipt contract, not yet accepted locally.
        if ((int)configuration('notice_independent_task_enabled')===1) { throw new \DomainException('独立通知队列尚未验收'); }
        return Db::transaction(function () {
            $user=$this->getSendUser();
            $settings=$this->getNoticeSetting(['name'=>$this->name,'host_id'=>$this->taskData['host_id'] ?? 0]);
            $channels=[];
            if ($this->emailEnable($settings)==1 && $user['receive_email']==1 && !empty($this->emailData)) { $channels['email']=$this->emailData; }
            if ($this->smsEnable($settings,$user['phone_code'])==1 && $user['receive_sms']==1 && !empty($this->smsData)) { $channels['sms']=$this->smsData; }
            $queued=0;
            foreach ($channels as $type=>$param) {
                $clientId=(int)($this->taskData['client_id'] ?? 0);
                if ($clientId<=0) { throw new \DomainException('缺少通知客户'); }
                // Respect the actual native user opt-out; a skipped channel is not a failed send.
                if (!client_notice(['type'=>$type,'client_id'=>$clientId])) { continue; }
                $param['type']=$type; $param['client_id']=$clientId; $param['rel_id']=(int)$this->taskData['host_id'];
                $before=(int)Db::name('task_wait')->max('id');
                $result=(new TaskWaitModel())->createTaskWait($param);
                if (($result['status'] ?? 0)!==200) { throw new \RuntimeException('原生通知入队未确认'); }
                $receipt=Db::name('task_wait')->where('id','>',$before)->where('type',$type)->where('rel_id',$param['rel_id'])->where('status','Wait')->select()->toArray();
                if (count($receipt)!==1 || (int)$receipt[0]['task_id']<=0 ||
                    !Db::name('task')->where('id',$receipt[0]['task_id'])->where('type',$type)->where('rel_id',$param['rel_id'])->find()) {
                    throw new \RuntimeException('原生通知队列收据不完整');
                }
                $queued++;
            }
            return $queued>0 ? 'queued' : 'skipped';
        });
    }
    public static function send(array $event)
    {
        $notice=new self(['name'=>'host_active','email_description'=>'IPIPD 产品已交付通知','sms_description'=>'IPIPD 产品已交付通知',
            'task_data'=>['host_id'=>(int)$event['host_id'],'client_id'=>(int)$event['client_id']]]);
        return $notice->enqueue();
    }
    public static function sendRenewal(array $event)
    {
        $notice=new self(['name'=>'host_renew','email_description'=>'IPIPD 手动续费已确认','sms_description'=>'IPIPD 手动续费已确认',
            'task_data'=>['host_id'=>(int)$event['host_id'],'client_id'=>(int)$event['client_id'],'order_id'=>(int)$event['order_id']]]);
        return $notice->enqueue();
    }
}
