<?php
// CLI-only reproduction of an authenticated read request, with a sanitized exception sink.
if (PHP_SAPI!=='cli') { exit; }
$path=$argv[1] ?? '/host';
if (!in_array($path,['/host','/client/host','/host/19'],true)) { exit(1); }
$ch=curl_init('http://127.0.0.1:18731/console/v1/login');
curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_PROXY=>'',CURLOPT_TIMEOUT=>15,CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode(['type'=>'password','account'=>'ipipd-purchase@example.invalid','password'=>openssl_encrypt('LocalClient-Test-2026!','AES-128-CBC','idcsmart.finance',0,'9311019310287172'),'remember_password'=>0])]);
$login=json_decode(curl_exec($ch),true); curl_close($ch); $jwt=$login['data']['jwt'] ?? ''; if (!$jwt) { exit("Local login failed\n"); }
$site='D:/ipipd-local-validation-runtime/web-test-20260908'; require $site.'/config.php';
if (DATABASE_HOSTNAME!=='127.0.0.1' || (int)DATABASE_PORT!==33571 || DATABASE_NAME!=='ipipd_validation_20260908_185256_194914') { exit(1); }
define('IDCSMART_ROOT',$site.'/'); define('WEB_ROOT',$site.'/public/'); define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
$_SERVER['REMOTE_ADDR']='127.0.0.1'; $_SERVER['HTTP_HOST']='127.0.0.1:18731'; $_SERVER['REQUEST_METHOD']='GET';
$_SERVER['REQUEST_URI']='/console/v1'.$path; $_SERVER['SCRIPT_NAME']='/index.php'; $_SERVER['SCRIPT_FILENAME']=WEB_ROOT.'index.php';
$_SERVER['HTTP_AUTHORIZATION']='Bearer '.$jwt; $_SERVER['HTTP_ACCEPT']='application/json'; $_GET['s']='/console/v1'.$path;
require $site.'/vendor/autoload.php';
class VisibilityExceptionSink extends \think\exception\Handle {
    public function report(\Throwable $e): void {}
    public function render($request,\Throwable $e): \think\Response {
        $trace=array_map(function($f) { return ['file'=>$f['file'] ?? '', 'line'=>$f['line'] ?? 0,'function'=>$f['function'] ?? '']; },array_slice($e->getTrace(),0,8));
        // No SQL, raw exception messages, request headers or trace arguments in output.
        $message=$e->getMessage();
        $category=preg_match('/^(Undefined (?:index|offset|variable)|Call to undefined (?:function|method)|Class .* not found|SQLSTATE\[[A-Z0-9]+\])/', $message,$m) ? $m[0] : 'unclassified';
        return json(['exception'=>get_class($e),'category'=>$category,'only_full_group_by'=>stripos($message,'only_full_group_by')!==false,'file'=>$e->getFile(),'line'=>$e->getLine(),'trace'=>$trace],500);
    }
}
$app=new \think\App($site.'/'); $app->debug(false); $app->bind(\think\exception\Handle::class,VisibilityExceptionSink::class);
$response=$app->http->run();
echo $response->getCode()===500 ? $response->getContent().PHP_EOL : 'Request status '.$response->getCode().PHP_EOL;
