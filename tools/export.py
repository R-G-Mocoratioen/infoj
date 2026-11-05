"""Export an already running installation for a new Linux Docker host."""
import datetime
import hashlib
import json
from pathlib import Path
import shutil
from .common import ROOT, configuration, containers, docker, image_id, run
from .runtime import paused_applications
from .streams import export_stream
from .update import update


def export(path, output=None):
    state = containers(path)
    if not all(state.get(n) and state[n]['State']['Running'] for n in ('mysql', 'web', 'judger')):
        raise RuntimeError('Start all three services before exporting')
    status = run(['git', '-c', 'safe.directory=' + str(ROOT), 'status', '--porcelain'], capture=True).stdout
    if status.strip():
        raise RuntimeError('Commit your source changes before exporting (git add .; git commit)')
    stamp = datetime.datetime.now().strftime('%Y%m%d-%H%M%S')
    target = Path(output).resolve() if output else ROOT.parent / 'exports' / ('infoj-' + stamp)
    if target.is_relative_to(ROOT) and not target.is_relative_to(ROOT / 'exports'):
        raise RuntimeError('Keep data bundles outside the Git repository or inside its ignored exports/ directory')
    target.mkdir(parents=True, exist_ok=True)
    if any(target.iterdir()):
        raise RuntimeError('Choose an empty output directory')
    target.chmod(0o700)
    print('[1/6] Synchronize this checkout and package code/runtime images', flush=True)
    update(path)
    state = containers(path)
    config = configuration(path)
    volumes = {k: config['volumes'][k]['name'] for k in ('site', 'judge', 'problems')}
    files = {}
    run(['git', '-c', 'safe.directory=' + str(ROOT), 'bundle', 'create', str(target / 'code.bundle'), '--all'])
    files['code.bundle'] = dict(bytes=(target / 'code.bundle').stat().st_size,
                               sha256=hashlib.sha256((target / 'code.bundle').read_bytes()).hexdigest())
    docker('tag', state['web']['Image'], 'infoj-runtime-base:export')
    docker('build', '--pull=false', '--network=none', '--progress=plain',
           '--build-arg', 'RUNTIME_BASE=infoj-runtime-base:export',
           '-t', 'infoj-runtime:current', '-f', ROOT / 'deploy/Dockerfile', ROOT)
    mysql_image = 'infoj-mysql:snapshot'
    docker('tag', state['mysql']['Image'], mysql_image)
    runtime = 'infoj-runtime:current'
    (target / 'secrets').mkdir(mode=0o700)
    password = docker('exec', state['mysql']['Id'], 'cat', '/run/secrets/mysql_root_password', capture=True).stdout
    secret = target / 'secrets/mysql-root-password'
    secret.write_bytes(password)
    secret.chmod(0o600)
    files['secrets/mysql-root-password'] = dict(bytes=len(password), sha256=hashlib.sha256(password).hexdigest())
    def command(kind, operation):
        return ['docker', 'run', '--rm', '--pull=never', '--network=none', '--user=0',
                '--mount', f'type=volume,source={volumes[kind]},target=/volume,readonly',
                '--mount', f'type=bind,source={ROOT / "tools/volume_archive.py"},target=/archive.py,readonly',
                '--entrypoint', 'python3', runtime, '/archive.py', operation, kind]
    print('[2/6] Inspect data sizes (metadata only)', flush=True)
    sizes = {k: json.loads(run(command(k, 'size'), capture=True).stdout) for k in volumes}
    print(json.dumps(sizes, indent=2), flush=True)
    available = shutil.disk_usage(target).free
    print(f'Output disk free: {available / 1073741824:.1f} GiB; gzip progress follows', flush=True)
    print('[3/6] Pause application writes and export the current SQL and data volumes', flush=True)
    with paused_applications(state):
        dump = ['docker', 'exec', state['mysql']['Id'], 'sh', '-ec',
                'MYSQL_PWD="$(cat /run/secrets/mysql_root_password)" exec mysqldump '
                '--user=root --single-transaction --routines --events --triggers --hex-blob '
                '--set-gtid-purged=OFF --no-tablespaces --column-statistics=0 --databases app_uoj233']
        files['database.sql.gz'] = export_stream(dump, target / 'database.sql.gz', 'SQL')
        for kind, filename in [('site', 'site-data.tar.gz'), ('judge', 'judge-private.tar.gz'), ('problems', 'problems.tar.gz')]:
            files[filename] = export_stream(command(kind, 'tar'), target / filename, kind, sizes[kind]['bytes'])
    print('[4/6] Local services resumed; export Docker images', flush=True)
    images = [runtime, mysql_image]
    total = sum(json.loads(docker('image', 'inspect', n, capture=True).stdout)[0]['Size'] for n in images)
    files['images.tar.gz'] = export_stream(['docker', 'save', *images], target / 'images.tar.gz', 'images', total)
    print('[5/6] Write the cloud configuration and checksums', flush=True)
    env = (ROOT / '.env.example').read_text(encoding='utf-8').replace('INFOJ_MYSQL_IMAGE=mysql:8.4', 'INFOJ_MYSQL_IMAGE=' + mysql_image)
    (target / 'cloud.env').write_text(env, encoding='utf-8')
    files['cloud.env'] = dict(bytes=(target / 'cloud.env').stat().st_size,
                             sha256=hashlib.sha256((target / 'cloud.env').read_bytes()).hexdigest())
    manifest = dict(complete=True, created_at=datetime.datetime.now().astimezone().isoformat(),
                    code_commit=run(['git', '-c', 'safe.directory=' + str(ROOT), 'rev-parse', 'HEAD'], capture=True).stdout.decode().strip(),
                    platform='linux/amd64', runtime_image=runtime, runtime_id=image_id(runtime),
                    mysql_image=mysql_image, mysql_id=image_id(mysql_image), files=files,
                    data_policy='Exact current local database and published problem data; no deletion of accounts or submissions',
                    excluded=['rehearsal tools/logs/code history', 'judge work/results', 'migration manifests', 'duplicate frontend code'])
    (target / 'manifest.json').write_text(json.dumps(manifest, ensure_ascii=False, indent=2), encoding='utf-8')
    (target / 'SHA256SUMS').write_text(''.join(f'{v["sha256"]}  {k}\n' for k, v in files.items()), encoding='utf-8')
    (target / 'RESTORE.txt').write_text(
        'Linux x86_64 + Docker Compose + Python 3\n'
        'git clone /path/to/bundle/code.bundle /opt/infoj\n'
        'cd /opt/infoj\n'
        'git remote set-url origin https://github.com/R-G-Mocoratioen/infoj.git\n'
        'cp /path/to/bundle/cloud.env .env\n'
        '# Edit .env for the new host/domain, then:\n'
        'python3 manage.py restore /path/to/bundle\n'
        '# Future updates: git pull --ff-only && python3 manage.py update\n', encoding='utf-8')
    print('[6/6] Export complete: ' + str(target), flush=True)
