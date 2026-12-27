<?php
declare(strict_types=1);
namespace App\CPayersEurope\Application;
use App\CPayers\Application\PayerRules as R;
/** Each channel is a contract for an authorized NATIONAL intermediary, not a fictional public API. */
final class EuropeCatalogue {
 public const FUNDING=['capitation','global_budget','programme','capacity','performance','per_diem'];
 public const CLAIM=['fee_for_service','episode_bundle'];
 public const CROSS=['s2','ehic','directive'];
 public const CLASSES=['public_authority','statutory_insurance','private_insurance','self_pay','private_sponsor'];
 public const EEA=R::EEA;
 public const PROFILES=[
  'RO'=>['name'=>'Romania','authority'=>'CNAS / CJAS','currency'=>'RON','channels'=>[
   'pias_ambulatory'=>['systems'=>['CNAS_NOMENCLATURE'],'models'=>['fee_for_service'],'classes'=>['public_authority','statutory_insurance'],'interval'=>'month'],
   'pias_hospital'=>['systems'=>['RO_DRG','CNAS_NOMENCLATURE'],'models'=>['episode_bundle','fee_for_service'],'classes'=>['public_authority','statutory_insurance'],'interval'=>'month'],
   'pias_pharmacy'=>['systems'=>['CNAS_MEDICINES'],'models'=>['fee_for_service'],'classes'=>['public_authority','statutory_insurance'],'interval'=>'month'],
   'cnas_funding'=>['systems'=>['CNAS_CONTRACT'],'models'=>self::FUNDING,'classes'=>['public_authority','statutory_insurance'],'interval'=>'month']]],
  'NL'=>['name'=>'Netherlands','authority'=>'VECOZO / Vektis','currency'=>'EUR','channels'=>[
   'vecozo_ambulatory'=>['systems'=>['VEKTIS_PRESTATIE'],'models'=>['fee_for_service'],'classes'=>['statutory_insurance','private_insurance'],'interval'=>'month'],
   'vecozo_dbc'=>['systems'=>['NZA_DBC_ZORGPRODUCT'],'models'=>['episode_bundle'],'classes'=>['statutory_insurance','private_insurance'],'interval'=>'month'],
   'nl_contract_funding'=>['systems'=>['NZA_CONTRACT'],'models'=>self::FUNDING,'classes'=>['public_authority','statutory_insurance','private_insurance'],'interval'=>'month']]],
  'BE'=>['name'=>'Belgium','authority'=>'INAMI / RIZIV / MyCareNet','currency'=>'EUR','channels'=>[
   'mycarenet_efact'=>['systems'=>['INAMI_NOMENCLATURE'],'models'=>['fee_for_service'],'classes'=>['statutory_insurance','public_authority'],'interval'=>'month'],
   'mycarenet_eattest'=>['systems'=>['INAMI_NOMENCLATURE'],'models'=>['fee_for_service'],'classes'=>['self_pay'],'interval'=>'month'],
   'be_hospital'=>['systems'=>['INAMI_HOSPITAL_CONTRACT'],'models'=>['episode_bundle','fee_for_service'],'classes'=>['public_authority','statutory_insurance'],'interval'=>'month'],
   'be_contract_funding'=>['systems'=>['INAMI_CONTRACT'],'models'=>self::FUNDING,'classes'=>['public_authority','statutory_insurance'],'interval'=>'month']]],
  'FR'=>['name'=>'France','authority'=>'Assurance Maladie / SESAM-Vitale','currency'=>'EUR','channels'=>[
   'sesam_fse'=>['systems'=>['FR_CCAM','FR_NGAP','FR_NABM','FR_LPP','FR_CIP'],'models'=>['fee_for_service'],'classes'=>['public_authority','statutory_insurance'],'interval'=>'month'],
   'sesam_dre'=>['systems'=>['FR_CCAM','FR_NGAP','FR_NABM','FR_LPP','FR_CIP'],'models'=>['fee_for_service'],'classes'=>['private_insurance','statutory_insurance'],'interval'=>'month'],
   'fr_hospital'=>['systems'=>['FR_GHS','FR_HOSPITAL_CONTRACT'],'models'=>['episode_bundle','fee_for_service'],'classes'=>['public_authority','statutory_insurance'],'interval'=>'month'],
   'fr_contract_funding'=>['systems'=>['FR_CONTRACT'],'models'=>self::FUNDING,'classes'=>['public_authority','statutory_insurance','private_insurance'],'interval'=>'month']]],
  'DE'=>['name'=>'Germany','authority'=>'KV / GKV / PKV','currency'=>'EUR','channels'=>[
   'kv_kvdt'=>['systems'=>['DE_EBM'],'models'=>['fee_for_service'],'classes'=>['statutory_insurance'],'interval'=>'quarter'],
   'sgb301_hospital'=>['systems'=>['DE_DRG','DE_HOSPITAL_CONTRACT'],'models'=>['episode_bundle','fee_for_service'],'classes'=>['statutory_insurance','public_authority'],'interval'=>'month'],
   'de_private'=>['systems'=>['DE_GOAE','DE_GOZ'],'models'=>['fee_for_service'],'classes'=>['private_insurance','self_pay'],'interval'=>'month'],
   'de_contract_funding'=>['systems'=>['DE_CONTRACT'],'models'=>self::FUNDING,'classes'=>['public_authority','statutory_insurance','private_insurance'],'interval'=>'month']]],
  'ES'=>['name'=>'Spain','authority'=>'Regional health service / SNS','currency'=>'EUR','channels'=>[
   'es_regional_services'=>['systems'=>['ES_REGIONAL_CATALOGUE'],'models'=>['fee_for_service','episode_bundle'],'classes'=>['public_authority','statutory_insurance','private_insurance'],'interval'=>'month'],
   'es_regional_funding'=>['systems'=>['ES_REGIONAL_CONTRACT'],'models'=>self::FUNDING,'classes'=>['public_authority','statutory_insurance'],'interval'=>'month']]],
  'IT'=>['name'=>'Italy','authority'=>'SSN / regional authority / ASL','currency'=>'EUR','channels'=>[
   'it_regional_services'=>['systems'=>['IT_REGIONAL_TARIFF','IT_DRG'],'models'=>['fee_for_service','episode_bundle'],'classes'=>['public_authority','statutory_insurance','private_insurance'],'interval'=>'month'],
   'it_regional_funding'=>['systems'=>['IT_REGIONAL_CONTRACT'],'models'=>self::FUNDING,'classes'=>['public_authority','statutory_insurance'],'interval'=>'month']]],
  'SE'=>['name'=>'Sweden','authority'=>'Region / municipality','currency'=>'SEK','channels'=>[
   'se_regional_services'=>['systems'=>['SE_REGIONAL_TARIFF','SE_DRG'],'models'=>['fee_for_service','episode_bundle'],'classes'=>['public_authority','statutory_insurance','private_insurance'],'interval'=>'month'],
   'se_regional_funding'=>['systems'=>['SE_REGIONAL_CONTRACT'],'models'=>self::FUNDING,'classes'=>['public_authority','statutory_insurance'],'interval'=>'month']]],
  'EEA'=>['name'=>'Cross-border','authority'=>'Authorized competent institutions / patient reimbursement','currency'=>null,'channels'=>[
   's2'=>['systems'=>['TREATMENT_COUNTRY_CODE'],'models'=>['fee_for_service','episode_bundle'],'classes'=>['public_authority','statutory_insurance'],'interval'=>'month'],
   'ehic'=>['systems'=>['TREATMENT_COUNTRY_CODE'],'models'=>['fee_for_service','episode_bundle'],'classes'=>['public_authority','statutory_insurance'],'interval'=>'month'],
   'directive'=>['systems'=>['TREATMENT_COUNTRY_CODE'],'models'=>['fee_for_service','episode_bundle'],'classes'=>['self_pay'],'interval'=>'month']]],
  'PRIVATE'=>['name'=>'Private funding','authority'=>'Patient / sponsor / contracted insurer','currency'=>null,'channels'=>[
   'private_invoice'=>['systems'=>['REVIEWED_PRIVATE_TARIFF'],'models'=>['fee_for_service','episode_bundle'],'classes'=>['self_pay','private_sponsor','private_insurance'],'interval'=>'month'],
   'private_contract'=>['systems'=>['REVIEWED_PRIVATE_CONTRACT'],'models'=>self::FUNDING,'classes'=>['private_insurance','private_sponsor'],'interval'=>'month']]]
 ];
 public static function profile(string $connector,string $channel,string $class):array{
  R::require(isset(self::PROFILES[$connector]['channels'][$channel]),422,'unknown_connector_channel');
  $p=self::PROFILES[$connector]['channels'][$channel];R::require(in_array($class,$p['classes'],true),422,'wrong_payer_class_for_channel');return $p;
 }
 public static function validate(array $route,string $model,string $system):array{
  $p=self::profile($route['connector'],$route['channel'],$route['payer_class']);
  R::require(in_array($model,$p['models'],true)&&in_array($system,$p['systems'],true),422,'model_or_codeset_not_supported');return $p;
 }
 public static function code(mixed $v):string{R::require(is_string($v)&&preg_match('/^[A-Za-z0-9][A-Za-z0-9_.\/-]{0,79}$/D',$v)===1,422,'national_code_required');return $v;}
 public static function amount(int $unit,int $quantity):int{R::require($quantity>=1&&$quantity<=100000000&&$unit>0&&$unit<=intdiv(1000000000,$quantity),422,'funding_amount_out_of_range');return $unit*$quantity;}
 public static function quantity(mixed $v):int{R::require(is_int($v)&&$v>=1&&$v<=100000000,422,'quantity_out_of_range');return $v;}
 public static function period(string $day,string $interval):string{if($interval==='quarter')return substr($day,0,4).'Q'.(intdiv((int)substr($day,5,2)-1,3)+1);return substr($day,0,7);}
}
