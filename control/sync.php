<?php
declare(strict_types=1);
use function CloudNAT\{pool,home,secretHome};
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
try {
    if (($_SERVER['SSL_CLIENT_VERIFY']??'')!=='SUCCESS' || ($_SERVER['REQUEST_METHOD']??'')!=='POST')
        throw new RuntimeException('unauthenticated');
    $cert=openssl_x509_read(rawurldecode($_SERVER['SSL_CLIENT_ESCAPED_CERT']??''));
    if (!$cert) throw new RuntimeException('bad certificate');
    $fingerprint=openssl_x509_fingerprint($cert,'sha256');
    $clients=json_decode(file_get_contents(secretHome().'/clients.json'),true,32,JSON_THROW_ON_ERROR);
    $node=$clients[$fingerprint]??null;
    if (!$node) throw new RuntimeException('unknown client');
    $raw=file_get_contents('php://input',false,null,0,65537);
    if (strlen($raw)>65536) throw new RuntimeException('request too large');
    $request=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
    if (($request['node']??null)!==$node) throw new RuntimeException('wrong node');
    if (in_array($request['action'],['pull','guests'],true)) {
        $payload=json_encode($request['action']==='pull'?pool()->snapshot($node)
            :pool()->guestFeed($node,$request['nonce']??''),JSON_THROW_ON_ERROR);
        $sig=sodium_crypto_sign_detached($payload,file_get_contents(secretHome().'/signing.key'));
        echo json_encode(['payload'=>base64_encode($payload),'signature'=>base64_encode($sig)]);
    } elseif ($request['action']==='receipt' && is_bool($request['ok'])) {
        pool()->acknowledge($node,$request['revision'],$request['digest'],$request['ok'],$request['metrics']??[]);
        echo '{"accepted":true}';
    } else throw new RuntimeException('bad request');
} catch(Throwable $e) {
    http_response_code(403);
    echo '{"accepted":false}';
}
