<?php
namespace server\ipipd\logic;

use server\ipipd\lib\CatalogRules;
use server\ipipd\lib\ProductGroup;
use server\ipipd\lib\RouteSyncRepository;

/**
 * Weekly catalogue append worker. It only inspects products already imported
 * by this module and never purchases, reserves stock, edits native product
 * metadata or changes a manually configured retail price.
 */
class RouteSyncRunner
{
    private $repo;
    private $clientFactory;
    private $serviceFactory;
    private $clock;
    private $maxRequests;
    private $maxProducts;

    public function __construct(
        RouteSyncRepository $repo,
        callable $clientFactory,
        callable $serviceFactory,
        callable $clock = null,
        $maxRequests = 500,
        $maxProducts = 1000
    ) {
        $this->repo=$repo;
        $this->clientFactory=$clientFactory;
        $this->serviceFactory=$serviceFactory;
        $this->clock=$clock ?: function () { return time(); };
        $this->maxRequests=max(1,min(5000,(int)$maxRequests));
        $this->maxProducts=max(1,min(10000,(int)$maxProducts));
    }

    public function run()
    {
        $started=(int)call_user_func($this->clock);
        $this->repo->start($started);
        $added=0;$pending=0;$requests=0;
        $scannedProducts=[];$seenVariants=[];
        $errors=[];$pricePending=0;$skipped=0;

        try {
            $mappings=$this->repo->activeMappings();
            if (count($mappings)>$this->maxProducts) {
                throw new \DomainException('已导入商品数量超过本次任务安全上限');
            }

            $groups=[];
            foreach ($mappings as $mapping) {
                $resource=$mapping['resource'] ?? null;
                if (is_string($resource)) $resource=json_decode($resource,true);
                if (!is_array($resource) || !ProductGroup::isGrouped($resource)) {
                    $skipped++;
                    continue;
                }
                $serverId=(int)($mapping['server_id'] ?? 0);
                $countryCode=CatalogRules::code((string)($resource['countryCode'] ?? ''));
                if ($serverId<=0) throw new \DomainException('已导入商品映射缺少有效接口');
                if (!isset($groups[$serverId])) $groups[$serverId]=[
                    'server_id'=>$serverId,
                    'countries'=>[],
                    'tags'=>[],
                    'keys'=>[],
                ];
                $groups[$serverId]['countries'][$countryCode]=true;
                $groups[$serverId]['keys'][(string)($mapping['resource_key'] ?? '')]=true;
                foreach (ProductGroup::variants($resource) as $variant) {
                    $groups[$serverId]['tags'][$variant['tag']]=true;
                }
            }

            if (!$groups) {
                return $this->complete($started,[
                    'state'=>'no_change',
                    'added_count'=>0,
                    'pending_count'=>0,
                    'scanned_product_count'=>0,
                    'request_count'=>0,
                    'message'=>$skipped
                        ? '没有可自动检查的城市线路商品；已跳过 '.$skipped.' 个旧版或异常映射。'
                        : '尚未导入城市线路商品，本次未请求上游。',
                ]);
            }

            foreach ($groups as $serverId=>$group) {
                try {
                    $client=call_user_func($this->clientFactory,$serverId);
                    $tags=$this->tags($client->tags(),array_keys($group['tags']));
                    $service=call_user_func($this->serviceFactory,$serverId,$client);
                } catch (\Throwable $e) {
                    $errors[]='接口 #'.$serverId.'：'.$this->safeMessage($e);
                    continue;
                }

                foreach (array_keys($group['countries']) as $countryCode) {
                    foreach ([1,2] as $ispType) {
                        foreach ($tags as $tag) {
                            if ($requests>=$this->maxRequests) {
                                $errors[]='本次请求达到安全上限，剩余商品未检查';
                                break 3;
                            }
                            $requests++;
                            try {
                                $preview=$service->preview([
                                    'countryCode'=>$countryCode,
                                    'ispType'=>$ispType,
                                    'tag'=>$tag,
                                ]);
                            } catch (\Throwable $e) {
                                $errors[]=$countryCode.' / ISP '.$ispType.'：'.$this->safeMessage($e);
                                continue;
                            }
                            foreach ($preview['rows'] as $row) {
                                $productId=(int)($row['existing_product_id'] ?? 0);
                                if ($productId<=0) continue;
                                $key=(string)($row['key'] ?? '');
                                $scannedProducts[$key!=='' ? $key : 'product-'.$productId]=true;
                                if (empty($row['new_variants']) || !is_array($row['new_variants'])) continue;
                                if ($key==='') continue;
                                $selection=$this->selectRoutes($row,$key,$seenVariants,$pricePending,$errors);
                                if (!$selection) continue;
                                foreach (array_chunk($selection,100) as $chunk) {
                                    try {
                                        $result=$service->append($preview['preview_token'],[[
                                            'key'=>$key,
                                            'variants'=>$chunk,
                                        ]]);
                                        $item=null;
                                        foreach (($result['items'] ?? []) as $candidate) {
                                            if (($candidate['key'] ?? '')===$key) { $item=$candidate; break; }
                                        }
                                        if (!$item) throw new \DomainException('追加线路未返回结果');
                                        $added+=(int)($item['appended'] ?? count($chunk));
                                    } catch (\Throwable $e) {
                                        $pending+=count($chunk);
                                        $errors[]='商品 #'.$productId.'：'.$this->safeMessage($e);
                                    }
                                }
                            }
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            $errors[]='任务终止：'.$this->safeMessage($e);
        }

        $pending+=$pricePending;
        if ($errors && $added===0) $state='failed';
        elseif ($errors || $pending>0) $state='partial';
        elseif ($added>0) $state='success';
        else $state='no_change';

        $message='本次检查 '.count($scannedProducts).' 个商品组，新增 '.$added.' 条线路';
        if ($pending>0) $message.='另有 '.$pending.' 条线路待人工处理';
        if ($pricePending>0) $message.='（固定售价低于新增线路成本）';
        $message.='。';
        if ($skipped>0) $message.='已跳过 '.$skipped.' 个旧版或异常映射。';
        if ($errors) {
            $message.='异常：'.implode('；',array_slice(array_values(array_unique($errors)),0,3));
            if (count($errors)>3) $message.='；另有 '.(count($errors)-3).' 条异常。';
        }

        return $this->complete($started,[
            'state'=>$state,
            'added_count'=>$added,
            'pending_count'=>$pending,
            'scanned_product_count'=>count($scannedProducts),
            'request_count'=>$requests,
            'error_code'=>$errors ? 'ROUTE_SYNC_'.$state : '',
            'message'=>$message,
        ]);
    }

    private function tags(array $raw,array $mappingTags)
    {
        $result=[];
        foreach (array_merge(['NONE'],$mappingTags) as $tag) {
            $code=CatalogRules::code((string)$tag);
            $result[$code]=true;
        }
        foreach ($raw as $tag) {
            if (!is_array($tag) || !isset($tag['code'])) {
                throw new \DomainException('上游渠道标签格式异常');
            }
            $code=CatalogRules::code((string)$tag['code']);
            $result[$code]=true;
            if (count($result)>200) throw new \DomainException('上游渠道标签超过安全上限');
        }
        return array_keys($result);
    }

    private function selectRoutes(array $row,$groupKey,array &$seen,&$pricePending,array &$errors)
    {
        $selected=[];
        $mode=(string)($row['pricing']['mode'] ?? 'profit_percent');
        $fixed=null;
        if ($mode==='fixed') {
            try {
                $fixed=CatalogRules::salePrice(
                    $row['pricing']['current_product_price'] ?? ($row['pricing']['value'] ?? null)
                );
            } catch (\Throwable $e) {
                $fixed=null;
            }
        }
        foreach ($row['new_variants'] as $variant) {
            if (!is_array($variant) || !is_string($variant['key'] ?? null)) continue;
            $variantKey=$variant['key'];
            if (isset($seen[$groupKey][$variantKey])) continue;
            $seen[$groupKey][$variantKey]=true;
            try {
                $cost=CatalogRules::upstreamPrice($variant['upstream_price'] ?? null);
                CatalogRules::currency($variant['currency'] ?? null);
            } catch (\Throwable $e) {
                $pricePending++;
                $errors[]='新增线路缺少可信成本或币种';
                continue;
            }
            if ($fixed===null && $mode==='fixed') {
                $pricePending++;
                $errors[]='固定价商品缺少可读取的当前售价';
                continue;
            }
            if ($fixed!==null && bccomp($cost,$fixed,2)>0) {
                $pricePending++;
                continue;
            }
            $selected[]=$variantKey;
        }
        return $selected;
    }

    private function complete($started,array $result)
    {
        $finished=(int)call_user_func($this->clock);
        $result['started_at']=$started;
        $this->repo->finish($result,$finished);
        $result['finished_at']=$finished;
        return $result;
    }

    private function safeMessage(\Throwable $e)
    {
        if (getenv('IPIPD_ROUTE_SYNC_DEBUG')==='1') {
            return get_class($e).': '.$e->getMessage().' @'.$e->getFile().':'.$e->getLine();
        }
        if ($e instanceof \DomainException || $e instanceof \InvalidArgumentException) {
            $message=trim(preg_replace('/[\x00-\x1f\x7f]/',' ',(string)$e->getMessage()));
            if ($message==='') return '上游或商品数据不符合同步要求';
            return function_exists('mb_substr') ? mb_substr($message,0,90,'UTF-8') : substr($message,0,270);
        }
        return '任务执行异常；请查看宝塔计划任务日志';
    }
}
