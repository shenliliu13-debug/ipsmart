<?php
namespace IpipdValidation;

// TEST PROTOTYPE ONLY: SQLite + fake upstream. Not an installable IDCsmart module.
class OperationPrototype {
    public $db;
    public function __construct($dsn = 'sqlite::memory:') {
        $this->db = new \PDO($dsn);
        $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->db->exec('PRAGMA busy_timeout=5000');
        $this->db->exec("CREATE TABLE IF NOT EXISTS bills (id INTEGER PRIMARY KEY, host INTEGER, client INTEGER, kind TEXT, paid INTEGER, days INTEGER);
            CREATE TABLE IF NOT EXISTS hosts (id INTEGER PRIMARY KEY, status TEXT, expiry INTEGER, proxy TEXT);
            CREATE TABLE IF NOT EXISTS ops (key TEXT PRIMARY KEY, bill INTEGER, host INTEGER, kind TEXT, days INTEGER,
                external TEXT UNIQUE, proxy TEXT, state TEXT, misses INTEGER DEFAULT 0);
            CREATE TABLE IF NOT EXISTS outbox (op TEXT PRIMARY KEY, event TEXT)");
    }
    public function query($sql, $args = []) {
        $stmt = $this->db->prepare($sql); $stmt->execute($args); return $stmt;
    }
    public function bill($id, $kind = 'create', $paid = 1, $host = 1, $client = 7) {
        $this->query('INSERT INTO bills VALUES (?, ?, ?, ?, ?, ?)', [$id,$host,$client,$kind,$paid,30]);
        $this->query('INSERT OR IGNORE INTO hosts VALUES (?, ?, ?, ?)', [$host,'Pending',0,'']);
    }
    public function enqueue($billId, $client) {
        $b = $this->query('SELECT * FROM bills WHERE id=? AND client=? AND paid=1',[$billId,$client])->fetch(\PDO::FETCH_ASSOC);
        if (!$b) { return null; }
        $host = $this->host($b['host']);
        if ($b['kind']==='renew' && !$host['proxy']) { return null; }
        $key = $b['kind']==='create' ? 'create:host:'.$b['host'] : 'renew:item:'.$billId;
        $external = 'validation-'.hash('sha256', $key);
        $this->query('INSERT OR IGNORE INTO ops (key,bill,host,kind,days,external,proxy,state) VALUES (?,?,?,?,?,?,?,?)',
            [$key,$billId,$b['host'],$b['kind'],$b['days'],$external,$host['proxy'],'ready']);
        return $key;
    }
    public function get($key) { return $this->query('SELECT * FROM ops WHERE key=?',[$key])->fetch(\PDO::FETCH_ASSOC); }
    public function host($id=1) { return $this->query('SELECT * FROM hosts WHERE id=?',[$id])->fetch(\PDO::FETCH_ASSOC); }
    public function countEvents() { return (int)$this->query('SELECT COUNT(*) FROM outbox')->fetchColumn(); }
    public function claim($key) {
        // Persist before any external side effect. An interrupted claim is NOT reset to ready.
        return $this->query("UPDATE ops SET state='submitting' WHERE key=? AND state='ready'",[$key])->rowCount()===1;
    }
    public function submit($key, FakeUpstream $upstream, $loseReply=false) {
        if (!$this->claim($key)) { return false; }
        $upstream->create($this->get($key));
        $this->query('UPDATE ops SET state=? WHERE key=? AND state=?',[$loseReply?'uncertain':'processing',$key,'submitting']);
        return true;
    }
    public function reconcile($key, FakeUpstream $upstream) {
        $op = $this->get($key);
        if (!$op || in_array($op['state'],['ready','failed_confirmed','manual_review'],true)) { return; }
        if ($op['state']==='delivered') {
            // Only repairing a Pending projection; never un-suspend a resource from stale evidence.
            if ($op['kind']==='create') {
                $this->query("UPDATE hosts SET status='Active' WHERE id=? AND status='Pending' AND proxy<>''",[$op['host']]);
            }
            return;
        }
        // A callback is merely a lookup trigger. No callback status/expiry is trusted.
        $result = $upstream->lookup($op['external']);
        if (!$result) {
            $this->query("UPDATE ops SET misses=misses+1, state=CASE WHEN misses>=2 THEN 'manual_review' ELSE 'uncertain' END WHERE key=?",[$key]);
            return;
        }
        if ($result['external']!==$op['external'] || $result['kind']!==$op['kind'] ||
            $result['days']!=(int)$op['days'] || ($op['kind']==='renew' && $result['proxy']!==$op['proxy'])) {
            $this->query("UPDATE ops SET state='manual_review' WHERE key=?",[$key]); return;
        }
        if ($result['status']==='processing') { return; }
        if ($result['status']==='failed') {
            $this->query("UPDATE ops SET state='failed_confirmed' WHERE key=?",[$key]);
            return;
        }
        if ($result['status']!=='success' || !$result['proxy'] || $result['expiry']<=0 || $result['quantity']!==1) { return; }
        if ($op['kind']==='renew' && $result['expiry']<=(int)$this->host($op['host'])['expiry']) {
            $this->query("UPDATE ops SET state='manual_review' WHERE key=?",[$key]); return;
        }
        $this->db->beginTransaction();
        try {
            $changed = $this->query("UPDATE ops SET state='delivered' WHERE key=? AND state IN ('submitting','processing','uncertain')",[$key])->rowCount();
            if ($changed) {
                $this->query("UPDATE hosts SET status='Active', expiry=MAX(expiry,?), proxy=? WHERE id=?",[$result['expiry'],$result['proxy'],$op['host']]);
                $this->query('INSERT INTO outbox VALUES (?,?)',[$key,$op['kind']==='create'?'host_active':'host_renew']);
            }
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }
}
class FakeUpstream {
    public $calls = 0, $orders = [];
    public function create($op) {
        $this->calls++;
        $this->orders[$op['external']] = ['external'=>$op['external'],'kind'=>$op['kind'], 'days'=>(int)$op['days'],
            'status'=>'processing','proxy'=>$op['proxy']?:'proxy-fixture-1','expiry'=>2000000000,'quantity'=>1];
    }
    public function lookup($external) { return $this->orders[$external] ?? null; }
    public function result($op, $status, $expiry=2000000000) {
        $this->orders[$op['external']]['status']=$status;
        $this->orders[$op['external']]['expiry']=$expiry;
    }
}
function purchaseFixture() {
    $p = new OperationPrototype(); $u = new FakeUpstream(); $p->bill(1); $key=$p->enqueue(1,7);
    return [$p,$u,$key];
}
function runOperationTests($test) {
    $test('P01: unpaid and wrong-client events cannot enqueue procurement',function() {
        $p=new OperationPrototype(); $p->bill(1,'create',0); $p->bill(2);
        same($p->enqueue(1,7),null,'unpaid'); same($p->enqueue(2,99),null,'ownership');
    });
    $test('P02: repeated paid events and submissions cause one upstream call',function() {
        list($p,$u,$key)=purchaseFixture();
        for($i=0;$i<10;$i++) { same($p->enqueue(1,7),$key,'stable identity'); $p->submit($key,$u); }
        same($u->calls,1,'procurement count'); same($p->host()['status'],'Pending','no early delivery');
        same($p->countEvents(),0,'no early notice');
    });
    $test('P03: lost response is reconciled without repeating purchase',function() {
        list($p,$u,$key)=purchaseFixture(); $p->submit($key,$u,true);
        same($p->get($key)['state'],'uncertain','response lost');
        $u->result($p->get($key),'success'); $p->reconcile($key,$u); $p->submit($key,$u);
        same($u->calls,1,'no repeated upstream purchase'); same($p->host()['status'],'Active','confirmed');
    });
    $test('P04: one missing lookup is not failure; repeated missing needs review',function() {
        list($p,$u,$key)=purchaseFixture(); $p->claim($key); // crash before/after send is indistinguishable
        $p->reconcile($key,$u); same($p->get($key)['state'],'uncertain','first absence');
        $p->reconcile($key,$u); $p->reconcile($key,$u); $p->submit($key,$u);
        same($p->get($key)['state'],'manual_review','bounded simulation threshold'); same($u->calls,0,'no blind retry');
    });
    $test('P05: fake callback hint cannot override upstream processing',function() {
        list($p,$u,$key)=purchaseFixture(); $p->submit($key,$u); $p->reconcile($key,$u);
        same($p->host()['status'],'Pending','query is authority'); same($p->countEvents(),0,'no notice');
    });
    $test('P06: duplicate and late events cannot repeat delivery or regress expiry',function() {
        list($p,$u,$key)=purchaseFixture(); $p->submit($key,$u); $u->result($p->get($key),'success');
        $p->reconcile($key,$u); $p->reconcile($key,$u); $u->result($p->get($key),'processing',1); $p->reconcile($key,$u);
        same($p->countEvents(),1,'one outbox record'); same((int)$p->host()['expiry'],2000000000,'expiry stable');
    });
    $test('P07: full paid-flow status regression repaired without another delivery event',function() {
        list($p,$u,$key)=purchaseFixture(); $p->submit($key,$u); $u->result($p->get($key),'success'); $p->reconcile($key,$u);
        $p->query("UPDATE hosts SET status='Pending' WHERE id=1"); $p->reconcile($key,$u);
        same($p->host()['status'],'Active','projection repaired'); same($p->countEvents(),1,'no repeat event');
    });
    $test('P08: confirmed failed renewal leaves expiry and success events unchanged',function() {
        list($p,$u,$key)=purchaseFixture(); $p->submit($key,$u); $u->result($p->get($key),'success'); $p->reconcile($key,$u);
        $p->bill(2,'renew'); $r=$p->enqueue(2,7); $p->submit($r,$u); $u->result($p->get($r),'failed'); $p->reconcile($r,$u);
        same($p->get($r)['state'],'failed_confirmed','failure'); same((int)$p->host()['expiry'],2000000000,'no extension');
        same($p->countEvents(),1,'purchase notice only');
    });
    $test('P09: distinct paid renewal items each run once; uncertain renewal waits',function() {
        list($p,$u,$key)=purchaseFixture(); $p->submit($key,$u); $u->result($p->get($key),'success'); $p->reconcile($key,$u);
        foreach([2,3] as $id) {
            $p->bill($id,'renew'); $r=$p->enqueue($id,7); $old=(int)$p->host()['expiry'];
            $p->submit($r,$u,true); same((int)$p->host()['expiry'],$old,'unknown expiry unchanged');
            $u->result($p->get($r),'success',$old+2592000); $p->reconcile($r,$u); $p->submit($r,$u); $p->reconcile($r,$u);
        }
        same($u->calls,3,'one purchase plus two renewals'); same($p->countEvents(),3,'one event per operation');
    });
    $test('P10: mismatched authoritative order enters manual review',function() {
        list($p,$u,$key)=purchaseFixture(); $p->submit($key,$u);
        $u->orders[$p->get($key)['external']]['external']='wrong-order'; $p->reconcile($key,$u);
        same($p->get($key)['state'],'manual_review','identity validation'); same($p->host()['status'],'Pending','no delivery');
    });
    $test('P11: operation snapshot survives later billing record edits',function() {
        list($p,$u,$key)=purchaseFixture(); $p->query('UPDATE bills SET days=90 WHERE id=1'); $p->submit($key,$u);
        same($u->orders[$p->get($key)['external']]['days'],30,'frozen term');
    });
    $test('P12: two PHP processes compete for one durable claim; restart cannot resend',function() {
        $path=tempnam(sys_get_temp_dir(),'ipipd-validation-'); $dsn='sqlite:'.$path;
        try {
            $p=new OperationPrototype($dsn); $p->bill(1); $key=$p->enqueue(1,7); $p=null;
            $jobs=[];
            for($i=0;$i<2;$i++) {
                $pipes=[];
                $args=[PHP_BINARY];
                if (php_ini_loaded_file()) { $args[]='-c'; $args[]=php_ini_loaded_file(); }
                $args[]=__DIR__.'/claim-worker.php'; $args[]=$path; $args[]=$key;
                // proc_open's array command form was introduced in PHP 7.4.
                $command=PHP_VERSION_ID>=70400 ? $args : implode(' ',array_map('escapeshellarg',$args));
                $proc=proc_open($command, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);
                if(!is_resource($proc)) { throw new \RuntimeException('Cannot launch worker'); }
                fclose($pipes[0]); $jobs[]=[$proc,$pipes];
            }
            $wins=0;
            foreach($jobs as $job) {
                $output=stream_get_contents($job[1][1]); $error=stream_get_contents($job[1][2]);
                fclose($job[1][1]); fclose($job[1][2]); $code=proc_close($job[0]);
                same($code,0,'worker exit '.$error); $wins+=(int)$output;
            }
            same($wins,1,'one claim winner');
            $p=new OperationPrototype($dsn); $u=new FakeUpstream();
            same($p->get($key)['state'],'submitting','state survived separate process');
            same($p->submit($key,$u),false,'restart cannot blindly submit');
            same($u->calls,0,'no side effect'); $p=null;
        } finally { if(is_file($path)) { unlink($path); } }
    });
}
