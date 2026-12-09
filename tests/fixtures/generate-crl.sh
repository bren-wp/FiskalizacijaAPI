#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$1"
mkdir newcerts
touch index.txt
printf '1000\n' > serial
printf '1000\n' > crlnumber
cat > ca.cnf <<'EOF'
[ca]
default_ca = local
[local]
database = index.txt
new_certs_dir = newcerts
serial = serial
crlnumber = crlnumber
certificate = root.pem
private_key = root.key
default_md = sha256
default_days = 2
default_crl_days = 1
policy = names
x509_extensions = leaf
[names]
commonName = supplied
[req]
distinguished_name = names
x509_extensions = root
[root]
basicConstraints = critical,CA:true
keyUsage = critical,keyCertSign,cRLSign
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid:always
[leaf]
basicConstraints = critical,CA:false
keyUsage = critical,digitalSignature
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid:always
EOF
openssl req -new -x509 -newkey rsa:2048 -nodes -days 3 -config ca.cnf -subj '/CN=Brendigo test CA' -keyout root.key -out root.pem
for name in valid revoked; do
  openssl req -new -newkey rsa:2048 -nodes -subj "/CN=$name" -keyout "$name.key" -out "$name.csr"
  openssl ca -batch -notext -config ca.cnf -in "$name.csr" -out "$name.pem"
done
openssl ca -batch -config ca.cnf -revoke revoked.pem
openssl ca -batch -config ca.cnf -gencrl -out current.crl.pem
openssl ca -batch -config ca.cnf -gencrl -crl_lastupdate 20000101000000Z -crl_nextupdate 20000102000000Z -out expired.crl.pem

openssl ocsp -index index.txt -rsigner root.pem -rkey root.key -CA root.pem -issuer root.pem -cert valid.pem -no_nonce -nmin 10 -respout valid.ocsp.der
openssl ocsp -index index.txt -rsigner root.pem -rkey root.key -CA root.pem -issuer root.pem -cert revoked.pem -no_nonce -nmin 10 -respout revoked.ocsp.der

openssl ca -batch -config ca.cnf -gencrl -out newer.crl.pem
openssl crl -in current.crl.pem -outform DER -out current.crl.der
openssl crl -in newer.crl.pem -outform DER -out newer.crl.der
openssl crl -in expired.crl.pem -outform DER -out expired.crl.der
