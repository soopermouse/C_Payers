<?php
declare(strict_types=1);
namespace App\CPayers\Application;
use App\Claims\Application\ClaimPolicy;
final class PayerRules {
    public const EEA=['AT','BE','BG','HR','CY','CZ','DK','EE','FI','FR','DE','GR','HU','IE','IS','IT','LV','LI','LT','LU','MT','NL','NO','PL','PT','RO','SK','SI','ES','SE'];
    public const PROVIDERS=['hospital','clinic','general_practice','pharmacy','laboratory','imaging','care_provider','other'];
    public const STAFF=['owner','administrator','billing','auditor'];
    public const ADMIN=['owner','administrator'];
    public const FINANCE=['owner','administrator','billing'];
    public static function enabled():bool{return ($_SERVER['CACHEMED_CPAYERS_ENABLED']??$_ENV['CACHEMED_CPAYERS_ENABLED']??getenv('CACHEMED_CPAYERS_ENABLED'))==='1';}
    public static function require(bool $ok,int $status,string $code):void{if(!$ok)throw new PayerException($status,$code);}
    public static function uuid(mixed $v):string{self::require(is_string($v)&&preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D',$v)===1,422,'uuid_required');return $v;}
    public static function fields(array $b,array $expected):void{$keys=array_keys($b);sort($keys);sort($expected);self::require($keys===$expected,422,'invalid_fields');}
    public static function ref(mixed $v):string{self::require(is_string($v)&&preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{7,119}$/D',$v)===1,422,'opaque_reference_required');return $v;}
    public static function choice(mixed $v,array $choices):string{self::require(is_string($v)&&in_array($v,$choices,true),422,'invalid_choice');return $v;}
    public static function confirm(mixed $v):void{self::require($v===true,422,'explicit_confirmation_required');}
    public static function amount(mixed $v):int{self::require(is_int($v)&&$v>0&&$v<=1000000000,422,'invalid_minor_amount');return $v;}
    public static function currency(mixed $v):string{self::require(is_string($v)&&in_array($v,['EUR','RON','PLN','CZK','HUF','DKK','SEK','BGN'],true),422,'unsupported_currency');return ClaimPolicy::currency($v);}
    public static function service(mixed $v):string{self::require(is_string($v)&&preg_match('/^[A-Z0-9._-]{2,45}$/D',$v)===1,422,'invalid_service_code');return $v;}
    public static function date(mixed $v):string{
        self::require(is_string($v)&&preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$v)===1,422,'date_required');
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v,new \DateTimeZone('UTC'));
        self::require($d!==false&&$d->format('Y-m-d')===$v,422,'invalid_date');return $v;
    }
    public static function month(mixed $v):string{self::require(is_string($v)&&preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$v)===1,422,'invalid_month');return $v;}
    public static function limit(int $offset):void{self::require($offset>=0&&$offset<=1000000,422,'invalid_page');}
}
