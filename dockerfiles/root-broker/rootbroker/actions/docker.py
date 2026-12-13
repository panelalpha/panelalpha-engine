"""The `docker` area: one action per App\\System\\Privileged\\RootDocker method, under the same name.

The daemon resolves a mount source by name, so each is walked without following links right before the run.
"""


from .. import paths, values
from ..refused import Refused
from . import hostapi, hostbuilds, hostcontainers, hostimages, hostruns
from .sequence import flag, group, nothing, reads, rest, step

LITESPEED_IMAGE = 'litespeedtech/litespeed'
LITESPEED_SERIAL = '/usr/local/lsws/conf/serial.no'
LITESPEED_SERIAL_FILES = ('webserver-config/litespeed/serial.no.tmp', 'webserver-config/openlitespeed/serial.no.tmp')
RESERVED_PREFIXES = ('panelalpha/',)
BUILD_ARGUMENTS = 50
BUILD_ARGUMENT_LIMIT = 1024


def build_network(value):
    """The build network, or '' for Docker's default bridge. Never the host's."""
    if value != '' and (values.name(value) == 'host'):
        values.refuse('build network', value)
    return value


labels = group(values.name, values.operand)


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
    'readFileFromImage': hostapi.asking(
        reads(labels, values.image, values.path), hostruns.run_container, read_file_from_image,
    ),
    'checkLiteSpeedSerial': hostapi.asking(
        reads(labels, values.mount_path), hostruns.run_container, check_litespeed_serial,
    ),
}

ACTIONS = {**CONTAINERS, **IMAGES, **BUILDS, **RUNS}
