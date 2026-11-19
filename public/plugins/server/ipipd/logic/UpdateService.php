<?php
namespace server\ipipd\logic;

/**
 * Private GitHub Release updater. The token comes from an administrator-saved
 * encrypted runtime file or the PHP-FPM environment. It is never returned to
 * the browser or written to a package.
 */
class UpdateService
{
    const DEFAULT_REPO='shenliliu13-debug/ipsmart';
    const MAX_PACKAGE=20971520;
    const LOCK_NAME='ipipd-update.lock';
    const BACKUP_KEEP=3;
    const TEMP_MAX_AGE=604800;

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
        return UpdateTokenStore::read();
    }
    private static function request($url,$accept='application/vnd.github+json')
    {
        if (!is_string($url) || !preg_match('#^https://api\.github\.com/repos/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:/releases/latest|/releases/assets/[0-9]+)$#D',$url)) {
            throw new \DomainException('GitHub 更新地址无效');
        }
        $assetDownload=($accept==='application/octet-stream'); $ch=curl_init($url); $body='';
        try {
            curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>['Accept: '.$accept,'Authorization: Bearer '.self::token(),'User-Agent: IPIPD-IDCsmart-Updater/1.0'],CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_FOLLOWLOCATION=>!$assetDownload,CURLOPT_MAXREDIRS=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>30]);
            $body=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); $effective=(string)curl_getinfo($ch,CURLINFO_EFFECTIVE_URL);
            if ($assetDownload && in_array($code,[301,302,303,307,308],true)) {
                $location=(string)curl_getinfo($ch,CURLINFO_REDIRECT_URL); if ($location==='') throw new \DomainException('GitHub 更新下载地址缺失');
                return self::downloadRedirect($location);
            }
            $host=strtolower((string)(parse_url($effective,PHP_URL_HOST)??''));
            if (!in_array($host,['api.github.com','github.com','objects.githubusercontent.com','release-assets.githubusercontent.com'],true)) throw new \DomainException('GitHub 更新重定向地址无效');
            if (!is_string($body) || strlen($body)>self::MAX_PACKAGE || $code!==200) throw new \DomainException('GitHub 更新查询失败');
            return $body;
        } finally { curl_close($ch); }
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
        $root=defined('IDCSMART_ROOT')?IDCSMART_ROOT:dirname(__DIR__,5) . DIRECTORY_SEPARATOR;
        $runtime=$root.'runtime'.DIRECTORY_SEPARATOR.'ipipd-update'.DIRECTORY_SEPARATOR;
        if (!is_dir($runtime) && !mkdir($runtime,0750,true)) throw new \DomainException('无法创建更新暂存目录');
        $lock=fopen($runtime.self::LOCK_NAME,'c'); if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new \DomainException('已有升级任务正在执行');
        $zip=$runtime.'package-'.$info['version'].'.zip'; $stage=$runtime.'stage-'.$info['version'].'-'.bin2hex(random_bytes(4)); $backup=$runtime.'backup-'.date('YmdHis');
        try {
            self::cleanupTemporary($runtime,self::TEMP_MAX_AGE);
            $body=self::request($info['asset_url'],'application/octet-stream');
            if (strlen($body)>self::MAX_PACKAGE || hash('sha256',$body)!==$info['digest']) throw new \DomainException('更新包 SHA256 校验失败');
            if (file_put_contents($zip,$body,LOCK_EX)===false) throw new \DomainException('更新包保存失败');
            $za=new \ZipArchive(); if ($za->open($zip)!==true) throw new \DomainException('更新包不是有效 ZIP');
            if (!mkdir($stage,0750,true)) throw new \DomainException('无法创建升级暂存目录');
            $allowed=['public/plugins/server/ipipd/','public/plugins/addon/ipipd_manager/'];
            for($i=0;$i<$za->numFiles;$i++){
                $name=$za->getNameIndex($i); if (substr($name,-1)==='/') continue;
                $ok=false; foreach($allowed as $prefix){if(strpos($name,$prefix)===0){$ok=true;break;}}
                if (!$ok || strpos($name,'..')!==false || preg_match('#(^|/)(?:\.git|runtime|config)(?:/|$)#',$name)) throw new \DomainException('更新包包含非法文件');
                $target=$stage.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$name); if (!is_dir(dirname($target)) && !mkdir(dirname($target),0750,true)) throw new \DomainException('无法准备升级目录');
                $data=$za->getFromIndex($i); if ($data===false || file_put_contents($target,$data,LOCK_EX)===false) throw new \DomainException('更新包解压失败');
            }
            $za->close();
            $paths=['public/plugins/server/ipipd','public/plugins/addon/ipipd_manager'];
            if (!mkdir($backup,0750,true)) throw new \DomainException('无法创建升级备份');
            foreach($paths as $relative){$from=$root.str_replace('/',DIRECTORY_SEPARATOR,$relative);$to=$backup.DIRECTORY_SEPARATOR.basename($relative);self::copyTree($from,$to);}
            $backupReady=true;
            foreach($paths as $relative){$new=$stage.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$relative);$live=$root.str_replace('/',DIRECTORY_SEPARATOR,$relative);if(!is_dir($new)) throw new \DomainException('更新包缺少必要目录');self::copyTree($new,$live);}
            self::pruneBackups($runtime,self::BACKUP_KEEP);
            return ['version'=>$info['version'],'backup'=>str_replace($root,'',$backup),'backup_retention'=>self::BACKUP_KEEP];
        } catch (\Throwable $e) {
            if ($backupReady) {
                foreach(['public/plugins/server/ipipd','public/plugins/addon/ipipd_manager'] as $relative) {
                    $live=$root.str_replace('/',DIRECTORY_SEPARATOR,$relative); $saved=$backup.DIRECTORY_SEPARATOR.basename($relative);
                    if (is_dir($live)) self::removeTree($live); if (is_dir($saved)) self::copyTree($saved,$live);
                }
            }
            throw $e;
        } finally {
            self::removeTree($stage); @unlink($zip);
            if (is_resource($lock)){flock($lock,LOCK_UN);fclose($lock);}
        }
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
