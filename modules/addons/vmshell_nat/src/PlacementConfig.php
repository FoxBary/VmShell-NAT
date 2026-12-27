<?php
declare(strict_types=1);
namespace CloudNAT;

final class PlacementConfig
{
    public static function project(array $nodes): array
    {
        $result = [];
        foreach ($nodes as $name => $node) {
            $products = array_values($node['products']);
            sort($products, SORT_NUMERIC);
            $result[$name] = [
                'server' => $node['server'],
                'products' => $products,
                'subnet' => $node['subnet'],
            ];
        }
        ksort($result, SORT_STRING);
        return $result;
    }

    public static function digest(array $nodes): string
    {
        return hash('sha256', json_encode(self::project($nodes), JSON_THROW_ON_ERROR));
    }
}
