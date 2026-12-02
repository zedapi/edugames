#!/usr/bin/env python3
"""Fail on every high or critical npm advisory except the ones allowlisted with an expiry.

`npm audit` has no allowlist, so a single unfixable upstream advisory would otherwise
force the whole gate off. Each waiver names its advisory and the date it stops being
accepted, so a waiver cannot outlive its review.
"""

import json
import os
import subprocess
import sys
from datetime import date

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
ALLOWLIST = os.environ.get(
    'NPM_AUDIT_ALLOWLIST',
    os.path.join(ROOT, 'scripts', 'npm-audit-allowlist.txt'),
)
REGISTRY = os.environ.get('NPM_AUDIT_REGISTRY', 'https://registry.npmjs.org')
BLOCKING = ('high', 'critical')


def today():
    override = os.environ.get('NPM_AUDIT_GATE_TODAY')

    return date.fromisoformat(override) if override else date.today()


def read_allowlist():
    entries = {}

    if not os.path.exists(ALLOWLIST):
        return entries

    with open(ALLOWLIST, encoding='utf-8') as handle:
        for number, raw in enumerate(handle, start=1):
            line = raw.split('#', 1)[0].strip()

            if not line:
                continue

            parts = line.split(None, 2)

            if len(parts) < 2:
                print(f'FAIL {ALLOWLIST}:{number}: expected "<advisory> <YYYY-MM-DD> <reason>"')
                sys.exit(1)

            advisory, expiry = parts[0], parts[1]
            reason = parts[2] if len(parts) > 2 else ''

            try:
                entries[advisory] = (date.fromisoformat(expiry), reason)
            except ValueError:
                print(f'FAIL {ALLOWLIST}:{number}: "{expiry}" is not a YYYY-MM-DD date')
                sys.exit(1)

    return entries


def run_audit():
    command = ['npm', 'audit', '--json', '--registry', REGISTRY]

    try:
        completed = subprocess.run(command, capture_output=True, text=True, cwd=ROOT)
    except FileNotFoundError:
        print('FAIL npm is not installed, so the audit could not be verified')
        sys.exit(1)

    try:
        report = json.loads(completed.stdout)
    except (json.JSONDecodeError, ValueError):
        print('FAIL npm audit returned no JSON, so the audit could not be verified')
        print((completed.stderr or completed.stdout or '').strip()[:400])
        sys.exit(1)

    if isinstance(report.get('error'), dict):
        message = report['error'].get('detail') or report['error'].get('summary') or 'unknown error'
        print('FAIL the registry rejected the audit request, so nothing was verified')
        print(f'     {REGISTRY}: {str(message).strip()[:300]}')
        sys.exit(1)

    return report


def advisory_id(via):
    url = str(via.get('url') or '')
    tail = url.rstrip('/').rsplit('/', 1)[-1]

    if tail.startswith('GHSA-'):
        return tail

    source = via.get('source')

    return f'npm-{source}' if source is not None else url or 'unknown'


def collect(report):
    found = {}

    for name, entry in (report.get('vulnerabilities') or {}).items():
        for via in entry.get('via') or []:
            if not isinstance(via, dict):
                continue

            severity = str(via.get('severity') or entry.get('severity') or '').lower()

            if severity not in BLOCKING:
                continue

            identifier = advisory_id(via)
            record = found.setdefault(identifier, {
                'severity': severity,
                'title': via.get('title') or '',
                'packages': set(),
            })
            record['packages'].add(name)

    return found


def main():
    allowed = read_allowlist()
    found = collect(run_audit())
    now = today()

    blocking = []
    waived = []

    for identifier, record in sorted(found.items()):
        packages = ', '.join(sorted(record['packages']))

        if identifier not in allowed:
            blocking.append(f'{record["severity"]:8} {identifier}  {packages}  {record["title"]}')
            continue

        expiry, reason = allowed[identifier]

        if expiry < now:
            blocking.append(
                f'{record["severity"]:8} {identifier}  {packages}  '
                f'waiver expired {expiry.isoformat()}'
            )
            continue

        waived.append(f'{identifier}  until {expiry.isoformat()}  {packages}  {reason}')

    for line in waived:
        print(f'waived {line}')

    for identifier, (expiry, _) in sorted(allowed.items()):
        if identifier not in found:
            print(f'note   {identifier} is waived until {expiry.isoformat()} but no longer reported; remove it')

    if blocking:
        print(f'FAIL {len(blocking)} unwaived high or critical advisory(ies):')
        for line in blocking:
            print(f'     {line}')
        sys.exit(1)

    print(f'ok   no unwaived high or critical advisory ({len(waived)} waived)')
    sys.exit(0)


if __name__ == '__main__':
    main()
