<?php
namespace server\ipipd\lib;

/** Geographic labels are display metadata, never procurement identities or stock. */
class CatalogDirectory
{
    /** Only positive-stock summary cities become choices; names/ancestry use this source's tree. */
    public static function available(array $directory,array $rows)
    {
        $known=array_column($directory['cities'],null,'code');$countries=[];$cities=[];
        foreach($rows as $row) {
            if(!is_array($row))throw new \DomainException('上游可用地区格式异常');
            $code=CatalogRules::code($row['code']??'');
            if(isset($row['active'])&&!is_bool($row['active']))throw new \DomainException('上游可用地区状态异常');
            if(!isset($row['availableCount'])||!is_int($row['availableCount'])||$row['availableCount']<0)throw new \DomainException('上游可用地区库存缺失或无效');
            if(($row['active']??true)===false||$row['availableCount']===0)continue;
            if(($row['type']??'')!=='city'||!isset($known[$code]))throw new \DomainException('上游可用城市与地区目录不一致，请刷新或联系上游');
            $city=$known[$code];$city['name']=self::label($row['name']??($row['nameEn']??''),$city['name']);
            $cities[$code]=$city;
            $countries[$city['country_code']]=['code'=>$city['country_code'],'name'=>$city['country_name']];
        }
        return ['countries'=>array_values($countries),'cities'=>array_values($cities)];
    }
    public static function locations(array $tree)
    {
        $countries=[]; $cities=[]; $seen=[]; $count=0;
        $walk=function(array $nodes,$country=null,$depth=0)use(&$walk,&$countries,&$cities,&$seen,&$count) {
            if($depth>10)throw new \DomainException('上游地区层级异常');
            foreach($nodes as $node) {
                if(++$count>20000 || !is_array($node))throw new \DomainException('上游地区目录异常或过大');
                $code=CatalogRules::code($node['code']??'');
                if(isset($seen[$code]))throw new \DomainException('上游地区代码重复');
                $seen[$code]=true;
                if(isset($node['active'])&&!is_bool($node['active']))throw new \DomainException('上游地区状态异常');
                if(($node['active']??true)===false)continue;
                $type=strtolower($node['type']??'');
                $label=self::label($node['name']??($node['nameEn']??''),$code);
                $parent=$country;
                if($type==='country') { $parent=['code'=>$code,'name'=>$label]; $countries[]=$parent; }
                if($type==='city') {
                    if(!$parent)throw new \DomainException('上游城市缺少所属国家');
                    $cities[]=['code'=>$code,'name'=>$label,'country_code'=>$parent['code'],'country_name'=>$parent['name']];
                }
                $children=$node['children']??[];
                if(!is_array($children))throw new \DomainException('上游地区子项异常');
                $walk($children,$parent,$depth+1);
            }
        };
        $walk($tree);
        return ['countries'=>$countries,'cities'=>$cities];
    }
    public static function label($value,$fallback)
    {
        if(!is_string($value)||trim($value)===''||strlen($value)>240||!preg_match('//u',$value)||preg_match('/[<>\x00-\x1f\x7f]/',$value))return $fallback;
        return trim($value);
    }
}
