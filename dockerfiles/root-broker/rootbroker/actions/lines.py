"""The `lines` area: one action per method of App\\System\\Privileged\\RootDockerLines, RootComposeLines and RootFileLines.

Each is one request a caller pastes into a larger script as a line, so only that line runs as root. The image and
build lines go to the host's daemon through its Engine API; the rest are commands.
"""

from .. import recipes, values
from ..paths import EXISTING
from . import Action, Param, docker, hostapi, hostbuilds, hostimages
from .builders import script
from .compose import in_account
from .rootscripts import in_cache_registry
from .sequence import flag, reads, step

ENGINE = ('engine',)

REMOVE_SCRIPTS = r'''rm -- "$1"/*.sh'''
REMOVE_SCRIPTS_IF_ANY = r'''rm -f -- "$1"/*.sh'''
REMOVE_PROXY_RULE_CONFIGS_IF_ANY = r'''rm -f -- "$1"/proxy-rule-*.conf'''
EMPTY_DIRECTORY = r'''rm -rf -- "$1"/* "$1"/.*'''


cache_registry_image = in_cache_registry('image to push')


def glob_in(text):
    return Action((Param(values.path, EXISTING, ENGINE, writes=True),), script(text))


IMAGES = {
    'inspectImage': docker.IMAGES['inspectImage'],
    'imageLabel': hostapi.asking(reads(values.image, values.name), hostimages.image_label),
    'pullQuietly': hostapi.asking(reads(values.image), hostimages.pull_quietly, seconds=hostimages.SECONDS),
    'pushQuietly': hostapi.asking(reads(cache_registry_image), hostimages.push_quietly, seconds=hostimages.SECONDS),
    'tag': hostapi.asking(reads(values.image, values.image), hostimages.tag_image),
    'removeImage': hostapi.asking(reads(values.image), hostimages.remove_image),
    'isRunning': docker.CONTAINERS['isRunning'],
}

def listed(check):
    """A counted list of single values, checked as a whole by `check`."""
    return step(lambda given: check([value for value, in given.group(str)]))


def php_base(context, tag, pull, php_image, extras, packages):
    dockerfile = recipes.php_base(php_image, extras, packages)
    return recipes.check_php_tag(tag, php_image, extras, packages), pull, dockerfile


def runtime_base(runtime):
    def prepare(context, tag, pull, image, packages):
        dockerfile = recipes.runtime_base(runtime, image, packages)
        return recipes.check_runtime_tag(tag, image, packages), pull, dockerfile
    return prepare


def node_build(context, tag, pull, image, node_image):
    dockerfile = recipes.node_build(image, node_image)
    return recipes.check_fingerprinted_tag(tag, (recipes.NODE_BUILD_REPOSITORY,), image, dockerfile), pull, dockerfile


def build_tools(context, tag, pull, image, packages):
    dockerfile = recipes.build_tools(image, packages)
    return recipes.check_fingerprinted_tag(tag, recipes.BUILD_TOOLS_REPOSITORIES, image, dockerfile), pull, dockerfile


def recipe_build(read, prepare):
    """A build of one of the broker's recipes: the tag and whether to pull, then the recipe's values."""
    return hostapi.asking(reads(values.image, flag('pull'), read), hostbuilds.recipe_build, prepare)


def runtime_recipe(runtime):
    return recipe_build(
        reads(recipes.tagged_image, listed(recipes.runtime_packages(runtime))), runtime_base(runtime),
    )


BUILDS = {
    'buildPhpBaseImage': recipe_build(
        reads(recipes.tagged_image, listed(recipes.php_extras), listed(recipes.php_packages)), php_base,
    ),
    'buildRubyBaseImage': runtime_recipe('ruby'),
    'buildPythonBaseImage': runtime_recipe('python'),
    'buildNodeBuildImage': recipe_build(reads(values.image, values.image), node_build),
    'buildToolsImage': recipe_build(reads(values.image, listed(recipes.tool_packages)), build_tools),
    'buildQuietly': hostapi.asking(reads(values.image, values.path), hostbuilds.quiet_build, hostbuilds.quiet_context),
}

ACTIONS = {
    **IMAGES,
    **BUILDS,
    'composePull': in_account('pull'),
    'composeBuild': in_account('build'),
    'removeScripts': glob_in(REMOVE_SCRIPTS),
    'removeScriptsIfAny': glob_in(REMOVE_SCRIPTS_IF_ANY),
    'removeProxyRuleConfigsIfAny': glob_in(REMOVE_PROXY_RULE_CONFIGS_IF_ANY),
    'emptyDirectory': glob_in(EMPTY_DIRECTORY),
}
