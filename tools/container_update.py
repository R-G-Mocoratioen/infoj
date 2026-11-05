"""Prepare and apply application files inside a short-lived maintenance container."""
import ast
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import shutil
import subprocess
import sys

SOURCE = Path('/source')
STAGE = Path('/tmp/infoj-update')
STATE = Path('/site/.infoj-managed-code.json')


def digest(path):
    if not path.is_file() or path.is_symlink():
        return None
    return hashlib.sha256(path.read_bytes()).hexdigest()


def destinations(name):
    parts = PurePosixPath(name).parts
    if '..' in parts or name.startswith('/'):
        raise RuntimeError('Invalid application path')
    if name == 'deploy/apache.conf':
        return [Path('/site/config/apache.conf')]
    if parts[0] not in ('web', 'judger'):
        raise RuntimeError('Not an application file: ' + name)
    if (name.startswith('web/app/storage/') or name.startswith('web/images/problem_image/')
            or '/.config.php' in name or '/.conf.json' in name or '/.database.' in name):
        raise RuntimeError('Private data cannot be managed as code: ' + name)
    if parts[0] == 'judger':
        return [Path('/judge').joinpath(*parts[1:]), Path('/site').joinpath(*parts)]
    return [Path('/site').joinpath(*parts)]


def prepare():
    request = json.load(sys.stdin)
    files = request['files']
    STAGE.mkdir(parents=True, exist_ok=True)
    previous = json.loads(STATE.read_text()) if STATE.exists() else {'files': {}}
    changed = {}
    native_changed = False
    for name, entry in files.items():
        targets = destinations(name)
        source = SOURCE / name
        if source.is_symlink() or digest(source) != entry['sha256']:
            raise RuntimeError('Source changed during update: ' + name)
        different = [str(p) for p in targets if digest(p) != entry['sha256']]
        if not different:
            continue
        changed[name] = different
        target = STAGE / 'files' / name
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(source, target)
        if name.endswith('.php'):
            result = subprocess.run(['php', '-l', str(target)], capture_output=True)
            if result.returncode:
                raise RuntimeError(result.stdout.decode(errors='replace') + result.stderr.decode(errors='replace'))
        if name.endswith('.py') or name == 'judger/judge_client':
            ast.parse(target.read_text(encoding='utf-8'), filename=name)
        if name.startswith('judger/uoj_judger/'):
            native_changed = True
    removed = sorted(set(previous['files']) - set(files))
    native_changed |= any(p.startswith('judger/uoj_judger/') for p in removed)
    for name in removed:
        destinations(name)
    # A fresh volume also needs the compiled programs. Reuse the base image's
    # programs only when every native source matches that base image.
    native_names = [n for n in files if n.startswith('judger/uoj_judger/')]
    base = Path('/opt/uoj/judger/uoj_judger')
    base_binaries = []
    for name in native_names:
        if name.endswith('.cpp'):
            relative = name.removeprefix('judger/uoj_judger/')[:-4]
            if (base / relative).is_file():
                base_binaries.append(relative)
    missing_binary = any(not (Path('/judge/uoj_judger') / n).is_file() for n in base_binaries)
    artifacts = []
    if native_changed or missing_binary:
        native = STAGE / 'native'
        native.mkdir(exist_ok=True)
        same_base = all(digest(Path('/opt/uoj') / n) == files[n]['sha256'] for n in native_names)
        if same_base:
            print('Reusing matching compiled judge programs from the runtime image', file=sys.stderr, flush=True)
            for name in base_binaries:
                target = native / name
                target.parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(base / name, target)
                artifacts.append(name)
        else:
            print('Rebuilding the OJ judge programs with the installed toolchain (jobs=2)', file=sys.stderr, flush=True)
            known = set()
            for name in native_names:
                relative = name.removeprefix('judger/uoj_judger/')
                target = native / relative
                target.parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(SOURCE / name, target)
                known.add(relative)
            subprocess.run(['make', '-j2', 'all'], cwd=native, stdout=sys.stderr, check=True)
            artifacts = [p.relative_to(native).as_posix() for p in native.rglob('*')
                         if p.is_file() and p.relative_to(native).as_posix() not in known]
    plan = dict(files=files, changed=changed, removed=removed, artifacts=artifacts,
                native_rebuilt=bool(artifacts) and not locals().get('same_base', True))
    plan['managed_artifacts'] = (artifacts if native_changed or missing_binary else previous.get('artifacts', base_binaries))
    plan['removed_artifacts'] = sorted(set(previous.get('artifacts', [])) - set(plan['managed_artifacts']))
    (STAGE / 'plan.json').write_text(json.dumps(plan))
    print(json.dumps({k: (len(v) if isinstance(v, (dict, list)) else v) for k, v in plan.items()}), flush=True)


def publish(source, target, executable=False):
    # Never follow a symlink while replacing application code.
    for parent in [target, *target.parents]:
        if parent.is_symlink():
            raise RuntimeError('Application path contains a symlink: ' + str(target))
    target.parent.mkdir(parents=True, exist_ok=True)
    parent = target.parent
    while parent not in [Path('/site'), Path('/judge'), Path('/')]:
        if not parent.is_relative_to('/site/web/app/storage'):
            os.chown(parent, 0, 33)
            parent.chmod(0o750)
        parent = parent.parent
    temporary = target.with_name('.' + target.name + '.infoj-new')
    shutil.copyfile(source, temporary)
    os.chown(temporary, 0, 33)
    temporary.chmod(0o750 if executable else 0o640)
    temporary.replace(target)


def apply():
    plan = json.loads((STAGE / 'plan.json').read_text())
    for name, targets in plan['changed'].items():
        for target in targets:
            publish(STAGE / 'files' / name, Path(target), plan['files'][name]['executable'])
    for name in plan['removed']:
        for target in destinations(name):
            if target.is_file() and not target.is_symlink():
                target.unlink()
    for name in plan['artifacts']:
        for root in [Path('/judge/uoj_judger'), Path('/site/judger/uoj_judger')]:
            publish(STAGE / 'native' / name, root / name, True)
    for name in plan['removed_artifacts']:
        if PurePosixPath(name).is_absolute() or '..' in PurePosixPath(name).parts:
            raise RuntimeError('Invalid managed program path')
        for root in [Path('/judge/uoj_judger'), Path('/site/judger/uoj_judger')]:
            target = root / name
            if target.is_file() and not target.is_symlink():
                target.unlink()
    for root in [Path('/judge/uoj_judger'), Path('/site/judger/uoj_judger')]:
        for name in ['work', 'result', 'data']:
            path = root / name
            path.mkdir(parents=True, exist_ok=True)
            os.chown(path, 0, 33)
            path.chmod(0o770)
    for root in [Path('/judge'), Path('/site/judger')]:
        (root / 'log').mkdir(exist_ok=True)
    state = STATE.with_suffix('.new')
    state.write_text(json.dumps({'files': plan['files'], 'artifacts': plan['managed_artifacts']}))
    state.chmod(0o640)
    os.chown(state, 0, 33)
    state.replace(STATE)
    print('Application files applied; database, private configuration and problem files preserved', flush=True)


if __name__ == '__main__':
    prepare() if sys.argv[1] == 'prepare' else apply()
