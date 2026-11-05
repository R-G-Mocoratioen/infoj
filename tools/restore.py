"""Restore a cloud bundle into empty volumes, then start the code from Git."""
import hashlib
import json
from pathlib import Path
import secrets
import shutil
from .common import ROOT, compose, configuration, containers, docker, environment, image_id
from .streams import import_stream
from .update import update


def restore(path, bundle):
    if path.resolve() != (ROOT / 'compose.yaml').resolve():
        raise RuntimeError('Restore uses this repository\'s compose.yaml, not the existing local runtime')
    bundle = Path(bundle).resolve()
    manifest = json.loads((bundle / 'manifest.json').read_text(encoding='utf-8'))
    if not manifest.get('complete'):
        raise RuntimeError('The bundle is incomplete')
    for name, entry in manifest['files'].items():
        item = (bundle / name).resolve()
        if not item.is_relative_to(bundle) or not item.is_file() or item.stat().st_size != entry['bytes']:
            raise RuntimeError('Missing or truncated bundle file: ' + name)
    if not (ROOT / '.env').exists():
        shutil.copyfile(bundle / 'cloud.env', ROOT / '.env')
    secret = bundle / 'secrets/mysql-root-password'
    if hashlib.sha256(secret.read_bytes()).hexdigest() != manifest['files']['secrets/mysql-root-password']['sha256']:
        raise RuntimeError('MySQL password file checksum mismatch')
    config = configuration(path)
    volumes = {k: config['volumes'][k]['name'] for k in ('mysql', 'site', 'judge', 'problems')}
    for name in volumes.values():
        if docker('ps', '-aq', '--filter', 'volume=' + name, capture=True).stdout.strip():
            raise RuntimeError('Destination volume is already attached to a container: ' + name)
    print('[1/6] Load the runtime and MySQL images (SHA-256 checked while reading)', flush=True)
    import_stream(['docker', 'load'], bundle / 'images.tar.gz', manifest['files']['images.tar.gz'], 'images')
    if image_id(manifest['runtime_image']) != manifest['runtime_id'] or image_id(manifest['mysql_image']) != manifest['mysql_id']:
        raise RuntimeError('Loaded image IDs do not match the bundle')
    if image_id(config['services']['web']['image']) != manifest['runtime_id']:
        raise RuntimeError('INFOJ_RUNTIME_IMAGE does not refer to the restored image')
    if image_id(config['services']['mysql']['image']) != manifest['mysql_id']:
        raise RuntimeError('INFOJ_MYSQL_IMAGE does not refer to the restored image')
    runtime = manifest['runtime_image']
    print('[2/6] Create empty destination volumes', flush=True)
    for name in volumes.values():
        docker('volume', 'create', name, capture=True)
        docker('run', '--rm', '--pull=never', '--network=none', '--user=0',
               '--mount', f'type=volume,source={name},target=/restore',
               '--entrypoint', 'sh', runtime, '-ec', 'test -z "$(ls -A /restore)"')
    # Write new credentials only after every destination has been confirmed empty.
    # The SQL dump contains the application database, not MySQL system accounts.
    database_password = secrets.token_urlsafe(32)
    (ROOT / 'secrets').mkdir(mode=0o700, exist_ok=True)
    (ROOT / 'secrets/mysql-root-password').write_text(database_password, encoding='utf-8')
    (ROOT / 'secrets/mysql-root-password').chmod(0o600)
    print('[3/6] Restore website data, judge credentials and published problems', flush=True)
    for kind, filename in [('site', 'site-data.tar.gz'), ('judge', 'judge-private.tar.gz'), ('problems', 'problems.tar.gz')]:
        args = ['docker', 'run', '--rm', '-i', '--pull=never', '--network=none', '--user=0',
                '--mount', f'type=volume,source={volumes[kind]},target=/restore',
                '--entrypoint', 'tar', runtime, '-xpf', '-', '-C', '/restore']
        import_stream(args, bundle / filename, manifest['files'][filename], kind)
    print('[4/6] Start MySQL and restore SQL', flush=True)
    compose(path, 'up', '-d', '--pull', 'never', '--no-build', '--wait', '--wait-timeout', '180', 'mysql')
    mysql = containers(path)['mysql']['Id']
    args = ['docker', 'exec', '-i', mysql, 'sh', '-ec',
            'MYSQL_PWD="$(cat /run/secrets/mysql_root_password)" exec mysql --user=root --binary-mode=1 --default-character-set=utf8mb4']
    import_stream(args, bundle / 'database.sql.gz', manifest['files']['database.sql.gz'], 'SQL')
    print('[5/6] Set the public URL from .env', flush=True)
    env = environment()
    settings = dict(database_password=database_password, host=env.get('INFOJ_PUBLIC_HOST', 'infoj.ac.cn'),
                    protocol=env.get('INFOJ_PUBLIC_PROTOCOL', 'http'), port=int(env.get('INFOJ_PUBLIC_PORT', '80')))
    docker('run', '--rm', '-i', '--pull=never', '--network=none', '--user=0',
           '--mount', f'type=volume,source={volumes["site"]},target=/site',
           '--mount', f'type=volume,source={volumes["judge"]},target=/judge',
           '--mount', f'type=bind,source={ROOT / "deploy/configure_cloud.php"},target=/configure.php,readonly',
           '--entrypoint', 'php', runtime, '/configure.php', data=json.dumps(settings).encode())
    print('[6/6] Install code from this checkout and start the website and judge', flush=True)
    update(path)
    print('Restore complete. Future deployments: git pull --ff-only; python3 manage.py update', flush=True)
