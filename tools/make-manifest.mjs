// Creates vmmon/integrity.json: SHA-256 of every file that belongs to a release.
// The app compares the installed files with this list (see integrity_check() in vmmon/lib.php).
// The list of files that are NOT part of it must match integ_skip() in vmmon/lib.php.
//
// Usage: node tools/make-manifest.mjs

import { createHash } from 'node:crypto';
import { readFileSync, readdirSync, statSync, writeFileSync } from 'node:fs';
import { join, relative, basename } from 'node:path';

const root = 'vmmon';
const config = readFileSync(join(root, 'config.php'), 'utf8');
const version = /VMMON_VERSION','([0-9.]+)/.exec(config)[1];

function skip(rel) {
    const name = basename(rel);

    return (
        ['integrity.json', 'integrity.sig', 'config.local.php', 'secret.php', 'maintenance.flag'].includes(rel) ||
        /^(backups|update_tmp|assets\/icons|assets\/chkicons)\//.test(rel) ||
        rel.endsWith('.log') ||
        name.startsWith('.git') ||
        name.includes('.upd')
    );
}

function walk(dir, out) {
    for (const entry of readdirSync(dir).sort()) {
        const full = join(dir, entry);
        const rel = relative(root, full).split('\\').join('/');

        if (statSync(full).isDirectory()) {
            walk(full, out);
        } else if (!skip(rel)) {
            out[rel] = createHash('sha256').update(readFileSync(full)).digest('hex');
        }
    }

    return out;
}

const files = walk(root, {});

writeFileSync(
    join(root, 'integrity.json'),
    JSON.stringify({ format: 'vmmon-integrity/1', version, files }, null, 1) + '\n',
);
console.log(`integrity.json written: ${Object.keys(files).length} files, version ${version}`);
