<?php
// Included by purchase-tests.php. Dedicated random fixture DB; no real credentials or HTTP.
use think\facade\Db;
use server\ipipd\logic\ProductPricing;
$test('P01 new import has no price source and rejects native zero pricing',function(){
    $p=Db::name('product')->where('id',5)->find();$m=Db::name('module_ipipd_product')->where('product_id',5)->find();
    try {
        Db::name('module_ipipd_product')->where('product_id',5)->update(['prices'=>'[]']);
        Db::name('product')->where('id',5)->update(['price'=>'0.00','cycle'=>'待定价']);
        rejectP(function(){ProductPricing::quote(Db::name('product')->where('id',5)->find());});
        rejectP(function(){$m=Db::name('module_ipipd_product')->where('product_id',5)->find();ProductPricing::quoteMapped(Db::name('product')->where('id',5)->find(),$m,30);});
    } finally { Db::name('product')->where('id',5)->update($p);Db::name('module_ipipd_product')->where('product_id',5)->update($m); }
});
$test('P02 native price and cycle are the single future quote source',function(){
    $p=Db::name('product')->where('id',5)->find();$m=Db::name('module_ipipd_product')->where('product_id',5)->find();
    try {
        Db::name('module_ipipd_product')->where('product_id',5)->update(['prices'=>'[]']);
        Db::name('product')->where('id',5)->update(['price'=>'25.50','cycle'=>'30 天']);
        eqP(ProductPricing::quote(Db::name('product')->where('id',5)->find()),['days'=>30,'price'=>'25.50','cycle'=>'30 天']);
        rejectP(function(){ProductPricing::quote(Db::name('product')->where('id',5)->find(),60);});
        Db::name('product')->where('id',5)->update(['price'=>'48.00','cycle'=>'60 天']);
        eqP(ProductPricing::quote(Db::name('product')->where('id',5)->find(),60)['price'],'48.00');
    } finally { Db::name('product')->where('id',5)->update($p);Db::name('module_ipipd_product')->where('product_id',5)->update($m); }
});
$test('P03 native display-price edits do not change frozen purchase or renewal snapshots',function()use($service,$gateway,$clock){
    $p=Db::name('product')->where('id',5)->find();$m=Db::name('module_ipipd_product')->where('product_id',5)->find();
    try {
        Db::name('module_ipipd_product')->where('product_id',5)->update(['prices'=>'[]']);
        Db::name('product')->where('id',5)->update(['price'=>'20.00','cycle'=>'30 天']);
        list($o,$h)=fixtureP($service);$snap=Db::name('module_ipipd_snapshot')->where('host_id',$h)->find();
        Db::name('product')->where('id',5)->update(['price'=>'29.00','cycle'=>'30 天']);
        eqP(json_decode(Db::name('module_ipipd_snapshot')->where('host_id',$h)->value('payload'),true)['unit_price'],'20.00');
        eqP(ProductPricing::quote(Db::name('product')->where('id',5)->find())['price'],'29.00');
    } finally { Db::name('product')->where('id',5)->update($p);Db::name('module_ipipd_product')->where('product_id',5)->update($m); }
});
$test('P04 module getPriceCycle reflects native product fields and has no second pricing UI',function(){
    $p=Db::name('product')->where('id',5)->find();$m=Db::name('module_ipipd_product')->where('product_id',5)->find();
    try {
        Db::name('product')->where('id',5)->update(['price'=>'23.50','cycle'=>'30 天']);
        eqP((new \server\ipipd\Ipipd())->getPriceCycle(['product'=>Db::name('product')->where('id',5)->find()]),['price'=>'23.50','cycle'=>'30 天']);
    } finally { Db::name('product')->where('id',5)->update($p);Db::name('module_ipipd_product')->where('product_id',5)->update($m); }
});
$test('P05 legacy price table is used only for the old empty-price marker',function(){
    $p=Db::name('product')->where('id',5)->find();$m=Db::name('module_ipipd_product')->where('product_id',5)->find();
    try {
        Db::name('product')->where('id',5)->update(['price'=>'0.00','cycle'=>'待定价']);
        Db::name('module_ipipd_product')->where('product_id',5)->update(['prices'=>json_encode([30=>'20.00'])]);
        eqP(ProductPricing::quoteMapped(Db::name('product')->where('id',5)->find(),Db::name('module_ipipd_product')->where('product_id',5)->find(),30)['price'],'20.00');
        Db::name('product')->where('id',5)->update(['price'=>'0.00','cycle'=>'30 天']);
        rejectP(function(){$m=Db::name('module_ipipd_product')->where('product_id',5)->find();ProductPricing::quoteMapped(Db::name('product')->where('id',5)->find(),$m,30);});
    } finally { Db::name('product')->where('id',5)->update($p);Db::name('module_ipipd_product')->where('product_id',5)->update($m); }
});
