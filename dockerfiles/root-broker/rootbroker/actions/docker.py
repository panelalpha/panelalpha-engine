"""The `docker` area: one action per App\\System\\Privileged\\RootDocker method, under the same name.

A host build container gets RootDocker's hardening and nothing a request could add. The daemon resolves a mount
source by name, so each is walked without following links right before the run.
"""


from .. import paths, values
from ..refused import Refused
from . import hostapi, hostbuilds, hostbuildscripts, hostcontainers, hostimages, hostruns
from .sequence import flag, group, nothing, reads, rest, step

LITESPEED_IMAGE = 'litespeedtech/litespeed'
LITESPEED_SERIAL = '/usr/local/lsws/conf/serial.no'
LITESPEED_SERIAL_FILES = ('webserver-config/litespeed/serial.no.tmp', 'webserver-config/openlitespeed/serial.no.tmp')
CA_BUNDLE = '/etc/ssl/certs/ca-certificates.crt'
CA_BUNDLES = ('/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/ca-bundle.pem',
              '/etc/ssl/cert.pem')
PROJECT_CACHES = ('node_modules', 'npm', 'pnpm', 'yarn', 'bun', 'composer')
RESERVED_PREFIXES = ('panelalpha/',)
BUILD_ARGUMENTS = 50
BUILD_ARGUMENT_LIMIT = 1024


def build_user(value):
    """An account's `uid:gid`, never root, since the build runs a recipe's commands on the host's daemon."""
    parts = values.owner(value).split(':')
    if any(not part.isdigit() or int(part) == 0 for part in parts):
        values.refuse('build user', value)
    return value


def build_network(value):
    """The build network, or '' for Docker's default bridge. Never the host's."""
    if value != '' and (values.name(value) == 'host'):
        values.refuse('build network', value)
    return value


def memory(value):
    if not values.MEMORY.fullmatch(values.operand(value)):
        values.refuse('memory', value)
    return value


labels = group(values.name, values.operand)
mount_pairs = group(values.mount_path, values.mount_path)
read_container = reads(
    labels, build_user, memory, build_network, mount_pairs, mount_pairs, values.path,
    group(values.environment_name, values.text), values.image,
)


def build_steps(*kinds):
    return step(hostbuildscripts.build_steps('command', *kinds))


read_js = reads(hostbuildscripts.corepack, flag('ci-install-env'), flag('ignore-yarn-path'))
read_node_steps = reads(read_js, flag('keep-lockfiles'), flag('legacy-openssl'), build_steps(), build_steps())
read_command_steps = reads(
    read_js, build_steps('python', 'rust-packages'),
    build_steps('go', 'cargo-locked', 'gradle-wrapper', 'java-artifact'),
)
read_site_steps = reads(read_js, build_steps(), build_steps())
read_php_steps = reads(
    flag('composer'), hostbuildscripts.php_minor, flag('lock-contradicted'), flag('restricted-plugins'),
    flag('mirrored-lock'), flag('merged-manifests'), group(hostbuildscripts.classmap_directory), build_steps(),
    build_steps('publish'),
)


def operator_image(value):
    """An operator image's name: lowercase with a tag, no digest and no registry host, and none of the engine's."""
    name, _, tag = values.image(value).rpartition(':')
    first, slash, _ = name.partition('/')
    if not name or '/' in tag or '@' in value or value != value.lower():
        values.refuse('operator image', value)
    if slash and ('.' in first or ':' in first or first == 'localhost'):
        values.refuse('operator image with a registry host', value)
    if hostbuilds.plain_name(value).startswith(RESERVED_PREFIXES):
        values.refuse('engine image', value)
    return value


def build_argument_value(value):
    if len(values.text(value)) > BUILD_ARGUMENT_LIMIT:
        values.refuse('build argument value', value[:64] + '...')
    return value


def build_arguments(given):
    found = given.group(values.environment_name, build_argument_value)
    if len(found) > BUILD_ARGUMENTS or len({name for name, _ in found}) != len(found):
        raise Refused(f'more than {BUILD_ARGUMENTS} build arguments, or one named twice')
    return found


def host_build(entrypoint, command, read, script):
    """A build container on the host's daemon running the broker's `script` of the values `read` takes, its mounts
    checked right before the run."""
    def prepare(context, run_labels, user, memory_limit, network, mounts, read_only, workdir, environment, image,
                *given):
        return (hostruns.Spec.hardened(
            memory_limit, image=image, cmd=(*command, script(workdir, *given)), entrypoint=entrypoint, user=user,
            workdir=workdir, environment=tuple(environment), labels=tuple(run_labels), network=network,
            binds=(*binds(context, mounts, ''), *binds(context, read_only, ':ro')),
        ),)
    return hostapi.asking(reads(read_container, read), hostruns.run_container, prepare)


def binds(context, mounts, suffix):
    return [(trust_store(target, source) if suffix else build_source(context, source)) + ':' + target + suffix
            for target, source in mounts]


def build_source(context, source):
    """The account's checkout, `/home/<user>/project`, or its cache below `/var/cache/panelalpha/projects/<user>`."""
    for root, shapes in (('homes', ((None, 'project'),)), ('project-caches', ((None,), (None, PROJECT_CACHES)))):
        rest = paths.below(context.policy.roots[root], source)
        if rest is not None and any(fits(rest, shape) for shape in shapes):
            return context.mount_source(source, (root,))
    raise Refused(f"'{source}' is not a checkout or a project cache a build may mount")


def fits(rest, shape):
    if len(rest) != len(shape):
        return False
    for part, want in zip(rest, shape):
        if want is None:
            values.name(part)
        elif part != want and part not in (want if isinstance(want, tuple) else ()):
            return False
    return True


def trust_store(target, source):
    """The host's CA bundle, mounted read-only where Debian images look for it."""
    if target != CA_BUNDLE or source not in CA_BUNDLES:
        raise Refused(f"'{source}' is not the host's CA bundle")
    return source


def read_file_from_image(context, run_labels, image, path):
    return (hostruns.Spec(
        image=image, cmd=('--', path), entrypoint=('cat',), labels=run_labels, network='none',
        pull=hostruns.PULL_NEVER,
    ),)


def check_litespeed_serial(context, run_labels, serial):
    return (hostruns.Spec(
        image=LITESPEED_IMAGE, cmd=('-r',), entrypoint=('/usr/local/lsws/bin/lshttpd',), labels=run_labels,
        binds=(litespeed_serial(context, serial) + ':' + LITESPEED_SERIAL,),
    ),)


def litespeed_serial(context, serial):
    rest = paths.below(context.policy.roots['engine'], serial)
    if rest is None or '/'.join(rest) not in LITESPEED_SERIAL_FILES:
        raise Refused(f"'{serial}' is not a LiteSpeed serial the engine writes")
    return context.mount_source(serial, ('engine',))


def pruning(read, work):
    return hostapi.asking(read, work, seconds=hostimages.PRUNE_SECONDS)


CONTAINERS = hostcontainers.ACTIONS

IMAGES = {
    'pull': hostapi.asking(reads(values.image), hostimages.pull, seconds=hostimages.SECONDS),
    'inspectImage': hostapi.asking(reads(values.image), hostimages.inspect_image),
    'imageId': hostapi.asking(reads(values.image), hostimages.image_id),
    'imageExposedPorts': hostapi.asking(reads(values.image), hostimages.image_exposed_ports),
    'imagesLastTagTime': hostapi.asking(reads(rest(values.image)), hostimages.images_last_tag_time),
    'imageNames': hostapi.asking(nothing, hostimages.image_names),
    'imageNamesWithSizes': hostapi.asking(nothing, hostimages.image_names_with_sizes),
    'removeImages': hostapi.asking(reads(rest(values.image)), hostimages.remove_images),
    'forceRemoveImages': hostapi.asking(reads(rest(values.image)), hostimages.force_remove_images),
    'pruneBuildCache': pruning(nothing, hostimages.prune_build_cache),
    'pruneBuildCacheUnusedFor': pruning(reads(values.count), hostimages.prune_build_cache_unused_for),
    'pruneBuildCacheAbove': pruning(reads(values.count), hostimages.prune_build_cache_above),
    'pruneBuildCacheUntilFree': pruning(reads(values.count), hostimages.prune_build_cache_until_free),
}

BUILDS = {
    'inspectManifest': hostbuilds.inspect_manifest(reads(values.image)),
    'buildOperatorImage': hostapi.asking(
        reads(operator_image, flag('no-cache'), step(build_arguments)), hostbuilds.operator_build,
    ),
}

RUNS = {
    'nodeBuild': host_build((), ('sh', '-c'), read_node_steps, hostbuildscripts.node_build),
    'commandBuild': host_build((), ('sh', '-c'), read_command_steps, hostbuildscripts.plain_build),
    'phpBuild': host_build(('sh',), ('-e', '-c'), read_php_steps, hostbuildscripts.php_build),
    'composerInstall': host_build(
        ('sh',), ('-c',), reads(hostbuildscripts.php_minor), hostbuildscripts.composer_install,
    ),
    'siteBuild': host_build(('sh',), ('-c',), read_site_steps, hostbuildscripts.plain_build),
    'rustLibraries': host_build(
        (), ('sh', '-c'), reads(hostbuildscripts.rust_library_step), hostbuildscripts.rust_libraries,
    ),
    'readFileFromImage': hostapi.asking(
        reads(labels, values.image, values.path), hostruns.run_container, read_file_from_image,
    ),
    'checkLiteSpeedSerial': hostapi.asking(
        reads(labels, values.mount_path), hostruns.run_container, check_litespeed_serial,
    ),
}

ACTIONS = {**CONTAINERS, **IMAGES, **BUILDS, **RUNS}
