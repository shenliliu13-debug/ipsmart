<?php
namespace server\ipipd\logic;

/**
 * GitHub Release updater for public and private repositories. A token is
 * optional and used only when one is already configured for a private repo.
 */
class UpdateService
{
    const DEFAULT_REPO='shenliliu13-debug/ipsmart';
    const MAX_PACKAGE=52428800;
    const MAX_EXTRACTED=268435456;
    const MAX_ENTRIES=10000;
    const LOCK_NAME='ipipd-update.lock';
    const BACKUP_KEEP=3;
    const TEMP_MAX_AGE=604800;
    const MODULE_PATHS=['public/plugins/server/ipipd','public/plugins/addon/ipipd_manager'];
    const PACKAGE_PREFIXES=['public/plugins/server/ipipd/','public/plugins/addon/ipipd_manager/'];

    public static function currentVersion()
    {
        $meta=(new \server\ipipd\Ipipd())->metaData();
        return (string)($meta['version']??'0.0.0');
    }
    public static function maintenance()
    {
        $root=defined('IDCSMART_ROOT')?IDCSMART_ROOT:dirname(__DIR__,5) . DIRECTORY_SEPARATOR;
        $runtime=$root.'runtime'.DIRECTORY_SEPARATOR.'ipipd-update'.DIRECTORY_SEPARATOR;
        if (!is_dir($runtime)) return ['temporary_removed'=>0,'backups_removed'=>0];
        $lock=@fopen($runtime.self::LOCK_NAME,'c'); if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return null;
        try {
            return [
                'temporary_removed'=>self::cleanupTemporary($runtime,self::TEMP_MAX_AGE),
                'backups_removed'=>self::pruneBackups($runtime,self::BACKUP_KEEP)
            ];
        } finally {flock($lock,LOCK_UN);fclose($lock);}
    }
    public static function repo()
    {
        $repo=getenv('IPIPD_UPDATE_GITHUB_REPO');
        if (!is_string($repo) || !preg_match('/^[A-Za-z0-9_.-]{1,39}\/[A-Za-z0-9_.-]{1,100}$/D',$repo)) $repo=self::DEFAULT_REPO;
        return $repo;
    }
    private static function token()
    {
        try {
            $token=UpdateTokenStore::read();
            return is_string($token) && $token!=='' ? $token : null;
        } catch (\Throwable $error) {
            return null;
        }
    }
    private static function request($url,$accept='application/vnd.github+json')
    {
        $anonymous=self::requestOnce($url,$accept,null);
        if ($anonymous['ok']) return $anonymous['body'];
        $token=self::token();
        if ($token===null || !in_array($anonymous['code'],[401,403,404,429],true)) {
            throw new \DomainException(self::requestError($anonymous));
        }
        $authorized=self::requestOnce($url,$accept,$token);
        if ($authorized['ok']) return $authorized['body'];
        throw new \DomainException(self::requestError($authorized));
    }
    private static function requestOnce($url,$accept,$token)
    {
        if (!is_string($url) || !preg_match('#^https://api\.github\.com/repos/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:/releases/latest|/releases/assets/[0-9]+)$#D',$url)) {
            throw new \DomainException('GitHub 更新地址无效');
        }
        $assetDownload=($accept==='application/octet-stream'); $ch=curl_init($url); $body='';
        $headers=['Accept: '.$accept,'User-Agent: IPIPD-IDCsmart-Updater/1.0'];
        if ($token!==null) $headers[]='Authorization: Bearer '.$token;
        try {
            curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_FOLLOWLOCATION=>!$assetDownload,CURLOPT_MAXREDIRS=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>30]);
            $body=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); $effective=(string)curl_getinfo($ch,CURLINFO_EFFECTIVE_URL);
            if ($assetDownload && in_array($code,[301,302,303,307,308],true)) {
                $location=(string)curl_getinfo($ch,CURLINFO_REDIRECT_URL); if ($location==='') throw new \DomainException('GitHub 更新下载地址缺失');
                return ['ok'=>true,'body'=>self::downloadRedirect($location),'code'=>200,'curl_error'=>0];
            }
            $host=strtolower((string)(parse_url($effective,PHP_URL_HOST)??''));
            if (!in_array($host,['api.github.com','github.com','objects.githubusercontent.com','release-assets.githubusercontent.com'],true)) throw new \DomainException('GitHub 更新重定向地址无效');
            $curlError=(int)curl_errno($ch);
            if (!is_string($body)) {
                return ['ok'=>false,'body'=>'','code'=>$code,'curl_error'=>$curlError];
            }
            if ($curlError!==0 || $code!==200 || strlen($body)>self::MAX_PACKAGE) {
                return ['ok'=>false,'body'=>'','code'=>$code,'curl_error'=>$curlError];
            }
            return ['ok'=>true,'body'=>$body,'code'=>$code,'curl_error'=>0];
        } finally { curl_close($ch); }
    }
    private static function requestError($result)
    {
        $code=(int)$result['code']; $error=(int)$result['curl_error'];
        if ($code===401) return 'GitHub Token 无权限访问该仓库';
        if ($code===404) return 'GitHub Release 不存在，或仓库当前不可匿名访问';
        if ($code===403 || $code===429) return 'GitHub 请求过于频繁，请稍后重试';
        if ($error===CURLE_OPERATION_TIMEDOUT) return '连接 GitHub 超时，请稍后重试';
        if (in_array($error,[CURLE_COULDNT_CONNECT,CURLE_COULDNT_RESOLVE_HOST,CURLE_SSL_CONNECT_ERROR],true)) return '服务器暂时无法连接 GitHub，请检查网络或 DNS';
        return 'GitHub 更新查询失败';
    }
    private static function downloadRedirect($url)
    {
        $parts=parse_url($url); $host=strtolower((string)($parts['host']??''));
        if (($parts['scheme']??'')!=='https' || !in_array($host,['github.com','objects.githubusercontent.com','release-assets.githubusercontent.com'],true)) throw new \DomainException('GitHub 更新重定向地址无效');
        $ch=curl_init($url);
        try {
            curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>['Accept: application/octet-stream','User-Agent: IPIPD-IDCsmart-Updater/1.0'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>30]);
            $body=curl_exec($ch); if (!is_string($body) || (int)curl_getinfo($ch,CURLINFO_HTTP_CODE)!==200 || strlen($body)>self::MAX_PACKAGE) throw new \DomainException('GitHub 更新下载失败');
            return $body;
        } finally { curl_close($ch); }
    }
    public static function check()
    {
        $json=json_decode(self::request('https://api.github.com/repos/'.self::repo().'/releases/latest'),true);
        if (!is_array($json) || !is_string($json['tag_name']??null) || !is_array($json['assets']??null)) throw new \DomainException('GitHub Release 清单无效');
        $version=ltrim($json['tag_name'],'vV');
        if (!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9.-]+)?$/D',$version)) throw new \DomainException('Release 版本号无效');
        $asset=null;
        foreach($json['assets'] as $candidate){
            if (is_array($candidate) && preg_match('/^ipipd-[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9.-]+)?\.zip$/D',(string)($candidate['name']??''))) {$asset=$candidate;break;}
        }
        if (!$asset || !preg_match('#^https://api\.github\.com/repos/'.preg_quote(self::repo(),'#').'/releases/assets/[0-9]+$#D',(string)($asset['url']??''))) throw new \DomainException('Release 缺少合法 IPIPD ZIP 资产');
        $digest=(string)($asset['digest']??'');
        if (!preg_match('/^sha256:[a-f0-9]{64}$/D',$digest)) throw new \DomainException('Release 缺少 SHA256 摘要');
        return ['repo'=>self::repo(),'current'=>self::currentVersion(),'version'=>$version,'upgrade'=>version_compare($version,self::currentVersion(),'>') ,'name'=>$asset['name'],'digest'=>substr($digest,7),'asset_url'=>$asset['url'],'published_at'=>(string)($json['published_at']??'')];
    }
    public static function apply()
    {
        $info=self::check(); if (!$info['upgrade']) throw new \DomainException('当前已是最新版本');
        $root=self::root(); $runtime=self::runtime($root);
        $lock=self::lock($runtime);
        $zip=$runtime.'package-'.$info['version'].'.zip';
        try {
            self::cleanupTemporary($runtime,self::TEMP_MAX_AGE);
            $body=self::request($info['asset_url'],'application/octet-stream');
            if (strlen($body)>self::MAX_PACKAGE || hash('sha256',$body)!==$info['digest']) throw new \DomainException('更新包 SHA256 校验失败');
            if (file_put_contents($zip,$body,LOCK_EX)===false) throw new \DomainException('更新包保存失败');
            $package=self::inspectPackage($zip);
            if ($package['version']!==$info['version']) throw new \DomainException('升级包版本与 Release 版本不一致');
            return self::installPackageLocked($zip,$package,$root,$runtime);
        } finally {
            @unlink($zip);
            self::unlock($lock);
        }
    }
    public static function installUploadedPackage($zipPath,$originalName='')
    {
        $name=basename(str_replace('\\','/',(string)$originalName));
        if (!preg_match('/\.zip$/iD',$name)) throw new \DomainException('请选择 .zip 安装包');
        if (!is_string($zipPath) || !is_file($zipPath)) throw new \DomainException('未接收到安装包');
        $size=@filesize($zipPath);
        if ($size===false || $size<1) throw new \DomainException('安装包为空');
        if ($size>self::MAX_PACKAGE) throw new \DomainException('安装包不能超过 50 MB');
        $root=self::root(); $runtime=self::runtime($root); $lock=self::lock($runtime);
        try {
            self::cleanupTemporary($runtime,self::TEMP_MAX_AGE);
            $package=self::inspectPackage($zipPath);
            return self::installPackageLocked($zipPath,$package,$root,$runtime);
        } finally {
            self::unlock($lock);
        }
    }
    private static function root()
    {
        return defined('IDCSMART_ROOT')?IDCSMART_ROOT:dirname(__DIR__,5) . DIRECTORY_SEPARATOR;
    }
    private static function runtime($root)
    {
        $runtime=$root.'runtime'.DIRECTORY_SEPARATOR.'ipipd-update'.DIRECTORY_SEPARATOR;
        if (!is_dir($runtime) && !mkdir($runtime,0750,true)) throw new \DomainException('无法创建更新暂存目录');
        return $runtime;
    }
    private static function lock($runtime)
    {
        $lock=fopen($runtime.self::LOCK_NAME,'c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new \DomainException('已有升级任务正在执行，请稍后再试');
        return $lock;
    }
    private static function unlock($lock)
    {
        if (is_resource($lock)){flock($lock,LOCK_UN);fclose($lock);}
    }
    private static function installPackageLocked($zipPath,$package,$root,$runtime)
    {
        $stage=$runtime.'stage-'.$package['version'].'-'.bin2hex(random_bytes(4));
        $backup=$runtime.'backup-'.date('YmdHis');
        $backupReady=false;
        try {
            if (!mkdir($stage,0750,true)) throw new \DomainException('无法创建升级暂存目录');
            self::extractPackage($zipPath,$stage);
            self::validateStagedPackage($stage,$package['version']);
            if (!mkdir($backup,0750,true)) throw new \DomainException('无法创建升级备份');
            foreach(self::MODULE_PATHS as $relative){
                $from=$root.str_replace('/',DIRECTORY_SEPARATOR,$relative);
                $to=$backup.DIRECTORY_SEPARATOR.basename($relative);
                if (!is_dir($from)) throw new \DomainException('当前模块目录不完整，请先重新安装模块');
                self::copyTree($from,$to);
            }
            $backupReady=true;
            foreach(self::MODULE_PATHS as $relative){
                $new=$stage.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$relative);
                $live=$root.str_replace('/',DIRECTORY_SEPARATOR,$relative);
                if (!is_dir($new)) throw new \DomainException('安装包缺少必要目录');
                if (is_dir($live)) self::removeTree($live);
                self::copyTree($new,$live);
            }
            self::invalidateCaches($root);
            self::pruneBackups($runtime,self::BACKUP_KEEP);
            PluginVersionSync::sync($package['version']);
            return [
                'version'=>$package['version'],
                'previous'=>$package['current'],
                'same_version'=>$package['version']===$package['current'],
                'backup'=>str_replace($root,'',$backup),
                'backup_retention'=>self::BACKUP_KEEP
            ];
        } catch (\Throwable $e) {
            if ($backupReady) {
                foreach(self::MODULE_PATHS as $relative) {
                    $live=$root.str_replace('/',DIRECTORY_SEPARATOR,$relative);
                    $saved=$backup.DIRECTORY_SEPARATOR.basename($relative);
                    if (is_dir($live)) self::removeTree($live);
                    if (is_dir($saved)) self::copyTree($saved,$live);
                }
                self::invalidateCaches($root);
            }
            throw $e;
        } finally {
            self::removeTree($stage);
        }
    }
    private static function inspectPackage($zipPath)
    {
        $za=new \ZipArchive(); $flags=defined('ZipArchive::CHECKCONS')?\ZipArchive::CHECKCONS:0;
        if ($za->open($zipPath,$flags)!==true) throw new \DomainException('安装包不是有效 ZIP');
        $seen=[]; $total=0; $serverCode=null; $managerCode=null;
        try {
            if ($za->numFiles<1 || $za->numFiles>self::MAX_ENTRIES) throw new \DomainException('安装包文件数量异常');
            for($i=0;$i<$za->numFiles;$i++){
                $name=$za->getNameIndex($i);
                self::assertPackagePath($name);
                if (substr($name,-1)==='/') continue;
                if (isset($seen[$name])) throw new \DomainException('安装包包含重复文件');
                $seen[$name]=true;
                self::assertRegularZipEntry($za,$i);
                $stat=$za->statIndex($i);
                if (!is_array($stat) || !isset($stat['size']) || $stat['size']<0) throw new \DomainException('安装包文件信息无效');
                $total+=(int)$stat['size'];
                if ($stat['size']>self::MAX_EXTRACTED || $total>self::MAX_EXTRACTED) throw new \DomainException('安装包解压后体积超过限制');
                if ($name==='public/plugins/server/ipipd/Ipipd.php') $serverCode=$za->getFromIndex($i);
                if ($name==='public/plugins/addon/ipipd_manager/IpipdManager.php') $managerCode=$za->getFromIndex($i);
            }
            foreach(['public/plugins/server/ipipd/Ipipd.php','public/plugins/server/ipipd/route.php',
                'public/plugins/server/ipipd/logic/PluginVersionSync.php',
                'public/plugins/addon/ipipd_manager/IpipdManager.php','public/plugins/addon/ipipd_manager/template/admin/index.html'] as $required){
                if (!isset($seen[$required])) throw new \DomainException('安装包结构不完整，缺少 '.$required);
            }
            $serverVersion=self::packageVersion($serverCode);
            $managerVersion=self::packageVersion($managerCode);
            if ($serverVersion!==$managerVersion) throw new \DomainException('两个模块目录的版本号不一致');
            $current=self::currentVersion();
            if (version_compare($serverVersion,$current,'<')) throw new \DomainException('安装包版本低于当前版本，不能降级');
            return ['version'=>$serverVersion,'current'=>$current];
        } finally {
            $za->close();
        }
    }
    private static function assertPackagePath($name)
    {
        if (!is_string($name) || $name==='' || strlen($name)>240 || strpos($name,'\\')!==false
            || $name[0]==='/' || preg_match('/[\x00-\x1f\x7f]/',$name)) throw new \DomainException('安装包包含非法路径');
        $aliases=false;
        foreach(self::PACKAGE_PREFIXES as $prefix){if(strpos($name,$prefix)===0){$aliases=true;break;}}
        if (!$aliases) throw new \DomainException('安装包只能包含两个模块目录');
        $segments=explode('/',rtrim($name,'/'));
        foreach($segments as $segment){
            if ($segment==='' || $segment==='.' || $segment==='..' || $segment[0]==='.') throw new \DomainException('安装包包含非法路径');
        }
        if (preg_match('#(?:^|/)(?:\.git|runtime|__MACOSX)(?:/|$)#i',$name)) throw new \DomainException('安装包包含非法文件');
    }
    private static function assertRegularZipEntry($za,$index)
    {
        $opsys=0; $attributes=0;
        if (!$za->getExternalAttributesIndex($index,$opsys,$attributes)) return;
        $unix=defined('ZipArchive::OPSYS_UNIX')?\ZipArchive::OPSYS_UNIX:3;
        $mode=($attributes>>16)&0170000;
        if ($opsys===$unix && $mode===0120000) throw new \DomainException('安装包不能包含符号链接');
    }
    private static function packageVersion($code)
    {
        if (!is_string($code) || $code==='' || !preg_match('/[\'"]version[\'"]\s*=>\s*[\'"]([0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9.-]+)?)[\'"]/',$code,$m)) {
            throw new \DomainException('无法读取安装包版本');
        }
        return $m[1];
    }
    private static function extractPackage($zipPath,$stage)
    {
        $za=new \ZipArchive(); $flags=defined('ZipArchive::CHECKCONS')?\ZipArchive::CHECKCONS:0;
        if ($za->open($zipPath,$flags)!==true) throw new \DomainException('安装包不是有效 ZIP');
        try {
            $root=realpath($stage);
            if ($root===false) throw new \DomainException('无法准备安装目录');
            for($i=0;$i<$za->numFiles;$i++){
                $name=$za->getNameIndex($i); self::assertPackagePath($name);
                if (substr($name,-1)==='/') continue;
                self::assertRegularZipEntry($za,$i);
                $target=$stage.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$name);
                $parent=dirname($target);
                if (!is_dir($parent) && !mkdir($parent,0750,true)) throw new \DomainException('无法准备安装目录');
                $realParent=realpath($parent);
                if ($realParent===false || strpos($realParent,$root.DIRECTORY_SEPARATOR)!==0) throw new \DomainException('安装包路径越界');
                $data=$za->getFromIndex($i);
                if ($data===false || file_put_contents($target,$data,LOCK_EX)===false) throw new \DomainException('安装包解压失败');
            }
        } finally {
            $za->close();
        }
    }
    private static function validateStagedPackage($stage,$expectedVersion)
    {
        foreach(self::MODULE_PATHS as $relative){
            if (!is_dir($stage.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$relative))) throw new \DomainException('安装包缺少必要目录');
        }
        $server=$stage.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR.'plugins'.DIRECTORY_SEPARATOR.'server'.DIRECTORY_SEPARATOR.'ipipd'.DIRECTORY_SEPARATOR.'Ipipd.php';
        $manager=$stage.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR.'plugins'.DIRECTORY_SEPARATOR.'addon'.DIRECTORY_SEPARATOR.'ipipd_manager'.DIRECTORY_SEPARATOR.'IpipdManager.php';
        if (self::packageVersion((string)@file_get_contents($server))!==$expectedVersion
            || self::packageVersion((string)@file_get_contents($manager))!==$expectedVersion) throw new \DomainException('安装包版本校验失败');
        $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($stage,\FilesystemIterator::SKIP_DOTS));
        foreach($it as $item){
            if ($item->isLink()) throw new \DomainException('安装包不能包含符号链接');
            if (!$item->isFile() || strtolower($item->getExtension())!=='php') continue;
            $code=file_get_contents($item->getPathname());
            try { token_get_all($code,TOKEN_PARSE); }
            catch (\Throwable $e) { throw new \DomainException('PHP 文件语法检查失败：'.$item->getFilename()); }
        }
    }
    private static function invalidateCaches($root)
    {
        $temp=$root.'runtime'.DIRECTORY_SEPARATOR.'temp';
        if (is_dir($temp)) {
            $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($temp,\FilesystemIterator::SKIP_DOTS));
            foreach($it as $item){
                if ($item->isFile() && strtolower($item->getExtension())==='php') @unlink($item->getPathname());
            }
        }
        if (function_exists('opcache_reset')) @opcache_reset();
    }
    private static function pruneBackups($runtime,$keep=self::BACKUP_KEEP)
    {
        $entries=@scandir($runtime); if (!is_array($entries)) return 0;
        $backups=[];
        foreach($entries as $entry){
            $name=(string)$entry; if (!preg_match('/^backup-[0-9]{14}$/D',$name)) continue;
            $path=$runtime.DIRECTORY_SEPARATOR.$name;
            if (is_link($path) || !is_dir($path) || !self::isCompleteBackup($path)) continue;
            $backups[]=$name;
        }
        rsort($backups,SORT_STRING);
        $remove=array_slice($backups,(int)$keep); $removed=0;
        foreach($remove as $name){self::removeTree($runtime.DIRECTORY_SEPARATOR.$name);$removed++;}
        return $removed;
    }
    private static function cleanupTemporary($runtime,$maxAge=self::TEMP_MAX_AGE,$now=null)
    {
        $entries=@scandir($runtime); if (!is_array($entries)) return 0;
        $now=$now===null?time():(int)$now; $cutoff=$now-(int)$maxAge; $removed=0;
        $version='[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9.-]+)?';
        foreach($entries as $entry){
            $name=(string)$entry;
            $isStage=preg_match('/^stage-'.$version.'-[a-f0-9]{8}$/D',$name)===1;
            $isPackage=preg_match('/^package-'.$version.'\.zip$/D',$name)===1;
            $isBackup=preg_match('/^backup-[0-9]{14}$/D',$name)===1;
            if (!$isStage && !$isPackage && !$isBackup) continue;
            $path=$runtime.DIRECTORY_SEPARATOR.$name;
            if (is_link($path) || (($isStage||$isBackup) && !is_dir($path)) || ($isPackage && !is_file($path))) continue;
            if ($isBackup && self::isCompleteBackup($path)) continue;
            $mtime=@filemtime($path); if ($mtime===false || (int)$mtime >= $cutoff) continue;
            if ($isStage||$isBackup) self::removeTree($path); else @unlink($path);
            $removed++;
        }
        return $removed;
    }
    private static function isCompleteBackup($path)
    {
        foreach(['ipipd','ipipd_manager'] as $name){
            $child=$path.DIRECTORY_SEPARATOR.$name;
            if (is_link($child) || !is_dir($child)) return false;
        }
        return true;
    }
    private static function copyTree($from,$to)
    {
        if (!is_dir($from)) throw new \DomainException('升级源目录不存在'); if (!is_dir($to) && !mkdir($to,0750,true)) throw new \DomainException('无法创建备份目录');
        $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::SELF_FIRST);
        foreach($it as $item){$dest=$to.DIRECTORY_SEPARATOR.$it->getSubPathName();if($item->isDir()){if(!is_dir($dest)&&!mkdir($dest,0750,true))throw new \DomainException('无法创建升级目录');}else if(!copy($item->getPathname(),$dest))throw new \DomainException('升级文件复制失败');}
    }
    private static function removeTree($path)
    {
        if (is_link($path)) return;
        if (!is_dir($path)) return;
        $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $item){if($item->isLink())@unlink($item->getPathname());else if($item->isDir())@rmdir($item->getPathname());else @unlink($item->getPathname());}
        @rmdir($path);
    }
}
