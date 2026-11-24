<?php
namespace server\ipipd\lib;

interface CatalogRepository
{
    public function savePreview($hash, array $payload, $expires);
    public function transaction(callable $callback);
    public function lockPreview($hash);
    public function lockSource($serverId, $fingerprint);
    public function findMapping($key);
    public function createProduct(array $item);
    public function saveMapping(array $mapping);
    public function migrateMapping($sourceKey, array $mapping);
    public function appendMapping($key, $productId, array $resource, array $prices, $availableCount);
    public function completePreview($hash, array $result);
    public function attachClientMenu($serverId, array $productIds, $menuId);
}
