// Signs a release zip with Ed25519 and ML-DSA-65 (post-quantum) and writes <zip>.sig (JSON).
// Needs Node.js 24+ (OpenSSL 3.5) for ML-DSA.
//
// Usage: node tools/sign-release.mjs Vmmon_4.24.0.zip
// Private keys (PEM, PKCS#8) come from the environment variables VMMON_SIGN_ED25519 and VMMON_SIGN_MLDSA.
//
// The signed message is "vmmon-release:v1:<file name>:<sha256 of the zip in hex>".
// vmmon/lib.php (release_verify) builds the same message and checks both signatures.

import { createHash, createPrivateKey, sign } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';
import { basename } from 'node:path';

const zipPath = process.argv[2];

if (!zipPath) {
    console.error('Usage: node tools/sign-release.mjs <zip>');
    process.exit(2);
}

const ed25519Pem = process.env.VMMON_SIGN_ED25519 || '';
const mldsaPem = process.env.VMMON_SIGN_MLDSA || '';

if (!ed25519Pem || !mldsaPem) {
    console.error('VMMON_SIGN_ED25519 and VMMON_SIGN_MLDSA must both be set.');
    process.exit(3);
}

const name = basename(zipPath);
const sha256 = createHash('sha256').update(readFileSync(zipPath)).digest('hex');
const message = Buffer.from(`vmmon-release:v1:${name}:${sha256}`);

const ed25519Key = createPrivateKey(ed25519Pem);
const mldsaKey = createPrivateKey(mldsaPem);

if (ed25519Key.asymmetricKeyType !== 'ed25519' || mldsaKey.asymmetricKeyType !== 'ml-dsa-65') {
    console.error('Wrong key types: expected ed25519 and ml-dsa-65.');
    process.exit(4);
}

const signature = {
    format: 'vmmon-release-sig/1',
    file: name,
    sha256: sha256,
    ed25519: sign(null, message, ed25519Key).toString('base64'),
    mldsa65: sign(null, message, mldsaKey).toString('base64'),
};

writeFileSync(`${zipPath}.sig`, JSON.stringify(signature, null, 2) + '\n');
console.log(`${zipPath}.sig written (sha256 ${sha256})`);
