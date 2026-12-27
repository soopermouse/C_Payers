"""Generate gateway-side Ed25519 private key; output only the public key for Core route registration."""
import argparse
import base64
import os
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey
from cryptography.hazmat.primitives.serialization import Encoding,PrivateFormat,PublicFormat,NoEncryption
from pathlib import Path
from .transport import private_dir
def main():
    p=argparse.ArgumentParser(description=__doc__);p.add_argument('private_key');a=p.parse_args()
    path=Path(a.private_key);private_dir(path.parent)
    key=Ed25519PrivateKey.generate()
    fd=os.open(path,os.O_WRONLY|os.O_NOFOLLOW|os.O_CREAT|os.O_EXCL,0o600)
    with os.fdopen(fd,'wb') as f:f.write(key.private_bytes(Encoding.Raw,PrivateFormat.Raw,NoEncryption()));f.flush();os.fsync(f.fileno())
    print(base64.b64encode(key.public_key().public_bytes(Encoding.Raw,PublicFormat.Raw)).decode())
if __name__=='__main__':main()
