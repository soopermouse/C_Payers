import base64
import hashlib
import hmac
import json
import os
import re
import ssl
import stat
import urllib.parse
import urllib.request
from urllib.error import HTTPError
from pathlib import Path
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey,Ed25519PublicKey
from cryptography.hazmat.primitives.serialization import Encoding,PublicFormat
from .adapters import canonical,ref,uuid,hex_digest,require

MAX=1048576
def secret(name):
    key=os.environ[name]
    require(re.fullmatch(r'[0-9a-fA-F]{64,128}',key) is not None,'256_bit_or_longer_hex_secret_required')
    return bytes.fromhex(key)

def sign(body,key):
    return {'body':body,'hmac_sha256':hmac.new(key,canonical(body),hashlib.sha256).hexdigest()}
def verify(envelope,key):
    require(isinstance(envelope,dict) and set(envelope)=={'body','hmac_sha256'} and isinstance(envelope['body'],dict),'invalid_signed_envelope')
    sig=hex_digest(envelope['hmac_sha256']);require(hmac.compare_digest(sig,sign(envelope['body'],key)['hmac_sha256']),'signature_mismatch');return envelope['body']

def public_key(value):
    require(isinstance(value,str) and len(value)==44,'invalid_receipt_public_key')
    b=base64.b64decode(value,validate=True)
    require(len(b)==32 and base64.b64encode(b).decode()==value,'invalid_receipt_public_key')
    return Ed25519PublicKey.from_public_bytes(b)

def sign_receipt(body,key):
    return {'body':body,'ed25519':base64.b64encode(key.sign(canonical(body))).decode()}

def verify_receipt(envelope,key):
    require(isinstance(envelope,dict) and set(envelope)=={'body','ed25519'} and isinstance(envelope['body'],dict),'invalid_receipt_envelope')
    b=base64.b64decode(envelope['ed25519'],validate=True)
    require(len(b)==64 and base64.b64encode(b).decode()==envelope['ed25519'],'invalid_receipt_signature')
    key.verify(b,canonical(envelope['body']));return envelope['body']

def result(body,job_id,payload_digest,gateway_ref):
    require(set(body)=={'event_id','job_id','payload_digest','status','national_receipt_ref','gateway_ref','response_digest'},'closed_result_schema')
    require(body['job_id']==job_id and body['payload_digest']==payload_digest and body['gateway_ref']==gateway_ref,'result_binding_mismatch')
    uuid(body['job_id']);hex_digest(body['payload_digest']);hex_digest(body['response_digest']);ref(body['event_id']);ref(body['national_receipt_ref'])
    require(body['status'] in {'pending','accepted','rejected'},'invalid_native_result_status')
    return body

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kw):raise ValueError('redirect_refused')

def origin(value):
    p=urllib.parse.urlsplit(value)
    require(p.scheme=='https' and p.hostname and not p.username and not p.password and p.path in ('','/') and not p.query and not p.fragment and not any(x.isspace() for x in value),'https_origin_required')
    return value.rstrip('/')

def private_file(path,max_bytes=MAX):
    p=Path(path);flags=os.O_RDONLY|os.O_NOFOLLOW
    fd=os.open(p,flags)
    with os.fdopen(fd,'rb') as f:
        s=os.fstat(f.fileno());require(stat.S_ISREG(s.st_mode) and not s.st_mode&0o077 and s.st_uid==os.getuid() and s.st_size<=max_bytes,'private_owned_file_required')
        data=f.read(max_bytes+1);require(len(data)<=max_bytes,'file_too_large');return data

def private_dir(path):
    p=Path(path)
    p.mkdir(mode=0o700,parents=False,exist_ok=True)
    s=p.lstat();require(stat.S_ISDIR(s.st_mode) and s.st_uid==os.getuid() and not s.st_mode&0o077,'private_owned_directory_required');return p

def exact_file(path,body):
    data=canonical(body)
    require(len(data)<=MAX,'file_too_large')
    # Atomic publication: fsync private temp file, hard-link without replacing existing evidence.
    p=Path(path);parent=private_dir(p.parent);tmp=parent/('.tmp-'+os.urandom(16).hex())
    fd=os.open(tmp,os.O_WRONLY|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW,0o600)
    try:
        with os.fdopen(fd,'wb') as f:f.write(data);f.flush();os.fsync(f.fileno())
        try:os.link(tmp,p,follow_symlinks=False)
        except FileExistsError:require(private_file(p)==data,'changed_file_replay')
        dfd=os.open(parent,os.O_RDONLY|os.O_DIRECTORY)
        try:os.fsync(dfd)
        finally:os.close(dfd)
    finally:tmp.unlink(missing_ok=True)

class Client:
    def __init__(self,base,token=None,certificate=None,keyfile=None,cafile=None):
        self.base=origin(base)
        self.token=token
        if token is not None:require(isinstance(token,str) and re.fullmatch(r'[!-~]{32,256}',token),'invalid_bearer')
        if certificate is not None:
            require(keyfile is not None and cafile is not None,'mTLS_certificate_key_and_CA_required')
            private_file(keyfile);ctx=ssl.create_default_context(cafile=cafile);ctx.load_cert_chain(certificate,keyfile)
        else:
            require(keyfile is None and cafile is None,'incomplete_tls_credentials');ctx=ssl.create_default_context()
        ctx.minimum_version=ssl.TLSVersion.TLSv1_2
        self.opener=urllib.request.build_opener(urllib.request.ProxyHandler({}),NoRedirect(),urllib.request.HTTPSHandler(context=ctx))
    def request(self,path,body=None,key=None):
        require(isinstance(path,str) and re.fullmatch(r'/[A-Za-z0-9_./-]+(?:\?offset=[0-9]{1,6})?',path) and '//' not in path and '..' not in path,'unsafe_path')
        h={'Accept':'application/json'}
        if self.token:h['Authorization']='Bearer '+self.token
        if body is not None:h['Content-Type']='application/json'
        if key:h['Idempotency-Key']=ref(key)
        req=urllib.request.Request(self.base+path,data=None if body is None else canonical(body),headers=h,method='GET' if body is None else 'POST')
        try:
            with self.opener.open(req,timeout=30) as r:
                require(r.status==200,'unexpected_http_status');raw=r.read(MAX+1)
        except HTTPError as e:raise RuntimeError('HTTP rejected (%d)'%e.code) from None
        require(len(raw)<=MAX,'response_too_large');data=json.loads(raw);require(isinstance(data,dict),'invalid_response')
        return data
