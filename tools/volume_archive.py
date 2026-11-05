"""Export the current data volumes, excluding code, logs and rehearsal tools."""
import json
import os
from pathlib import Path
import sys
import tarfile

ROOT = Path('/volume')


def roots(kind):
    if kind == 'site':
        candidates = ['web/app/storage', 'web/app/.config.php', 'web/.well-known']
        code_images = {'utility', 'logo.png', 'logo_small.png', 'logo_big.png', 'favicon.ico', 'earth_man.png'}
        images = ROOT / 'web/images'
        if images.exists():
            candidates += [p.relative_to(ROOT).as_posix() for p in images.iterdir() if p.name not in code_images]
    elif kind == 'judge':
        candidates = ['.conf.json', '.database.json', 'api']
    else:
        candidates = [p.name for p in ROOT.iterdir() if not p.name.startswith('.migration')]
    return [ROOT / p for p in candidates if (ROOT / p).exists() or (ROOT / p).is_symlink()]


def members(kind):
    # Preserve the volume root's uid/gid and setgid/write bits as well.
    yield ROOT
    for root in roots(kind):
        yield root
        if root.is_dir() and not root.is_symlink():
            for current, directories, files in os.walk(root, followlinks=False):
                for name in directories + files:
                    yield Path(current) / name


if __name__ == '__main__':
    operation, kind = sys.argv[1:]
    if operation == 'size':
        size = count = 0
        for path in members(kind):
            count += 1
            size += 1024 + ((path.stat().st_size + 511) // 512 * 512 if path.is_file() and not path.is_symlink() else 0)
        print(json.dumps(dict(bytes=size, members=count)))
    else:
        with tarfile.open(fileobj=sys.stdout.buffer, mode='w|') as archive:
            for path in members(kind):
                archive.add(path, arcname=path.relative_to(ROOT).as_posix(), recursive=False)
