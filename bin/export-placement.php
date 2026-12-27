<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
require __DIR__.'/../control/SolusInventory.php';
use CloudNAT\PlacementConfig;
umask(0027);

try {
    $home = CloudNAT\home();
    $dbFile = $home.'/leases.sqlite';
    if (!is_file($dbFile) || is_link($dbFile)) throw new RuntimeException('Missing control database');
    // Open a consistent read-only snapshot without bootstrapping or migrating the controller.
    $db = new SQLite3($dbFile, SQLITE3_OPEN_READONLY);
    $db->enableExceptions(true);
    $db->busyTimeout(3000);
    $nodes = json_decode(file_get_contents($home.'/config.json'),true,32,JSON_THROW_ON_ERROR)['nodes'];
    $db->exec('BEGIN');
    $registered=$db->query('SELECT node,layout FROM cn_registry ORDER BY node');
    while ($row=$registered->fetchArray(SQLITE3_ASSOC)) {
        if (isset($nodes[$row['node']])) throw new RuntimeException('Duplicate node');
        $nodes[$row['node']]=json_decode($row['layout'],true,32,JSON_THROW_ON_ERROR);
    }
    $rows = $db->query('SELECT node,after_json FROM cn_profiles WHERE id IN (SELECT MAX(id) FROM cn_profiles GROUP BY node)');
    while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
        $name = $row['node'];
        if (!isset($nodes[$name])) throw new RuntimeException('Unknown node profile');
        $nodes[$name] = array_replace($nodes[$name],json_decode($row['after_json'],true,32,JSON_THROW_ON_ERROR));
    }
    $db->exec('COMMIT');
    if (!$nodes) throw new RuntimeException('No nodes');
    $doc = ['nodes'=>PlacementConfig::project($nodes)];
    if ($argc === 1) {
        echo json_encode($doc,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
    } elseif ($argc === 2 && basename($argv[1]) === 'config.json' && realpath(dirname($argv[1])) !== realpath($home)) {
        CloudNAT\SolusInventory::publish($argv[1],$doc);
    } else {
        throw new RuntimeException('Invalid destination');
    }
} catch (Throwable $e) {
    fwrite(STDERR,"Placement export failed. Verify control data and SQLite3 access.\n");
    exit(1);
}
