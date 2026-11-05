#!/usr/bin/env python3
"""One command for local Docker updates and production deployments."""
import argparse
import sys
from tools.common import compose, compose_file


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('command', choices=['update', 'status', 'up', 'stop', 'logs', 'export', 'restore'])
    parser.add_argument('bundle', nargs='?', help='Restore bundle directory')
    parser.add_argument('--local', action='store_true', help='Use the existing ../local-runtime/compose.yaml')
    parser.add_argument('--compose-file', help='Use a different Compose file')
    parser.add_argument('--output', help='Export output directory')
    parser.add_argument('--plan', action='store_true', help='Prepare and check an update without applying it')
    args = parser.parse_args()
    path = compose_file(args.local, args.compose_file)
    if args.command == 'update':
        from tools.update import update
        update(path, plan_only=args.plan)
    elif args.command == 'export':
        from tools.export import export
        export(path, args.output)
    elif args.command == 'restore':
        from tools.restore import restore
        if not args.bundle:
            parser.error('restore requires a bundle directory')
        restore(path, args.bundle)
    elif args.command == 'status':
        compose(path, 'ps')
    elif args.command == 'logs':
        compose(path, 'logs', '--tail', '100', '-f', 'web', 'judger')
    elif args.command == 'up':
        compose(path, 'up', '-d', '--pull', 'never', '--no-build')
    else:
        compose(path, 'stop')


if __name__ == '__main__':
    try:
        main()
    except (RuntimeError, OSError, ValueError) as error:
        print('ERROR: ' + str(error), file=sys.stderr)
        sys.exit(1)
