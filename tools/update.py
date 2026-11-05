"""Deploy this checkout to the configured Docker application volumes."""
import hashlib
import json
import subprocess
import tarfile
import uuid
from .common import ROOT, compose, configuration, containers, docker, run
from .runtime import paused_applications
from .streams import Progress


def source_manifest():
    names = run(['git', '-c', 'safe.directory=' + str(ROOT), 'ls-files', '-z', '--cached', '--others',
                 '--exclude-standard', '--', 'web', 'judger', 'deploy/apache.conf'], capture=True).stdout
    result = {}
    for raw in names.split(b'\0'):
        if not raw:
            continue
        name = raw.decode('utf-8')
        path = ROOT / name
        if not path.exists():
            continue
        if path.is_symlink() or not path.is_file():
            raise RuntimeError('Unsupported application path: ' + name)
        result[name] = dict(sha256=hashlib.sha256(path.read_bytes()).hexdigest(),
                            executable=name == 'judger/judge_client')
    if 'web/index.php' not in result or 'judger/judge_client' not in result:
        raise RuntimeError('The application source is incomplete')
    return result


def update(path, plan_only=False):
    print('[1/4] Read code changes and runtime configuration', flush=True)
    config = configuration(path)
    state = containers(path)
    volumes = {k: config['volumes'][k]['name'] for k in ('site', 'judge')}
    for name in volumes.values():
        docker('volume', 'inspect', name, capture=True)
    image = state['web']['Image'] if state['web'] else config['services']['web']['image']
    helper = 'infoj-code-update-' + uuid.uuid4().hex[:12]
    files = source_manifest()
    docker('run', '-d', '--name', helper, '--pull=never', '--network=none', '--user=0',
           '--mount', f'type=volume,source={volumes["site"]},target=/site',
           '--mount', f'type=volume,source={volumes["judge"]},target=/judge',
           '--entrypoint', 'sleep', image, 'infinity', capture=True)
    try:
        # Stream a tar instead of opening thousands of files through Docker
        # Desktop's Windows bind mount. The helper sees a native Linux tree.
        docker('exec', helper, 'mkdir', '-p', '/source', capture=True)
        names = list(files) + ['tools/container_update.py']
        progress = Progress('code transfer', sum((ROOT / n).stat().st_size for n in names))
        transfer = subprocess.Popen(['docker', 'exec', '-i', helper, 'tar', '-xf', '-', '-C', '/source'], stdin=subprocess.PIPE)
        try:
            with tarfile.open(fileobj=transfer.stdin, mode='w|') as archive:
                for name in names:
                    archive.add(ROOT / name, arcname=name, recursive=False)
                    progress.add((ROOT / name).stat().st_size)
            transfer.stdin.close()
            if transfer.wait():
                raise RuntimeError('Code transfer failed')
            progress.add(0, final=True)
        finally:
            if not transfer.stdin.closed:
                transfer.stdin.close()
            if transfer.poll() is None:
                transfer.kill()
                transfer.wait()
        print('[2/4] Check changed PHP/Python; build native judge code only when needed', flush=True)
        request = json.dumps({'files': files}).encode()
        # Build diagnostics remain visible; the last stdout line contains the plan.
        prepared = subprocess.run(['docker', 'exec', '-i', helper, 'python3',
                                   '/source/tools/container_update.py', 'prepare'],
                                  input=request, stdout=subprocess.PIPE)
        if prepared.returncode:
            raise RuntimeError('Code preparation failed; the running services were not changed')
        plan = json.loads(prepared.stdout.splitlines()[-1])
        print('Plan: ' + json.dumps(plan), flush=True)
        if plan_only:
            print('Plan complete. No application files or services changed.', flush=True)
            return plan
        if plan['changed'] or plan['removed'] or plan['artifacts'] or plan['removed_artifacts']:
            print('[3/4] Apply prepared code; the website briefly stops', flush=True)
            with paused_applications(state):
                docker('exec', helper, 'python3', '/source/tools/container_update.py', 'apply')
        else:
            # Record the managed-file inventory even on the first no-change run.
            docker('exec', helper, 'python3', '/source/tools/container_update.py', 'apply', capture=True)
        print('[4/4] Start services and check the website', flush=True)
        compose(path, 'up', '-d', '--pull', 'never', '--no-build', '--wait', '--wait-timeout', '120')
        current = containers(path)
        for service in ('mysql', 'web', 'judger'):
            if not current[service] or not current[service]['State']['Running']:
                raise RuntimeError(service + ' is not running')
        docker('exec', current['web']['Id'], 'python3', '-c',
               "import urllib.request,subprocess,json; "
               "c=json.loads(subprocess.check_output(['php','-r',\"$c=include '/opt/uoj/web/app/.config.php'; echo json_encode($c['web']['main']);\"])); "
               "host=c['host']+(':'+str(c['port']) if c['port'] not in [80,443] else ''); "
               "op=urllib.request.build_opener(type('NoRedirect',(urllib.request.HTTPRedirectHandler,),{'redirect_request':lambda *a,**k:None})()); "
               "r=op.open(urllib.request.Request('http://127.0.0.1/login',headers={'Host':host}),timeout=10); "
               "assert r.status==200; print('Login page HTTP 200')")
        print('Update complete. Source: ' + str(ROOT), flush=True)
        return plan
    finally:
        docker('rm', '-f', helper, capture=True, check=False)
