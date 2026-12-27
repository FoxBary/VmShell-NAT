<?php
declare(strict_types=1);
namespace CloudNAT;

final class AdminAccess
{
    public const LABELS=['owner'=>'主管理员','operations'=>'任务运维','security'=>'安全策略',
        'catalog'=>'套餐管理','network'=>'网络部署','viewer'=>'只读审计'];
    private const RIGHTS=['move-preview'=>'owner','move-hold'=>'owner','move-drain'=>'owner','move-cancel'=>'owner','move-abort'=>'owner','move-transfer'=>'owner','rebind'=>'owner','outlet-preview'=>'network','outlet-commit'=>'network','register-preview'=>'owner','register'=>'owner','archive'=>'owner','restore'=>'owner','maintenance'=>'owner','retry'=>'operations','guard'=>'security','plan'=>'catalog','reset-plan'=>'catalog',
        'ipv6'=>'network','preview'=>'network','rollback'=>'network','commit'=>'network','policy'=>'owner'];

    public static function role(int $id):string
    {
        $path=getenv('CLOUDNAT_ADMIN_ACCESS') ?: '/etc/cloudnat-admin/access.json';
        clearstatcache(true,$path);
        if ($id<1 || !str_starts_with($path,'/') || !is_file($path) || is_link($path) ||
            !is_readable($path) || filesize($path)>65536 || (fileperms($path)&0022) ||
            (fileperms(dirname($path))&0022)) return 'viewer';
        try {
            $roles=json_decode(file_get_contents($path),true,4,JSON_THROW_ON_ERROR);
            if (!is_array($roles)) return 'viewer';
            foreach ($roles as $key=>$role)
                if (!is_int($key) || $key<1 || !is_string($role) || !isset(self::LABELS[$role])) return 'viewer';
            return $roles[$id]??'viewer';
        } catch (\Throwable $e) {return 'viewer';}
    }

    public static function allowed(string $role,string $action):bool
    {
        return isset(self::RIGHTS[$action]) && ($role==='owner'||self::RIGHTS[$action]===$role);
    }

    public static function action(array $post):string
    {
        if (isset($post['cn_retry'])) {
            return isset($post['cn_policy']) || isset($post['cn_action']) ||
                !is_scalar($post['cn_retry']) || !preg_match('/^[1-9][0-9]{0,15}$/D',(string)$post['cn_retry'])?'invalid':'retry';
        }
        $key=$post['cn_action']??'policy';
        return is_string($key) && $key!=='retry' && isset(self::RIGHTS[$key])?$key:'invalid';
    }
}

trait AdminAudit
{
    public function beginRequest(int $admin,string $role,string $action,string $target,string $result):int
    {
        $this->query('INSERT INTO cn_admin_log(at,admin,role,action,target,result) VALUES(?,?,?,?,?,?)',
            [time(),$admin,$role,$action,$target,$result]);
        return (int)$this->db->lastInsertId();
    }

    public function endRequest(int $id,bool $ok):void
    {
        $this->query("UPDATE cn_admin_log SET result=? WHERE id=? AND result='started'",[$ok?'accepted':'failed',$id]);
    }

    public function adminHistory():array
    {
        return $this->query('SELECT * FROM cn_admin_log ORDER BY id DESC LIMIT 100');
    }
}
