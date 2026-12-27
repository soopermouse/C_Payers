"""Operator-assisted national file handoff: verify job and bind actual national receipt bytes.

Not a national gateway simulator. An authorized intermediary must supply the
actual acknowledgement, independently classify it and provide evidence.
"""
import argparse
import hashlib
import json
import sys
import uuid as U
from pathlib import Path
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey
from .adapters import validate_job,national_destination,canonical,require,ref
from .transport import verify,sign_receipt,private_file,private_dir,exact_file,secret,result

def receipt(job_envelope,native_receipt,status,receipt_ref,key,receipt_key):
    h=verify(job_envelope,key)
    require(set(h)=={'schema','job_id','payload_digest','revision','payload','destination'} and h['schema']=='cachemed.c-payers.gateway-job.v1','invalid_handoff')
    p=validate_job({'job_id':h['job_id'],'payload_digest':h['payload_digest'],'revision':h['revision'],'mode':'file','payload':h['payload']})
    require(h['destination']==national_destination(p),'destination_mismatch')
    require(isinstance(native_receipt,bytes) and 1<=len(native_receipt)<=16777216,'actual_receipt_bytes_required')
    require(status in {'pending','accepted','rejected'},'invalid_status');ref(receipt_ref)
    response_digest=hashlib.sha256(native_receipt).hexdigest()
    event_id=str(U.uuid5(U.NAMESPACE_URL,'cachemed:'+h['job_id']+':'+status+':'+receipt_ref+':'+response_digest))
    body={'event_id':event_id,'job_id':h['job_id'],'payload_digest':h['payload_digest'],'status':status,'national_receipt_ref':receipt_ref,'gateway_ref':p['gateway_ref'],'response_digest':response_digest}
    result(body,h['job_id'],h['payload_digest'],p['gateway_ref']);return sign_receipt(body,receipt_key)

def main():
    p=argparse.ArgumentParser(description=__doc__);p.add_argument('signed_job');p.add_argument('native_receipt');p.add_argument('status',choices=['pending','accepted','rejected']);p.add_argument('receipt_ref');p.add_argument('output_dir');p.add_argument('--receipt-key',required=True);p.add_argument('--confirm',action='store_true');a=p.parse_args()
    try:
        require(a.confirm,'explicit_operator_review_required')
        key=secret('CACHEMED_CPAYERS_EUROPE_HMAC_KEY');e=receipt(json.loads(private_file(a.signed_job)),private_file(a.native_receipt,16777216),a.status,a.receipt_ref,key,Ed25519PrivateKey.from_private_bytes(private_file(a.receipt_key,32)))
        root=private_dir(a.output_dir);name=e['body']['event_id']+'.json';exact_file(root/name,e);print('Signed national evidence ready for import');return 0
    except Exception:print('National evidence rejected',file=sys.stderr);return 1
if __name__=='__main__':raise SystemExit(main())
