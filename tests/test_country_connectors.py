import base64
import datetime as dt
import hashlib
import json
import os
import re
import tempfile
import unittest
import uuid as U
from pathlib import Path
from unittest.mock import patch
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey
from cryptography.hazmat.primitives.serialization import Encoding,PublicFormat
from cryptography.exceptions import InvalidSignature
from c_payers_europe import adapters as ad
from c_payers_europe.transport import sign,verify,sign_receipt,verify_receipt,public_key,result,private_file,private_dir,exact_file,Client,NoRedirect
from c_payers_europe.worker import run,import_receipt,validate_config
from c_payers_europe.bridge_receipt import receipt

DAY='2020-02-29'
KEY=bytes.fromhex('12'*32)
def uid():return str(U.uuid4())
def pubstr(key):return base64.b64encode(key.public_key().public_bytes(Encoding.Raw,PublicFormat.Raw)).decode()
def job(connector='RO',channel='pias_ambulatory',model=None,klass=None,mode='file',route=None):
    p=ad.PROFILES[connector];ch=p['channels'][channel];model=model or ch['models'][0];klass=klass or ch['classes'][0]
    country=connector if connector not in ('EEA','PRIVATE') else 'NL';payer='RO' if connector=='EEA' else country
    obj={'schema':'cachemed.c-payers.country-handoff.v1','route_id':route or uid(),'connector':connector,'channel':channel,'payer_class':klass,'service_country':country,'payer_country':payer,'currency':p['currency'] or 'EUR','provider_ref':'PROVIDER-001','payer_ref':'PAYER-001','jurisdiction_ref':'JURISDICTION-001','contract_ref':'CONTRACT-001','legal_ref':'LAWFUL-AUTHORITY-001','spec_release':'REVIEWED-SPEC-001','gateway_ref':'GATEWAY-001','model':model,'code_system':ch['systems'][0],'national_code':'NATIONAL-1','amount_minor':3000,'quantity':1,'service_date':DAY if model in ad.CLAIM else '2020-02-01','reporting_period':'2020Q1' if ch['interval']=='quarter' else '2020-02','eligibility_ref':'ELIGIBILITY-001','subject_vault_ref':'VAULT-OPAQUE-001' if model in ad.CLAIM else None,'evidence_digest':'a'*64,'settlement_target':'patient' if channel in ('directive','mycarenet_eattest') else 'provider','mapping_ref':'MAPPING-001','cross_border_authority_ref':'CROSS-AUTH-001' if connector=='EEA' else None}
    return {'job_id':uid(),'payload_digest':ad.digest(obj),'revision':1,'mode':mode,'payload':obj}
def changed(j,**fields):
    p={**j['payload'],**fields};return {**j,'payload':p,'payload_digest':ad.digest(p)}
def config(route,priv,mode='file',spool=None):
    g=mode=='gateway'
    return {'core_origin':'https://core.example.invalid','route_id':route,'mode':mode,'gateway_origin':'https://gateway.example.invalid' if g else None,'gateway_path':'/national-handoff/v1' if g else None,'gateway_ref':'GATEWAY-001','receipt_public_key':pubstr(priv),'certificate':'/private/cert.pem' if g else None,'keyfile':'/private/key.pem' if g else None,'cafile':'/private/ca.pem' if g else None,'spool_dir':None if g else spool}

class Profiles(unittest.TestCase):
    def test_all_national_channels_and_models(self):
        n=0
        for country,p in ad.PROFILES.items():
            for channel,ch in p['channels'].items():
                for model in ch['models']:
                    for klass in ch['classes']:
                        with self.subTest(country=country,channel=channel,model=model,klass=klass):
                            h=ad.handoff(job(country,channel,model,klass))
                            self.assertTrue(h['destination']['operation']);self.assertEqual(h['payload']['model'],model)
                            self.assertNotIn('patient_id',h['payload']);self.assertNotIn('summary',h['payload'])
                            n+=1
        self.assertGreater(n,100)
        self.assertEqual(sum(len(x['channels']) for x in ad.PROFILES.values()),30)
    def test_php_catalogue_parity(self):
        p=Path(__file__).resolve().parents[1]/'cachemed-core/backend/src/CPayersEurope/Application/EuropeCatalogue.php'
        src=p.read_text();profiles={};funding=re.findall(r"'([^']+)'",re.search(r'public const FUNDING=\[(.*?)\];',src).group(1))
        for line in src.splitlines():
            m=re.match(r"  '([^']+)'=>\['name'=>'([^']+)','authority'=>'([^']+)','currency'=>(null|'[^']+'),'channels'=>\[",line)
            if m:
                key,name,authority,cur=m.groups();profile=profiles[key]={'name':name,'authority':authority,'currency':None if cur=='null' else cur.strip("'"),'channels':{}};continue
            m=re.match(r"   '([^']+)'=>\['systems'=>\[(.*?)\],'models'=>(self::FUNDING|\[.*?\]),'classes'=>\[(.*?)\],'interval'=>'([^']+)'\]",line)
            if m:
                channel,systems,models,classes,interval=m.groups()
                profile['channels'][channel]={'systems':re.findall(r"'([^']+)'",systems),'models':funding if models=='self::FUNDING' else re.findall(r"'([^']+)'",models),'classes':re.findall(r"'([^']+)'",classes),'interval':interval}
        self.assertEqual(profiles,ad.PROFILES)
    def test_wrong_country_currency_codeset(self):
        for field in [{'currency':'EUR'},{'service_country':'DE'},{'payer_country':'FR'},{'code_system':'DE_EBM'},{'payer_class':'private_sponsor'},{'reporting_period':'2020Q1'},{'national_code':'free text'},{'subject_vault_ref':None},{'cross_border_authority_ref':'CROSS-123456'}]:
            with self.subTest(field=field),self.assertRaises(ValueError):ad.handoff(changed(job(),**field))
    def test_invalid_money(self):
        for amt in (False,0,-1,1000000001,1.5,'1000'):
            with self.assertRaises(ValueError):ad.handoff(changed(job(),amount_minor=amt))
    def test_referral_no_raw_identifiers(self):
        j=job()
        for fields in ({'patient_id':uid()},{'summary':'private clinical text'},{'member_number':'1234'}):
            with self.assertRaises(ValueError):ad.handoff(changed(j,**fields))
    def test_eattest_vs_efact_recipient(self):
        self.assertEqual(ad.handoff(job('BE','mycarenet_eattest'))['destination']['payment_recipient'],'patient')
        self.assertEqual(ad.handoff(job('BE','mycarenet_efact'))['destination']['payment_recipient'],'provider')
        with self.assertRaises(ValueError):ad.handoff(changed(job('BE','mycarenet_eattest'),settlement_target='provider'))
    def test_eea_routes_distinct(self):
        for c in ('ehic','s2','directive'):
            j=job('EEA',c);self.assertEqual(ad.handoff(j)['payload']['settlement_target'],'patient' if c=='directive' else 'provider')
            with self.assertRaises(ValueError):ad.handoff(changed(j,payer_country=j['payload']['service_country']))
            with self.assertRaises(ValueError):ad.handoff(changed(j,cross_border_authority_ref=None))
    def test_funding_has_no_patient_and_budget_one_unit(self):
        j=job('RO','cnas_funding','global_budget');self.assertIsNone(ad.handoff(j)['payload']['subject_vault_ref'])
        for fields in ({'quantity':2},{'subject_vault_ref':'OPAQUE-123'},{'service_date':'2020-02-29'}):
            with self.assertRaises(ValueError):ad.handoff(changed(j,**fields))
    def test_full_payload_digest(self):
        j=job();j['payload']['amount_minor']=123
        with self.assertRaises(ValueError):ad.handoff(j)

class Security(unittest.TestCase):
    def test_outbound_hmac_tamper(self):
        h=sign(ad.handoff(job()),KEY);h['body']['payload']['amount_minor']=2
        with self.assertRaises(ValueError):verify(h,KEY)
    def test_asymmetric_receipt_independence(self):
        key=Ed25519PrivateKey.generate();j=job();h=sign(ad.handoff(j),KEY);e=receipt(h,b'actual external evidence','accepted','NATIONAL-RECEIPT-001',KEY,key)
        body=verify_receipt(e,public_key(pubstr(key)));self.assertEqual(body['response_digest'],hashlib.sha256(b'actual external evidence').hexdigest())
        # Core transport/HMAC holder cannot create a valid national signature.
        with self.assertRaises(InvalidSignature):verify_receipt(e,Ed25519PrivateKey.generate().public_key())
        body['status']='rejected'
        with self.assertRaises(InvalidSignature):verify_receipt(e,key.public_key())
    def test_no_fake_receipt_bytes(self):
        key=Ed25519PrivateKey.generate()
        with self.assertRaises(ValueError):receipt(sign(ad.handoff(job()),KEY),b'','accepted','NATIONAL-RECEIPT-001',KEY,key)
    def test_receipt_binding(self):
        key=Ed25519PrivateKey.generate();j=job();e=receipt(sign(ad.handoff(j),KEY),b'receipt','accepted','NATIONAL-RECEIPT-001',KEY,key)
        b=verify_receipt(e,key.public_key())
        for wrong in [(uid(),j['payload_digest'],'GATEWAY-001'),(j['job_id'],'b'*64,'GATEWAY-001'),(j['job_id'],j['payload_digest'],'GATEWAY-002')]:
            with self.assertRaises(ValueError):result(b,*wrong)
    def test_https_paths_and_redirects(self):
        for o in ('http://x.invalid','https://user:pass@x.invalid','https://x.invalid/path','https://x.invalid?query'):
            with self.assertRaises(ValueError):Client(o,'x'*64)
        c=Client('https://x.invalid','x'*64)
        with self.assertRaises(ValueError):c.request('/x/../y')
        with self.assertRaises(ValueError):NoRedirect().redirect_request(None,None,None,None,None,None)
    def test_private_spool_exact_replay_and_permissions(self):
        with tempfile.TemporaryDirectory() as d:
            p=Path(d)/'e.json';exact_file(p,{'x':1});exact_file(p,{'x':1})
            with self.assertRaises(ValueError):exact_file(p,{'x':2})
            p.chmod(0o644)
            with self.assertRaises(ValueError):private_file(p)

class Worker(unittest.TestCase):
    class Core:
        def __init__(self,j):self.j=j;self.calls=[];self.ack_fail=False
        def request(self,path,body=None,key=None):
            self.calls.append((path,body))
            if '/pending?' in path:return {'items':[{'id':self.j['job_id']}]}
            if path.endswith('/delivery'):return self.j
            if path.endswith('/result'):
                if self.ack_fail:self.ack_fail=False;raise RuntimeError('lost ack')
                st={'accepted':'transmission_accepted','pending':'dispatched','rejected':'rejected'}[body['body']['status']]
                return {'id':self.j['job_id'],'status':st,'replayed':False}
            raise AssertionError(path)
    def test_gateway_lost_ack_exact_replay(self):
        key=Ed25519PrivateKey.generate();j=job(mode='gateway');cfg=config(j['payload']['route_id'],key,'gateway');core=self.Core(j)
        class GW:
            sent=[]
            def request(self,path,envelope,key=None):
                self.sent.append((key,ad.canonical(envelope)))
                return receipt(envelope,b'native bytes','accepted','NATIONAL-REF-001',KEY,priv)
        priv=key;gw=GW();core.ack_fail=True
        self.assertEqual(run(cfg,core,KEY,gw)['failed'],1)
        self.assertEqual(run(cfg,core,KEY,gw)['accepted'],1)
        self.assertEqual(gw.sent[0],gw.sent[1])
    def test_file_handoff_waits_for_real_result(self):
        key=Ed25519PrivateKey.generate();j=job()
        with tempfile.TemporaryDirectory() as d:
            cfg=config(j['payload']['route_id'],key,spool=d);core=self.Core(j)
            self.assertEqual(run(cfg,core,KEY)['pending'],1)
            outgoing=json.loads(private_file(Path(d)/'outbox'/(j['job_id']+'.json')))
            self.assertEqual(run(cfg,core,KEY)['pending'],1)
            e=receipt(outgoing,b'native evidence','accepted','NATIONAL-REF-001',KEY,key)
            exact_file(Path(d)/'inbox'/(j['job_id']+'.json'),e)
            self.assertEqual(run(cfg,core,KEY)['accepted'],1)
            self.assertEqual(import_receipt(cfg,core,KEY,Path(d)/'inbox'/(j['job_id']+'.json'))['status'],'transmission_accepted')
    def test_forged_receipt_does_not_reach_core(self):
        key=Ed25519PrivateKey.generate();j=job(mode='gateway');cfg=config(j['payload']['route_id'],key,'gateway');core=self.Core(j)
        class GW:
            def request(self,path,envelope,key=None):
                return receipt(envelope,b'native','accepted','NATIONAL-REF-001',KEY,Ed25519PrivateKey.generate())
        self.assertEqual(run(cfg,core,KEY,GW())['failed'],1)
        self.assertFalse(any(path.endswith('/result') for path,_ in core.calls))
    def test_cross_route_mismatch_rejected(self):
        key=Ed25519PrivateKey.generate();j=job(mode='gateway');cfg=config(uid(),key,'gateway');core=self.Core(j)
        class GW:
            def request(self,*a,**kw):raise AssertionError('must not send')
        self.assertEqual(run(cfg,core,KEY,GW())['failed'],1)
    def test_missing_gateway_config(self):
        key=Ed25519PrivateKey.generate();cfg=config(uid(),key,'gateway');cfg['certificate']=None
        with self.assertRaises(ValueError):validate_config(cfg)
class BridgeInbox(unittest.TestCase):
    def test_gateway_inbox_pending_until_native_receipt(self):
        from c_payers_europe.gateway_inbox import Inbox
        j=job(mode='gateway');key=Ed25519PrivateKey.generate()
        with tempfile.TemporaryDirectory() as d:
            bridge=Inbox(d,j['payload']['route_id'],'GATEWAY-001',KEY,key)
            h=sign(ad.handoff(j),KEY);pending=bridge.accept(h,j['job_id'])
            self.assertEqual(verify_receipt(pending,key.public_key())['status'],'pending')
            self.assertEqual(bridge.accept(h,j['job_id']),pending)
            path=Path(d)/'jobs'/(j['job_id']+'.json');self.assertEqual(json.loads(private_file(path)),h)
            native=receipt(h,b'actual native acknowledgement','accepted','NATIONAL-REF-001',KEY,key)
            exact_file(Path(d)/'receipts'/j['job_id']/(native['body']['event_id']+'.json'),native)
            self.assertEqual(bridge.accept(h,j['job_id']),native)
            j2=changed(j,amount_minor=42)
            with self.assertRaises(ValueError):bridge.accept(sign(ad.handoff(j2),KEY),j2['job_id'])
if __name__=='__main__':unittest.main()
