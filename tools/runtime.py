"""Gracefully stop applications while keeping the database and data volumes intact."""
from contextlib import contextmanager
from .common import docker


@contextmanager
def paused_applications(state):
    active = [state[n] for n in ('judger', 'web') if state.get(n) and state[n]['State']['Running']]
    judge = state.get('judger')
    policies = {}
    try:
        if judge and judge['State']['Running']:
            identity = judge['Id']
            policy = judge['HostConfig']['RestartPolicy']
            policies[identity] = policy['Name'] + (':' + str(policy['MaximumRetryCount'])
                                if policy['Name'] == 'on-failure' and policy['MaximumRetryCount'] else '')
            docker('update', '--restart=no', identity, capture=True)
            print('Waiting for the current judge task to finish...', flush=True)
            # The existing authenticated local socket stops fetching new jobs and
            # exits after the current result has been sent back to the website.
            docker('exec', identity, 'python3', '/opt/uoj/judger/judge_client', 'stop')
            docker('stop', '--time', '10', identity, capture=True)
        web = state.get('web')
        if web and web['State']['Running']:
            docker('stop', '--time', '20', web['Id'], capture=True)
        yield
    finally:
        for identity, policy in policies.items():
            docker('update', '--restart=' + policy, identity, capture=True)
        # Start web before the judge so pending results can be delivered.
        for item in reversed(active):
            docker('start', item['Id'], capture=True)
