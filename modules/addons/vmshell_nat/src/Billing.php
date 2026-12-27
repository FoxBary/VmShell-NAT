<?php
declare(strict_types=1);
namespace CloudNAT;
use PDO;
use RuntimeException;
use WHMCS\Database\Capsule;

final class Billing
{
    public static function required(int $product):bool
    {
        $products=preg_split('/[,\s]+/',trim(getenv('CLOUDNAT_PAID_PRODUCTS')?:''),-1,PREG_SPLIT_NO_EMPTY);
        return $product>0 && in_array((string)$product,$products,true);
    }

    public static function verify(object $s,?PDO $db=null):array
    {
        $db??=Capsule::connection()->getPdo();
        $q=$db->prepare("SELECT o.id AS order_id,i.id AS invoice_id
            FROM tblhosting h JOIN tblorders o ON o.id=h.orderid AND o.userid=h.userid
            JOIN tblinvoices i ON i.id=o.invoiceid AND i.userid=h.userid
            JOIN tblinvoiceitems t ON t.invoiceid=i.id AND t.userid=h.userid
                AND t.type='Hosting' AND t.relid=h.id
            WHERE h.id=? AND h.userid=? AND h.packageid=? AND h.server=?
                AND h.domainstatus IN ('Pending','Active') AND o.status IN ('Pending','Active')
                AND i.status='Paid' AND i.total>0 AND t.amount>0 AND i.id>0 AND o.id>0 LIMIT 2");
        $q->execute([(int)$s->id,(int)$s->userid,(int)$s->packageid,(int)$s->server]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1) throw new RuntimeException('Initial paid invoice not verified');
        return ['order_id'=>(int)$rows[0]['order_id'],'invoice_id'=>(int)$rows[0]['invoice_id']];
    }
}
