#!/usr/bin/env python3
"""Drive scripts/npm-audit-gate.py against a stubbed `npm`, one case per outcome."""

import json
import os
import subprocess
import sys
import tempfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
GATE = os.path.join(ROOT, 'scripts', 'npm-audit-gate.py')

HIGH = {
    'vulnerabilities': {
        'picomatch': {
            'severity': 'high',
            'via': [{
                'severity': 'high',
                'title': 'picomatch ReDoS',
                'url': 'https://github.com/advisories/GHSA-fc5q-39xc-vjpf',
                'source': 1105000,
            }],
        },
    },
}

MODERATE = {
    'vulnerabilities': {
        'tmp': {
            'severity': 'moderate',
            'via': [{
                'severity': 'moderate',
                'title': 'tmp symlink',
                'url': 'https://github.com/advisories/GHSA-aaaa-bbbb-cccc',
            }],
        },
    },
}

CLEAN = {'vulnerabilities': {}}

REGISTRY_ERROR = {
    'error': {
        'code': 'E404',
        'summary': 'audit endpoint returned an error',
        'detail': '[NOT_IMPLEMENTED] /-/npm/v1/security/* not implemented yet',
    },
}

failures = []


def ok(name):
    print(f'ok   {name}')


def bad(name, detail):
    print(f'FAIL {name}: {detail}')
    failures.append(name)


def run_case(name, payload, allowlist, expect_exit, expect_text=None, today='2026-11-18'):
    work = tempfile.mkdtemp(prefix='npm-audit-gate-test.')
    stub_dir = os.path.join(work, 'bin')
    os.makedirs(stub_dir)

    stub = os.path.join(stub_dir, 'npm')
    body = payload if isinstance(payload, str) else json.dumps(payload)

    with open(stub, 'w', encoding='utf-8') as handle:
        handle.write('#!/usr/bin/env bash\ncat <<\'JSON\'\n' + body + '\nJSON\nexit 1\n')

    os.chmod(stub, 0o755)

    allow_path = os.path.join(work, 'allowlist.txt')

    with open(allow_path, 'w', encoding='utf-8') as handle:
        handle.write(allowlist)

    env = dict(os.environ)
    env['PATH'] = stub_dir + os.pathsep + env.get('PATH', '')
    env['NPM_AUDIT_ALLOWLIST'] = allow_path
    env['NPM_AUDIT_GATE_TODAY'] = today

    completed = subprocess.run(
        [sys.executable, GATE], capture_output=True, text=True, env=env,
    )
    output = completed.stdout + completed.stderr

    if completed.returncode != expect_exit:
        bad(name, f'exit {completed.returncode}, wanted {expect_exit}\n{output.strip()}')
        return

    if expect_text and expect_text not in output:
        bad(name, f'output missing {expect_text!r}\n{output.strip()}')
        return

    ok(name)


run_case(
    'an unwaived high advisory fails',
    HIGH, '# empty\n', 1, 'GHSA-fc5q-39xc-vjpf',
)

run_case(
    'a waived high advisory passes',
    HIGH, 'GHSA-fc5q-39xc-vjpf 2026-12-17 no patched version\n', 0, 'waived',
)

run_case(
    'a waiver that expired yesterday fails',
    HIGH, 'GHSA-fc5q-39xc-vjpf 2026-11-17 no patched version\n', 1, 'waiver expired',
)

run_case(
    'a waiver expiring today still passes',
    HIGH, 'GHSA-fc5q-39xc-vjpf 2026-11-18 no patched version\n', 0, 'waived',
)

run_case(
    'a registry that cannot audit fails closed',
    REGISTRY_ERROR, 'GHSA-fc5q-39xc-vjpf 2026-12-17 no patched version\n', 1, 'nothing was verified',
)

run_case(
    'output that is not JSON fails closed',
    'npm error: offline', '', 1, 'could not be verified',
)

run_case(
    'a moderate advisory does not block',
    MODERATE, '', 0, 'no unwaived high or critical',
)

run_case(
    'a clean report passes',
    CLEAN, '', 0, 'no unwaived high or critical',
)

run_case(
    'a waiver with no date is refused',
    CLEAN, 'GHSA-fc5q-39xc-vjpf\n', 1, 'expected',
)

run_case(
    'a waiver with an unparseable date is refused',
    CLEAN, 'GHSA-fc5q-39xc-vjpf soon because\n', 1, 'not a YYYY-MM-DD date',
)

run_case(
    'a waiver no longer reported is named for removal',
    CLEAN, 'GHSA-fc5q-39xc-vjpf 2026-12-17 no patched version\n', 0, 'no longer reported',
)

with open(os.path.join(ROOT, 'package-lock.json'), encoding='utf-8') as handle:
    packages = {
        name: entry for name, entry in json.load(handle)['packages'].items()
        if name and not entry.get('inBundle')
    }

elsewhere = [
    name for name, entry in packages.items()
    if not entry.get('resolved', '').startswith('https://registry.npmjs.org/')
]
unpinned = [name for name, entry in packages.items() if not entry.get('integrity', '').startswith('sha512-')]

for case, names in {
    'every locked package comes from the official registry': elsewhere,
    'every locked package is pinned by a sha512 hash': unpinned,
}.items():
    if packages and not names:
        ok(case)
    else:
        bad(case, ', '.join(names) or 'no packages in the lock file')

if failures:
    print(f'\n{len(failures)} case(s) failed')
    sys.exit(1)

print('\nall cases passed')
