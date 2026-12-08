<?php
namespace App\Services;

use RuntimeException;

/** Common model endpoint validation and safe transport for administrator-configured APIs. */
final class ModelEndpoint
{
    public static function parse(string $base):array
    {
        $base=rtrim(trim($base),'/');
        if(!preg_match('~^https://(?:[a-zA-Z0-9.-]+|\[[a-fA-F0-9:]+\])(?::[0-9]{1,5})?(?:/[A-Za-z0-9._/-]*)?$~D',$base))
            throw new RuntimeException('请填写 HTTPS API Base URL；不支持账号密码、查询参数或片段');
        $parts=parse_url($base);
        if(!is_array($parts)||empty($parts['host']))
            throw new RuntimeException('API 地址格式无效');
        $host=strtolower((string)$parts['host']);
        $ip=trim($host,'[]');
        $port=(int)($parts['port']??443);
        if($port<1||$port>65535)
            throw new RuntimeException('API 端口必须在 1–65535 之间');
        $literal=filter_var($ip,FILTER_VALIDATE_IP)!==false;
        if($literal){
            if(!self::isPublicIp($ip))
                throw new RuntimeException('API 地址不能使用内网、回环或保留 IP');
        }elseif(!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$host)
            ||str_ends_with($host,'.local')||str_ends_with($host,'.localhost')
            ||str_ends_with($host,'.internal')){
            throw new RuntimeException('API 地址必须是有效公网域名或公网 IP');
        }
        $path=(string)($parts['path']??'');
        if(preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$path))
            throw new RuntimeException('API 路径不能包含相对目录');
        $origin='https://'.$host.($port===443?'':':'.$port);
        return ['base'=>$origin.$path,'origin'=>$origin,'host'=>$host,'port'=>$port,'ip'=>$literal?$ip:null];
    }

    public static function isPublicIp(string $ip):bool
    {
        if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE))return false;
        // Reject multicast and IPv4-mapped addresses, which are not valid public API origins.
        $packed=inet_pton($ip);
        if($packed===false)return false;
        if(strlen($packed)===4)
            return ord($packed[0])<224 && !(ord($packed[0])===100 && (ord($packed[1])&192)===64);
        if(strlen($packed)===16)
            return (ord($packed[0])&224)===32 && !str_starts_with($packed,str_repeat("\0",10)."\xff\xff")
                && !str_starts_with($packed,"\x20\x02");
        return false;
    }

    public static function options(array $endpoint):array
    {
        if(!extension_loaded('curl')||!function_exists('curl_init')||!function_exists('curl_version')||!defined('CURLOPT_RESOLVE'))
            throw new RuntimeException('当前 PHP 运行环境缺少可用的 cURL 扩展，请检查网站 PHP-FPM 配置');
        // Literal addresses need no DNS lookup. For names, reject any
        // non-public answer and pin the validated resolution for the request.
        // Guzzle 8 rejects raw CURLOPT_PROXY even when it agrees with the
        // first-class proxy option. An explicit empty proxy disables environment
        // proxies without interfering with DNS pinning or certificate checks.
        if($endpoint['ip']!==null)return ['verify'=>true,'proxy'=>''];
        $records=@dns_get_record($endpoint['host'],DNS_A|DNS_AAAA);
        if(!is_array($records)||!$records)
            throw new RuntimeException('API 域名 DNS 解析失败，请检查域名及服务器网络');
        $public=[];
        foreach($records as $record){
            $ip=$record['ip']??$record['ipv6']??null;
            if(!$ip)continue;
            if(!self::isPublicIp($ip))
                throw new RuntimeException('API 域名解析到内网或保留地址，已阻止访问');
            $public[]=$ip;
        }
        if(!$public)throw new RuntimeException('API 域名没有可用的公网 DNS 记录');
        // Prefer IPv4 where both families are available for IPv4-only servers.
        $public=array_values(array_unique($public));
        usort($public,static fn($a,$b)=>(int)str_contains($a,':')<=>(int)str_contains($b,':'));
        $addresses=array_map(static fn($ip)=>str_contains($ip,':')?'['.$ip.']':$ip,$public);
        // libcurl 7.59+ supports several validated addresses in one RESOLVE
        // entry. This permits address fallback without unpinned DNS requests.
        $version=curl_version();
        $address=($version['version_number']??0)>=0x073b00
            ?implode(',',array_slice($addresses,0,8)):$addresses[0];
        return ['verify'=>true,'proxy'=>'','curl'=>[
            CURLOPT_RESOLVE=>[$endpoint['host'].':'.$endpoint['port'].':'.$address],
        ]];
    }
}
