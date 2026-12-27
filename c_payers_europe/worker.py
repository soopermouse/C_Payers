"""Send only reviewed C Payers country jobs to a provisioned gateway or private spool."""
import argparse
import json
import os
import sys
from pathlib import Path
from .adapters import handoff,uuid,require,ref
from .transport import Client,sign,verify_receipt,public_key,result,private_dir,private_file,exact_file,secret

ROOT='/api/v1/c-payers-europe/'
def pending(core,route):
    ids=[]
    for off in range(0,1000000,100):
        p=core.request(ROOT+route+'/pending?offset='+str(off));items=p.get('items')
        require(isinstance(items,list) and len(items)<=100,'invalid_queue_page')
        for i in items:ids.append(uuid(i['id']))
        if len(items)<100:break
    else:raise ValueError('queue_limit')
    return list(dict.fromkeys(ids))

def validate_config(cfg):
    require(isinstance(cfg,dict) and set(cfg)=={'core_origin','route_id','mode','gateway_origin','gateway_path','gateway_ref','receipt_public_key','certificate','keyfile','cafile','spool_dir'},'closed_config_required')
    uuid(cfg['route_id']);ref(cfg['gateway_ref']);public_key(cfg['receipt_public_key']);require(cfg['mode'] in {'gateway','file'},'invalid_mode')
    if cfg['mode']=='gateway':
        require(all(isinstance(cfg[k],str) and cfg[k] for k in ('gateway_origin','gateway_path','certificate','keyfile','cafile')) and cfg['spool_dir'] is None,'gateway_configuration_required')
    else:require(all(cfg[k] is None for k in ('gateway_origin','gateway_path','certificate','keyfile','cafile')) and isinstance(cfg['spool_dir'],str),'file_configuration_required')
    return cfg

def run(cfg,core,key,gateway=None):
    cfg=validate_config(cfg);route=cfg['route_id'];count={'accepted':0,'rejected':0,'pending':0,'failed':0}
    outbox=inbox=None
    if cfg['mode']=='file':
        root=private_dir(cfg['spool_dir']);outbox=private_dir(root/'outbox');inbox=private_dir(root/'inbox')
    else:require(gateway is not None,'gateway_required')
    for jid in pending(core,route):
        try:
            # Fresh authorization and current evidence check on every send, including retries.
            job=core.request(ROOT+route+'/jobs/'+jid+'/delivery',{})
            h=handoff(job);require(h['job_id']==jid and h['payload']['route_id']==route and job['mode']==cfg['mode'] and h['payload']['gateway_ref']==cfg['gateway_ref'],'route_or_gateway_binding_mismatch')
            envelope=sign(h,key)
            if cfg['mode']=='file':
                exact_file(outbox/(jid+'.json'),envelope)
                rp=inbox/(jid+'.json')
                if not rp.exists():count['pending']+=1;continue
                receipt=json.loads(private_file(rp))
            else:
                receipt=gateway.request(cfg['gateway_path'],envelope,key=jid)
            body=result(verify_receipt(receipt,public_key(cfg['receipt_public_key'])),jid,job['payload_digest'],cfg['gateway_ref'])
            ack=core.request(ROOT+route+'/jobs/'+jid+'/result',receipt)
            statuses={'accepted':'transmission_accepted','rejected':'rejected','pending':'dispatched'}
            require(ack.get('id')==jid and ack.get('status')==statuses[body['status']],'invalid_core_ack')
            count[body['status']]+=1
        except Exception:count['failed']+=1
    return count

def import_receipt(cfg,core,key,path):
    """Import a previously dispatched job's signed receipt even after route pause.
    Does not re-send or modify the financial ledger."""
    cfg=validate_config(cfg);envelope=json.loads(private_file(path));body=verify_receipt(envelope,public_key(cfg['receipt_public_key']))
    jid=uuid(body.get('job_id'));body=result(body,jid,body.get('payload_digest'),cfg['gateway_ref'])
    ack=core.request(ROOT+cfg['route_id']+'/jobs/'+jid+'/result',envelope)
    require(ack.get('id')==jid and ack.get('status') in {'transmission_accepted','rejected','dispatched'},'invalid_core_ack')
    return {'status':ack['status']}

def main():
    p=argparse.ArgumentParser(description=__doc__);p.add_argument('config');p.add_argument('--import-receipt');a=p.parse_args()
    try:
        cfg=validate_config(json.loads(private_file(a.config,16384)))
        core=Client(cfg['core_origin'],os.environ['CACHEMED_CPAYERS_EUROPE_GATEWAY_TOKEN']);key=secret('CACHEMED_CPAYERS_EUROPE_HMAC_KEY')
        if a.import_receipt:out=import_receipt(cfg,core,key,a.import_receipt)
        else:
            gateway=Client(cfg['gateway_origin'],certificate=cfg['certificate'],keyfile=cfg['keyfile'],cafile=cfg['cafile']) if cfg['mode']=='gateway' else None
            out=run(cfg,core,key,gateway)
        print(json.dumps(out));return int(out.get('failed',0)>0)
    except Exception:print('Country connector rejected or unavailable',file=sys.stderr);return 1
if __name__=='__main__':raise SystemExit(main())
