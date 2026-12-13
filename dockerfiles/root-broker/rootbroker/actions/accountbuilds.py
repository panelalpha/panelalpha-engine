"""`account-docker.build`: what core builds a project with, in a throwaway container on the account's own daemon.

Core names the image, the command, the mounts and the environment, so a new build is core's alone. The daemon resolves
every mount in the account's container: a named volume, a path in the account's home or its own project cache, and the
CA bundle of the account's image. The container runs as the account, whose uid is never root's, with RootAccountDocker's
hardening and nothing a request could add.
"""

import posixpath

from .. import paths, values
from . import hostruns
from .accountdocker import asking
from .accountrun import absolute, bind_mode, command, in_home
from .sequence import group, reads, step

CA_BUNDLE = '/etc/ssl/certs/ca-certificates.crt'


def memory(value):
    if not values.MEMORY.fullmatch(values.operand(value)):
        values.refuse('memory', value)
    return value


read_build = reads(
    group(values.name, values.operand), memory, group(values.operand, absolute, bind_mode), values.path,
    group(values.environment_name, values.text), values.image, group(values.text), step(command),
)


def build(context, account, labels, memory_limit, mounts, workdir, environment, image, entrypoint, argv):
    return (hostruns.Spec.hardened(
        memory_limit, image=image, cmd=tuple(argv), entrypoint=tuple(word for (word,) in entrypoint),
        user=f'{account.uid}:{account.gid}', workdir=workdir, environment=tuple(environment), labels=tuple(labels),
        binds=(*(f'{build_source(context, account, source)}:{target}:{mode}' for source, target, mode in mounts),
               f'{CA_BUNDLE}:{CA_BUNDLE}:ro'),
    ),)


def build_source(context, account, source):
    """The account's own project cache or a path in it, else what `account-docker.run` may mount."""
    cache = posixpath.join(context.policy.roots['project-caches'], account.name)
    if source.startswith('/') and paths.below(cache, absolute(source)) is not None:
        return source
    return in_home(account, source)


ACTIONS = {'build': asking(read_build, hostruns.run_container, build)}
