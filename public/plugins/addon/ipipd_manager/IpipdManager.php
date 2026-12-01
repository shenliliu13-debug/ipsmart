<?php
namespace addon\ipipd_manager;
use app\common\lib\Plugin;

/** Navigation/view companion only. All business data stays in the IPIPD server module. */
class IpipdManager extends Plugin
{
    public $noNav=true;
    public $info=['name'=>'IpipdManager','title'=>'IPIPD 上游管理','description'=>'IPIPD 接口配置、目录查询、商品导入和版本升级入口。','author'=>'Local integration','version'=>'0.3.51'];
    public function install()
    {
        if (!is_file(WEB_ROOT.'plugins/server/ipipd/Ipipd.php') || !is_file(WEB_ROOT.'plugins/server/ipipd/template/admin/catalog.html')) {
            throw new \DomainException('请先部署 IPIPD 服务模块。');
        }
        return true;
    }
    public function uninstall() { return true; } // Native installer removes only this addon's navigation; preserve module data.
    public function upgrade() { return true; }
}
