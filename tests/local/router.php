<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli-server' || getenv('CLOUDNAT_DEMO')!=='1' ||
    $_SERVER['REMOTE_ADDR']!=='127.0.0.1' || $_SERVER['HTTP_HOST']!=='127.0.0.1:'.$_SERVER['SERVER_PORT'] ||
    $_SERVER['REQUEST_URI']!=='/' || !in_array($_SERVER['REQUEST_METHOD'],['GET','POST'],true)) {
    http_response_code(404); exit;
}
$scriptNonce=base64_encode(random_bytes(24));
header("Content-Security-Policy: default-src 'none'; connect-src 'self'; script-src 'nonce-$scriptNonce'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Cache-Control: no-store');
session_save_path(getenv('CLOUDNAT_HOME'));
session_name('cloudnat_demo_'.$_SERVER['SERVER_PORT']);
session_start(['cookie_samesite'=>'Strict','cookie_httponly'=>true,'use_strict_mode'=>true]);
define('WHMCS',true);
require __DIR__.'/../../modules/addons/vmshell_nat/vmshell_nat.php';
$_SESSION['adminid']=1;
echo '<!doctype html><html lang="zh"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>CloudNAT · 本机沙盒</title><body style="background:#f3f6fa;font:14px system-ui;margin:20px"><b>本机沙盒 · cn01 有模拟客户，cn02 可试改地址池 · 关闭后不保留数据</b>';
ob_start();
vmshell_nat_output([]);
echo str_replace('<script>','<script nonce="'.$scriptNonce.'">',ob_get_clean());
echo '</body></html>';
