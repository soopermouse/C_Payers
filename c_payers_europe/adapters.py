"""Explicit national channel mappings to an authorized national billing software bridge.
The handoff is a CacheMed message, never represented as a native national wire format.
"""
import datetime as dt
import hashlib
import json
import re
from pathlib import Path

PROFILES=json.loads(Path(__file__).with_name('profiles.json').read_text())
EEA=set('AT BE BG HR CY CZ DK EE FI FR DE GR HU IE IS IT LV LI LT LU MT NL NO PL PT RO SK SI ES SE'.split())
UUID=re.compile(r'[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\Z')
REF=re.compile(r'[A-Za-z0-9][A-Za-z0-9_.:-]{7,119}\Z')
CODE=re.compile(r'[A-Za-z0-9][A-Za-z0-9_./-]{0,79}\Z')
HEX=re.compile(r'[a-f0-9]{64}\Z')
FIELDS=set('schema route_id connector channel payer_class service_country payer_country currency provider_ref payer_ref jurisdiction_ref contract_ref legal_ref spec_release gateway_ref model code_system national_code amount_minor quantity service_date reporting_period eligibility_ref subject_vault_ref evidence_digest settlement_target mapping_ref cross_border_authority_ref'.split())
CLAIM={'fee_for_service','episode_bundle'}
def require(ok,code):
    if not ok:raise ValueError(code)
def canonical(x):
    # All wire scalar references are restricted to ASCII on both sides.
    return json.dumps(x,sort_keys=True,separators=(',',':'),ensure_ascii=False,allow_nan=False).encode('utf-8')
def digest(x):return hashlib.sha256(canonical(x)).hexdigest()
def uuid(x):
    require(isinstance(x,str) and UUID.fullmatch(x),'invalid_uuid');return x
def ref(x):
    require(isinstance(x,str) and REF.fullmatch(x),'invalid_opaque_reference');return x
def hex_digest(x):
    require(isinstance(x,str) and HEX.fullmatch(x),'invalid_digest');return x
def validate_job(job):
    require(isinstance(job,dict) and set(job)=={'job_id','payload_digest','revision','mode','payload'},'closed_job_schema')
    uuid(job['job_id']);hex_digest(job['payload_digest'])
    require(type(job['revision']) is int and job['revision']>=1 and job['mode'] in ('file','gateway'),'invalid_job')
    p=job['payload'];require(isinstance(p,dict) and set(p)==FIELDS and p['schema']=='cachemed.c-payers.country-handoff.v1','closed_payload_schema')
    require(digest(p)==job['payload_digest'],'payload_digest_mismatch');uuid(p['route_id'])
    for k in ('provider_ref','payer_ref','jurisdiction_ref','contract_ref','legal_ref','spec_release','gateway_ref','eligibility_ref','mapping_ref'):ref(p[k])
    hex_digest(p['evidence_digest'])
    require(p['connector'] in PROFILES,'unknown_connector')
    profile=PROFILES[p['connector']];require(p['channel'] in profile['channels'],'unknown_channel')
    channel=profile['channels'][p['channel']]
    require(p['payer_class'] in channel['classes'] and p['model'] in channel['models'] and p['code_system'] in channel['systems'],'payer_model_codeset_mismatch')
    require(isinstance(p['national_code'],str) and CODE.fullmatch(p['national_code']),'invalid_national_code')
    require(p['service_country'] in EEA and p['payer_country'] in EEA,'not_eea')
    if p['connector']=='EEA':
        require(p['service_country']!=p['payer_country'],'cross_border_required');ref(p['cross_border_authority_ref'])
    else:
        require(p['service_country']==p['payer_country'] and p['cross_border_authority_ref'] is None,'domestic_scope_mismatch')
        require(p['connector']=='PRIVATE' or p['connector']==p['service_country'],'wrong_country')
    require(p['currency'] in {'EUR','RON','PLN','CZK','HUF','DKK','SEK','BGN'} and (profile['currency'] is None or p['currency']==profile['currency']),'wrong_currency')
    require(type(p['amount_minor']) is int and 1<=p['amount_minor']<=1000000000 and type(p['quantity']) is int and 1<=p['quantity']<=100000000,'invalid_amount_or_quantity')
    day=dt.date.fromisoformat(p['service_date']);require(day.isoformat()==p['service_date'] and day<=dt.datetime.now(dt.timezone.utc).date(),'invalid_service_date')
    expected=f'{day.year}Q{(day.month-1)//3+1}' if channel['interval']=='quarter' else day.strftime('%Y-%m')
    require(p['reporting_period']==expected,'reporting_period_mismatch')
    target='patient' if p['channel'] in ('mycarenet_eattest','directive') else 'provider'
    require(p['settlement_target']==target,'wrong_settlement_recipient')
    if p['model'] in CLAIM:
        require(p['quantity']==1,'claim_share_amount_not_unit_count');ref(p['subject_vault_ref'])
    else:
        require(p['subject_vault_ref'] is None and target=='provider' and day.day==1,'funding_not_patient_specific')
        if p['model']=='global_budget':require(p['quantity']==1,'budget_one_unit')
    return p

def national_destination(p):
    """Machine-routable, country-specific handoff metadata. Actual national IDs
    and clinical payloads are resolved only inside the authorized local gateway."""
    c,ch=p['connector'],p['channel']; base={'jurisdiction_ref':p['jurisdiction_ref'],'payer_ref':p['payer_ref'],'provider_ref':p['provider_ref'],'release_ref':p['spec_release']}
    if c=='RO':
        return dict(base,system='CNAS-PIAS',operation={'pias_ambulatory':'provider_service_report','pias_hospital':'hospital_episode_report','pias_pharmacy':'pharmaceutical_report','cnas_funding':'contract_funding_request'}[ch],cjas_contract_ref=p['contract_ref'],report_month=p['reporting_period'],requirement='registered_qualified_certificate_and_current_nomenclature')
    if c=='NL':
        return dict(base,system='VECOZO' if ch!='nl_contract_funding' else 'NL-contract-authority',operation={'vecozo_ambulatory':'vektis_claim','vecozo_dbc':'dbc_zorgproduct_claim','nl_contract_funding':'contract_funding_request'}[ch],agb_provider_ref=p['provider_ref'],uzovi_or_care_office_ref=p['payer_ref'],requirement='authorized_vecozo_or_contract_gateway')
    if c=='BE':
        return dict(base,system='MyCareNet' if ch.startswith('mycarenet') else 'BE-authority',operation={'mycarenet_efact':'eFact_third_party','mycarenet_eattest':'eAttest_patient_reimbursement','be_hospital':'hospital_billing','be_contract_funding':'contract_funding_request'}[ch],mutuality_ref=p['payer_ref'],inami_provider_ref=p['provider_ref'],payment_recipient=p['settlement_target'],requirement='authorized_belgian_billing_software')
    if c=='FR':
        return dict(base,system='SESAM-Vitale' if ch.startswith('sesam') else 'FR-authority',operation={'sesam_fse':'FSE_AMO','sesam_dre':'DRE_AMC','fr_hospital':'hospital_billing','fr_contract_funding':'contract_funding_request'}[ch],amo_amc_contract_ref=p['contract_ref'],professional_ref=p['provider_ref'],requirement='approved_or_homologated_billing_software')
    if c=='DE':
        return dict(base,system={'kv_kvdt':'KV-KVDT','sgb301_hospital':'SGB-V-301','de_private':'PKV-private','de_contract_funding':'DE-contract-authority'}[ch],operation={'kv_kvdt':'quarterly_ebm','sgb301_hospital':'hospital_billing','de_private':'private_fee_claim','de_contract_funding':'contract_funding_request'}[ch],billing_period=p['reporting_period'],kv_or_fund_ref=p['payer_ref'],requirement='authorized_kv_or_hospital_or_private_adapter')
    if c=='ES':
        return dict(base,system='ES-regional-health-authority',operation='regional_contract_funding' if ch.endswith('funding') else 'regional_service_claim',autonomous_community_ref=p['jurisdiction_ref'],regional_tariff_ref=p['mapping_ref'],requirement='regional_contract_and_interface')
    if c=='IT':
        return dict(base,system='IT-SSN-regional-authority',operation='regional_contract_funding' if ch.endswith('funding') else 'regional_service_claim',region_asl_ref=p['jurisdiction_ref'],regional_tariff_ref=p['mapping_ref'],requirement='regional_accreditation_and_interface')
    if c=='SE':
        return dict(base,system='SE-region-municipality',operation='regional_contract_funding' if ch.endswith('funding') else 'regional_service_claim',region_ref=p['jurisdiction_ref'],regional_tariff_ref=p['mapping_ref'],requirement='regional_contract_and_interface')
    if c=='EEA':
        return dict(base,system='authorized-competent-institution' if ch!='directive' else 'national-contact-patient-reimbursement',operation={'s2':'authorized_planned_treatment','ehic':'necessary_care_during_temporary_stay','directive':'patient_reimbursement_request'}[ch],treatment_country=p['service_country'],competent_country=p['payer_country'],authority_ref=p['cross_border_authority_ref'],payment_recipient=p['settlement_target'],requirement='institutional_exchange_not_public_eessi_access')
    if c=='PRIVATE':
        return dict(base,system='private-billing-authority',operation='private_invoice_on_existing_claim' if ch=='private_invoice' else 'private_contract_funding',sponsor_ref=p['payer_ref'],requirement='recorded_authority_or_sponsor_agreement')
    raise ValueError('unknown_connector')

def handoff(job):
    p=validate_job(job)
    return {'schema':'cachemed.c-payers.gateway-job.v1','job_id':job['job_id'],'payload_digest':job['payload_digest'],'revision':job['revision'],'payload':p,'destination':national_destination(p)}
