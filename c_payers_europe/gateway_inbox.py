"""Reference institutional bridge: mTLS + signed idempotent private inbox.
The authorized national software consumes inbox jobs and supplies actual native
receipts. Merely storing a job returns signed PENDING, never national acceptance.
"""
import argparse
import hashlib
import json
import ssl
import sys
import uuid as U
from http.server import BaseHTTPRequestHandler,ThreadingHTTPServer
from pathlib import Path
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey
from .adapters import canonical,validate_job,national_destination,require,uuid,ref,hex_digest
from .transport import verify,sign_receipt,verify_receipt,result,private_dir,private_file,exact_file,secret,MAX

class Inbox:
    def __init__(self,root,route,gateway_ref,key,receipt_key):
        self.root=private_dir(root);self.jobs=private_dir(self.root/'jobs');self.receipts=private_dir(self.root/'receipts')
        self.route=uuid(route);self.gateway_ref=ref(gateway_ref);self.key=key;self.receipt_key=receipt_key
    def accept(self,envelope,idempotency_key):
        h=verify(envelope,self.key)
        require(set(h)=={'schema','job_id','payload_digest','revision','payload','destination'} and h['schema']=='cachemed.c-payers.gateway-job.v1','invalid_handoff')
        jid=uuid(h['job_id']);require(jid==idempotency_key,'idempotency_key_mismatch')
        p=validate_job({'job_id':jid,'payload_digest':h['payload_digest'],'revision':h['revision'],'mode':'gateway','payload':h['payload']})
        require(p['route_id']==self.route and p['gateway_ref']==self.gateway_ref and h['destination']==national_destination(p),'gateway_route_mismatch')
        exact_file(self.jobs/(jid+'.json'),envelope)
        directory=private_dir(self.receipts/jid)
        terminal=[];pending=[]
        for i,path in enumerate(sorted(directory.glob('*.json'))):
            require(i<100,'receipt_history_limit')
            signed=json.loads(private_file(path));b=result(verify_receipt(signed,self.receipt_key.public_key()),jid,h['payload_digest'],self.gateway_ref)
            (pending if b['status']=='pending' else terminal).append(signed)
        require(len(terminal)<=1,'conflicting_native_terminal_receipts')
        if terminal:return terminal[0]
        if pending:return pending[-1]
        # This is our durable inbox acknowledgement, explicitly not an authority receipt.
        b={'event_id':str(U.uuid5(U.NAMESPACE_URL,'cachemed-bridge-pending:'+jid)),'job_id':jid,'payload_digest':h['payload_digest'],'status':'pending','national_receipt_ref':'BRIDGE-PENDING-'+jid,'gateway_ref':self.gateway_ref,'response_digest':hashlib.sha256(canonical(envelope)).hexdigest()}
        return sign_receipt(b,self.receipt_key)

def server(cfg,inbox):
    require(set(cfg)=={'listen_host','listen_port','path','cert','key','client_ca','client_cert_sha256','route_id','gateway_ref','spool_dir','receipt_key'},'closed_gateway_config')
    require(cfg['listen_host'] in ('127.0.0.1','0.0.0.0'),'explicit_listen_address_required')
    require(type(cfg['listen_port']) is int and 1024<=cfg['listen_port']<=65535,'invalid_port')
    require(isinstance(cfg['path'],str) and cfg['path'].startswith('/') and '?' not in cfg['path'] and '..' not in cfg['path'],'invalid_endpoint_path')
    fingerprint=hex_digest(cfg['client_cert_sha256'])
    class Handler(BaseHTTPRequestHandler):
        def log_message(self,*a):pass
        def do_POST(self):
            try:
                require(self.path==cfg['path'] and hashlib.sha256(self.connection.getpeercert(binary_form=True)).hexdigest()==fingerprint,'client_certificate_or_path_rejected')
                require(self.headers.get_content_type()=='application/json' and self.headers.get('Transfer-Encoding') is None,'invalid_content_type')
                n=int(self.headers.get('Content-Length','0'));require(1<=n<=MAX,'invalid_length')
                body=json.loads(self.rfile.read(n));out=canonical(inbox.accept(body,self.headers.get('Idempotency-Key')))
                self.send_response(200);self.send_header('Content-Type','application/json');self.send_header('Content-Length',str(len(out)));self.send_header('Cache-Control','no-store');self.end_headers();self.wfile.write(out)
            except Exception:
                out=b'{"error":"gateway_request_rejected"}';self.send_response(403);self.send_header('Content-Type','application/json');self.send_header('Content-Length',str(len(out)));self.end_headers();self.wfile.write(out)
        def setup(self):
            super().setup();self.connection.settimeout(30)
    ctx=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);ctx.minimum_version=ssl.TLSVersion.TLSv1_2
    private_file(cfg['key']);ctx.load_cert_chain(cfg['cert'],cfg['key']);ctx.load_verify_locations(cfg['client_ca']);ctx.verify_mode=ssl.CERT_REQUIRED
    s=ThreadingHTTPServer((cfg['listen_host'],cfg['listen_port']),Handler);s.socket=ctx.wrap_socket(s.socket,server_side=True);return s

def main():
    a=argparse.ArgumentParser(description=__doc__);a.add_argument('config');args=a.parse_args()
    try:
        cfg=json.loads(private_file(args.config,16384));key=secret('CACHEMED_CPAYERS_EUROPE_HMAC_KEY')
        inbox=Inbox(cfg['spool_dir'],cfg['route_id'],cfg['gateway_ref'],key,Ed25519PrivateKey.from_private_bytes(private_file(cfg['receipt_key'],32)))
        with server(cfg,inbox) as s:s.serve_forever()
    except KeyboardInterrupt:return 0
    except Exception:print('Institutional bridge unavailable',file=sys.stderr);return 1
if __name__=='__main__':raise SystemExit(main())
