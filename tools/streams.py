"""Binary-safe, streaming gzip IO with byte-based progress and SHA-256."""
import gzip
import hashlib
from pathlib import Path
import subprocess
import tempfile
import time


class Progress:
    def __init__(self, label, total=None):
        self.label, self.total = label, total
        self.started = time.monotonic()
        self.last = self.started
        self.count = 0

    def add(self, count, final=False):
        self.count += count
        now = time.monotonic()
        if not final and now - self.last < 0.5:
            return
        self.last = now
        elapsed = max(now - self.started, 0.01)
        speed = self.count / elapsed
        if self.total:
            ratio = 1 if final else min(self.count / self.total, 0.999)
            bar = '#' * int(ratio * 24)
            status = f'[{bar:<24}] {ratio * 100:5.1f}%'
            eta = max(0, self.total - self.count) / max(speed, 1)
            status += f' ETA {eta:.0f}s'
        else:
            status = '[complete]' if final else '[streaming]'
        print(f'\r{self.label}: {status} {self.count / 1048576:.1f} MiB '
              f'{speed / 1048576:.1f} MiB/s elapsed {elapsed:.0f}s      ', end='\n' if final else '', flush=True)


def export_stream(args, destination, label, total=None):
    destination = Path(destination)
    partial = destination.with_name(destination.name + '.partial')
    progress = Progress(label, total)
    digest = hashlib.sha256()
    with tempfile.TemporaryFile() as errors, partial.open('xb') as raw:
        class Output:
            def write(self, value):
                digest.update(value)
                return raw.write(value)
            def flush(self):
                raw.flush()
        process = subprocess.Popen([str(a) for a in args], stdout=subprocess.PIPE, stderr=errors)
        try:
            with gzip.GzipFile(filename='', mode='wb', compresslevel=1, fileobj=Output(), mtime=0) as compressed:
                while True:
                    block = process.stdout.read(1024 * 1024)
                    if not block:
                        break
                    compressed.write(block)
                    progress.add(len(block))
            if process.wait():
                errors.seek(0)
                raise RuntimeError(errors.read().decode('utf-8', errors='replace'))
        finally:
            process.stdout.close()
            if process.poll() is None:
                process.kill()
                process.wait()
    partial.replace(destination)
    progress.add(0, final=True)
    return dict(bytes=destination.stat().st_size, sha256=digest.hexdigest(), uncompressed_bytes=progress.count)


def import_stream(args, source, expected, label):
    source = Path(source)
    progress = Progress(label, source.stat().st_size)
    digest = hashlib.sha256()
    with source.open('rb') as raw, tempfile.TemporaryFile() as output:
        class Input:
            def read(self, size=-1):
                value = raw.read(size)
                digest.update(value)
                progress.add(len(value))
                return value
        process = subprocess.Popen([str(a) for a in args], stdin=subprocess.PIPE, stdout=output, stderr=output)
        try:
            with gzip.GzipFile(fileobj=Input(), mode='rb') as compressed:
                while True:
                    block = compressed.read(1024 * 1024)
                    if not block:
                        break
                    process.stdin.write(block)
            process.stdin.close()
            if process.wait():
                output.seek(0)
                raise RuntimeError(output.read().decode('utf-8', errors='replace'))
            if digest.hexdigest() != expected['sha256']:
                raise RuntimeError('SHA-256 mismatch: ' + source.name)
        finally:
            if not process.stdin.closed:
                process.stdin.close()
            if process.poll() is None:
                process.kill()
                process.wait()
    progress.add(0, final=True)
