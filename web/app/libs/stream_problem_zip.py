"""Compress canonical problem files directly to stdout; never create a ZIP file."""
import json
import os
from pathlib import Path, PurePosixPath
import stat
import sys
import zipfile


def entries(request):
    root = Path(request['root']).resolve(strict=True)
    if not root.is_dir():
        raise ValueError('Missing problem directory')
    prefix = request.get('prefix', '')
    if prefix and (not prefix.isdigit() or int(prefix) <= 0):
        raise ValueError('Invalid archive prefix')
    selected = request.get('files')
    if selected is None:
        selected = {}
        for directory, dirs, names in os.walk(root, followlinks=False):
            dirs[:] = sorted(name for name in dirs if not name.startswith(('.uoj-', '.migration')))
            for name in sorted(names):
                if name.startswith(('.uoj-', '.migration')):
                    continue
                relative = (Path(directory) / name).relative_to(root).as_posix()
                if relative == 'download.zip':
                    continue
                selected[relative] = relative
    result = []
    for name, relative in selected.items():
        archive_name = PurePosixPath(name)
        if archive_name.is_absolute() or any(part in ('..', '.') for part in archive_name.parts) or '\\' in name:
            raise ValueError('Unsafe ZIP entry')
        source = root / relative
        if source.is_symlink() or not stat.S_ISREG(source.stat().st_mode) or not source.resolve().is_relative_to(root):
            raise ValueError('Unsafe or missing problem file')
        result.append((source, (prefix + '/' if prefix else '') + archive_name.as_posix()))
    return result


def main():
    selected = entries(json.load(sys.stdin))
    print('READY', file=sys.stderr, flush=True)
    with zipfile.ZipFile(sys.stdout.buffer, 'w', compression=zipfile.ZIP_DEFLATED,
                         compresslevel=3, allowZip64=True, strict_timestamps=False) as archive:
        for source, name in selected:
            archive.write(source, name)


if __name__ == '__main__':
    try:
        main()
    except BrokenPipeError:
        raise SystemExit(1)
    except Exception as error:
        print(str(error)[:500], file=sys.stderr, flush=True)
        raise SystemExit(1)
