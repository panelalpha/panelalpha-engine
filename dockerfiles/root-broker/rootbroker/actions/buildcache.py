"""The `build-cache` area: one action per App\\System\\Privileged\\RootBuildCache method, under the same name.

The containers run a repository's Dockerfile, so every bind-mount source must be one build's work directory below
the build-cache root, walked right before the run. Core names a build by its values; the broker writes buildctl's
words itself.
"""

import re

from .. import dockerapi, paths, values
from ..refused import Refused
from . import hostapi, hostruns
from .docker import build_network
from .rootscripts import BUILD_CACHE_RUN, BUILD_CACHE_WORK, HOST_CACHE_REGISTRY, PUBLISH_IMAGE
from .sequence import group, reads

BUILDKIT_IMAGE = 'moby/buildkit:v0.34.1'
RAILPACK_PLAN = 'railpack-plan-tmp.json'
TAG = re.compile(r'[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}')
STORE = re.compile(r'base[0-9]+')
MOUNTS = {
    '/src': re.compile(r'src'),
    '/plan': re.compile(r'plan'),
    '/out': re.compile(r'out-[0-9a-f]{8}'),
    '/oci': re.compile(r'layout-[0-9a-f]{8}'),
    'layouts': re.compile(r'layout-[0-9a-f]{8}'),
}
BUILDCTL_HEAD = ('build', '--progress=plain', '--frontend', 'dockerfile.v0')
BUILDCTL_TAIL = ('--export-cache', 'type=local,dest=/out,mode=max,oci-mediatypes=true,image-manifest=true')
RAILPACK_FRONTEND = 'ghcr.io/railwayapp/railpack-frontend:latest'
STAGE = re.compile(r'[A-Za-z][A-Za-z0-9_.-]*')
BUILD_ARG_NAME = re.compile(r'[^\s=\x00-][^\s=\x00]*')
DIGEST = re.compile(values.IMAGE_DIGEST)


memory = values.matching(values.MEMORY, 'memory limit')
tag = values.matching(TAG, 'tag')
read_sandbox = reads(build_network, memory, values.positive)
registry = values.one_of((HOST_CACHE_REGISTRY,), 'registry')
stage = values.optional(values.matching(STAGE, 'build stage'))
build_arg_name = values.matching(BUILD_ARG_NAME, 'build argument')
digest = values.matching(DIGEST, 'image digest')


class Work:
    """The one build work directory every mount of a run must come from."""

    def __init__(self, context):
        self.context = context
        self.directory = None

    def source(self, target, source):
        rest = paths.below(self.context.policy.roots['engine'], source)
        shape = MOUNTS['layouts'] if target.startswith('/layouts/') else MOUNTS.get(target)
        if target.startswith('/layouts/') and not STORE.fullmatch(target.removeprefix('/layouts/')):
            raise Refused(f"'{target}' is not a layout a build reads")
        fits = (rest is not None and len(rest) == 4 and rest[:2] == list(BUILD_CACHE_WORK)
                and BUILD_CACHE_RUN.fullmatch(rest[2]) and shape is not None and shape.fullmatch(rest[3]))
        if not fits or self.directory not in (None, rest[2]):
            raise Refused(f"'{source}' is not this build's directory for {target}")
        self.directory = rest[2]
        return self.context.mount_source(source, ('engine',))

    def mounts(self, pairs, suffix):
        return [self.source(target, source) + ':' + target + suffix for target, source in pairs]


def below_checkout(value, kind):
    """A path inside the checkout, as a deploy names it: relative, never climbing out, never an option."""
    if value.startswith('-'):
        values.refuse(kind, value)
    try:
        return values.relative_path(value)
    except Refused:
        values.refuse(kind, value)


def context_directory(value):
    return '/src' if value == '' else '/src/' + below_checkout(value, 'build context')


def dockerfile(value):
    return below_checkout(value, 'Dockerfile')


build_args = group(build_arg_name, values.text)
layouts = group(values.image, tag, digest, values.mount_path)


def buildctl(context, dockerfile_directory, options):
    """`buildctl build` of one Dockerfile frontend run, exporting only its cache to /out."""
    return (*BUILDCTL_HEAD, '--local', 'context=' + context, '--local', 'dockerfile=' + dockerfile_directory, *options,
            *BUILDCTL_TAIL)


def frontend_options(filename, target, args):
    target_option = ('--opt', 'target=' + target) if target else ()
    arg_options = tuple(word for name, value in args for word in ('--opt', f'build-arg:{name}={value}'))
    return ('--opt', 'filename=' + filename, *target_option, *arg_options)


def layout_options(layouts):
    """Each operator base as the store `base<n>` and the named context its `FROM` resolves to."""
    options = ()
    for index, (ref, layout_tag, layout_digest, _) in enumerate(layouts):
        store = f'base{index}'
        options += ('--oci-layout', f'{store}=/layouts/{store}',
                    '--opt', f'context:{ref}=oci-layout://{store}:{layout_tag}@{layout_digest}')
    return options


def build_kit(context, name, limit, pids, read_only, out, cmd):
    work = Work(context)
    return (hostruns.Spec(
        image=BUILDKIT_IMAGE, cmd=cmd, entrypoint=('buildctl-daemonless.sh',),
        binds=(*work.mounts(read_only, ':ro'), *work.mounts([('/out', out)], '')), network=name,
        runtime=dockerapi.SYSBOX_RUNTIME, memory=hostruns.memory_bytes(limit), pids_limit=int(pids),
    ),)


def build_dockerfile(context, name, limit, pids, source, out, directory, filename, target, args, layouts):
    stores = [(f'/layouts/base{index}', layout[3]) for index, layout in enumerate(layouts)]
    options = (*frontend_options(filename, target, args), *layout_options(layouts))
    cmd = buildctl(directory, directory, options)
    return build_kit(context, name, limit, pids, [('/src', source), *stores], out, cmd)


def build_railpack(context, name, limit, pids, source, plan, out):
    options = frontend_options(RAILPACK_PLAN, '', [('BUILDKIT_SYNTAX', RAILPACK_FRONTEND)])
    cmd = buildctl('/src', '/plan', options)
    return build_kit(context, name, limit, pids, [('/src', source), ('/plan', plan)], out, cmd)


def railpack_prepare(context, name, limit, pids, image, source, plan):
    work = Work(context)
    return (hostruns.Spec(
        image=image, cmd=('prepare', '.', '--plan-out', '/plan/' + RAILPACK_PLAN), entrypoint=('railpack',),
        workdir='/src', binds=(*work.mounts([('/src', source)], ':ro'), *work.mounts([('/plan', plan)], '')),
        network=name, runtime=dockerapi.SYSBOX_RUNTIME, memory=hostruns.memory_bytes(limit), pids_limit=int(pids),
    ),)


def copy_image_to_layout(context, address, ref, directory, name):
    if not ref.startswith(address + '/'):
        values.refuse('image in the cache registry', ref)
    return (hostruns.Spec(
        image=PUBLISH_IMAGE, user='0:0', network='host',
        cmd=('--host', f'reg={address},tls=disabled', 'image', 'copy', ref, f'ocidir:///oci:{name}'),
        binds=Work(context).mounts([('/oci', directory)], ''),
    ),)


ACTIONS = {
    'buildDockerfile': hostapi.asking(
        reads(read_sandbox, values.mount_path, values.mount_path, context_directory, dockerfile, stage, build_args,
              layouts),
        hostruns.run_container, build_dockerfile,
    ),
    'buildRailpack': hostapi.asking(
        reads(read_sandbox, values.mount_path, values.mount_path, values.mount_path), hostruns.run_container,
        build_railpack,
    ),
    'railpackPrepare': hostapi.asking(
        reads(read_sandbox, values.image, values.mount_path, values.mount_path),
        hostruns.run_container, railpack_prepare,
    ),
    'copyImageToLayout': hostapi.asking(
        reads(registry, values.image, values.mount_path, tag), hostruns.run_container, copy_image_to_layout,
    ),
}
