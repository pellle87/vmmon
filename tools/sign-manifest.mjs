// Signs vmmon/integrity.json with Ed25519 and ML-DSA-65 and writes vmmon/integrity.sig (JSON).
// The signed message is "vmmon-integrity:v1:<version>:<sha256 of integrity.json in hex>".
// vmmon/lib.php (integrity_check) builds the same message and checks both signatures.
// Private keys (PEM, PKCS#8) come from VMMON_SIGN_ED25519 and VMMON_SIGN_MLDSA.

import { createHash, createPrivateKey, sign } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';

const ed25519Pem = process.env.VMMON_SIGN_ED25519 || '';
const mldsaPem = process.env.VMMON_SIGN_MLDSA || '';

if (!ed25519Pem || !mldsaPem) {
    console.error('VMMON_SIGN_ED25519 and VMMON_SIGN_MLDSA must both be set.');
    process.exit(3);
}

const manifestText = readFileSync('vmmon/integrity.json');
const version = JSON.parse(manifestText.toString('utf8')).version;
const sha256 = createHash('sha256').update(manifestText).digest('hex');
const message = Buffer.from(`vmmon-integrity:v1:${version}:${sha256}`);

const signature = {
    format: 'vmmon-integrity-sig/1',
    version,
    sha256,
    ed25519: sign(null, message, createPrivateKey(ed25519Pem)).toString('base64'),
    mldsa65: sign(null, message, createPrivateKey(mldsaPem)).toString('base64'),
};

writeFileSync('vmmon/integrity.sig', JSON.stringify(signature, null, 1) + '\n');
console.log(`integrity.sig written (manifest sha256 ${sha256})`);
