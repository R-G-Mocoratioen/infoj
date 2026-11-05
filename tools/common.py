"""Shared standard-library helpers for the host-side maintenance commands."""
import json
import os
from pathlib import Path
import subprocess

ROOT = Path(__file__).resolve().parents[1]


def run(args, *, capture=False, data=None, check=True):
    result = subprocess.run([str(a) for a in args], cwd=ROOT, input=data,
                            stdout=subprocess.PIPE if capture else None,
                            stderr=subprocess.PIPE if capture else None)
    if check and result.returncode:
        if capture:
            print(result.stderr.decode('utf-8', errors='replace'), end='')
        raise RuntimeError(f'Command failed ({result.returncode}): {args[0]} {args[1]}')
    return result


def docker(*args, **kwargs):
    return run(['docker', *args], **kwargs)


def environment():
    values = {}
    if (ROOT / '.env').exists():
        for line in (ROOT / '.env').read_text(encoding='utf-8-sig').splitlines():
            line = line.strip()
            if line and not line.startswith('#') and '=' in line:
                key, value = line.split('=', 1)
                values[key.strip()] = value.strip().strip('\"\'')
    values.update(os.environ)
    return values


def compose_file(local=False, override=None):
    if override:
        return Path(override).resolve()
    existing = ROOT.parent / 'local-runtime/compose.yaml'
    if local or (existing.exists() and not (ROOT / '.env').exists()):
        if not existing.exists():
            raise RuntimeError('The existing local-runtime/compose.yaml was not found')
        return existing
    return ROOT / 'compose.yaml'


def compose(path, *args, **kwargs):
    return docker('compose', '-f', path, *args, **kwargs)


def configuration(path):
    return json.loads(compose(path, 'config', '--format', 'json', capture=True).stdout)


def containers(path):
    result = {}
    for service in ('mysql', 'web', 'judger'):
        identity = compose(path, 'ps', '--all', '-q', service, capture=True).stdout.decode().strip()
        result[service] = json.loads(docker('inspect', identity, capture=True).stdout)[0] if identity else None
    return result


def image_id(reference):
    return json.loads(docker('image', 'inspect', reference, capture=True).stdout)[0]['Id']
