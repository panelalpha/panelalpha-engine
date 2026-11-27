"""The engine's own host images: each recipe's Dockerfile, which the broker renders from the values core sends.

The templates are `recipes/` beside this package, and core renders the same files to name and check an image, so the
`{{ }}` parts are filled the way App\\Lib\\Deploy\\Template\\Template fills them, byte for byte. A tag is checked
against the recipe it names: its fingerprint is what the values or the Dockerfile hash to.
"""

import hashlib
import os
import re

from . import values
from .refused import Refused

DIRECTORY = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'recipes')

NEWLINE = rb'(?>\r\n|\n|\x0b|\x0c|\r|\x85)'
BLANK = rb'[^\S\r\n]'
BLOCK_LINE = re.compile(
    rb'^(' + BLANK + rb'*)\{\{([#^])\s*([A-Za-z0-9_]+)\s*\}\}' + BLANK + rb'*' + NEWLINE + rb'(.*?)'
    rb'^' + BLANK + rb'*\{\{/\s*\3\s*\}\}' + BLANK + rb'*(?:' + NEWLINE + rb'|\Z)',
    re.M | re.S,
)
BLOCK_INLINE = re.compile(rb'\{\{([#^])\s*([A-Za-z0-9_]+)\s*\}\}([^\r\n]*?)\{\{/\s*\2\s*\}\}')
VARIABLE = re.compile(
    rb'^(' + BLANK + rb'*)\{\{\s*([A-Za-z0-9_]+)\s*\}\}' + BLANK + rb'*(' + NEWLINE + rb'|\Z)'
    rb'|\{\{\s*([A-Za-z0-9_]+)\s*\}\}',
    re.M,
)
PHP_TRIMMED = b' \t\n\r\x00\x0b'

PHP_EXTENSIONS = (
    'amqp', 'apcu', 'bcmath', 'calendar', 'exif', 'ftp', 'gd', 'gettext', 'gmp', 'gnupg', 'igbinary', 'imagick',
    'intl', 'ldap', 'memcached', 'mysqli', 'opcache', 'pcntl', 'pdo_mysql', 'pdo_pgsql', 'pdo_sqlite', 'pgsql',
    'redis', 'soap', 'sockets', 'sysvsem', 'xsl', 'zip',
)
PHP_SYSTEM_PACKAGES = ('ffmpeg', 'mediainfo')
PHP_PORT = '8000'
PHP_PROXY_SCRIPT = '/usr/local/lib/panelalpha/panelalpha-proxy.php'
PHP_FIXED = {
    'installer_image': 'mlocati/php-extension-installer',
    'extensions': ' '.join(PHP_EXTENSIONS),
    'composer_image': 'composer:2',
    'composer_cache_dir': '/var/cache/pa-composer',
    'apache_modules': 'rewrite headers remoteip',
    'ports_path': '/etc/apache2/ports.conf',
    'ports_conf': 'Listen ' + PHP_PORT,
    'vhost_path': '/etc/apache2/sites-available/000-default.conf',
    'php_ini_path': '/usr/local/etc/php/conf.d/panelalpha-defaults.ini',
    'proxy_script_dir': '/usr/local/lib/panelalpha',
    'proxy_script_path': PHP_PROXY_SCRIPT,
    'proxy_ini_path': '/usr/local/etc/php/conf.d/panelalpha-proxy.ini',
    'proxy_ini': 'auto_prepend_file=' + PHP_PROXY_SCRIPT,
    'empty_docroot': '/usr/local/lib/panelalpha/empty-docroot',
    'serve_path': '/usr/local/bin/panelalpha-serve',
    'entrypoint_path': '/usr/local/bin/panelalpha-entrypoint',
    'port': PHP_PORT,
}
PHP_FILES = {
    'php_ini': 'php-base/php-defaults.ini',
    'proxy_script': 'php-base/proxy-headers.php',
    'serve_script': 'php-base/panelalpha-serve.sh',
    'entrypoint_script': 'php-base/panelalpha-base-entrypoint.sh',
}
RUNTIME_PACKAGE_LIMITS = {'ruby': 8, 'python': 20}
NODE_BUILD_REPOSITORY = 'panelalpha/build-node'
BUILD_TOOLS_REPOSITORIES = ('panelalpha/build-rust', 'panelalpha/build-node-tools')

EXTENSION = re.compile(r'[a-z0-9_]+')
PACKAGE = re.compile(r'[a-z0-9][a-z0-9.+-]*')
UPSTREAM_TAG = re.compile(r'[a-z0-9._-]+', re.IGNORECASE)
RECIPE_DATE = re.compile(r'[0-9]{8}')
SLUGGED = re.compile(r'[^a-z0-9._-]+')

extension = values.matching(EXTENSION, 'PHP extension')
package = values.matching(PACKAGE, 'apt package')
system_package = values.one_of(PHP_SYSTEM_PACKAGES, 'system package')


def read(name):
    with open(os.path.join(DIRECTORY, name), 'rb') as file:
        return file.read()


def render(source, given):
    """`source` with its blocks kept or dropped and its variables filled from `given`, as Template::render() does."""
    filled = {name.encode(): value.encode() for name, value in given.items()}
    return fill_variables(expand_blocks(source, filled), filled)


def expand_blocks(text, given):
    while True:
        previous = text
        text = BLOCK_LINE.sub(lambda m: m[4] if keeps(m[2], m[3], given) else b'', text)
        text = BLOCK_INLINE.sub(lambda m: m[3] if keeps(m[1], m[2], given) else b'', text)
        if text == previous:
            return text


def keeps(operator, name, given):
    return (value_of(name, given) != b'') == (operator == b'#')


def fill_variables(text, given):
    def filled(m):
        if m[4] is None:
            return line_value(value_of(m[2], given), m[1], m[3])
        return value_of(m[4], given)
    return VARIABLE.sub(filled, text)


def line_value(value, indent, newline):
    """A tag alone on its line: the value takes the line's indentation, and an empty one takes the line with it."""
    if value == b'':
        return b''
    if indent == b'':
        return value + newline
    return b'\n'.join(indent + line if line else line for line in value.split(b'\n')) + newline


def value_of(name, given):
    if name not in given:
        raise LookupError(f'the recipe asks for {name.decode()}, which it is not given')
    return given[name]


def rtrimmed(content):
    return content.rstrip(PHP_TRIMMED).decode()


def php_base(php_image, extras, packages):
    """The shared PHP base: the standard extensions and Apache, plus `extras` and `packages` in a variant."""
    files = {name: rtrimmed(read(path)) for name, path in PHP_FILES.items()}
    vhost = rtrimmed(render(read('php-base/apache-vhost.stub'), {'port': PHP_PORT}))
    return render(read('php-base.stub'), {
        **PHP_FIXED, **files, 'vhost_conf': vhost, 'php_image': php_image,
        'extras': ' '.join(extras), 'system_packages': ' '.join(packages),
    })


def runtime_base(runtime, image, packages):
    """A runtime's official slim image with the apt packages a source build needs."""
    return render(read(runtime + '-base.stub'), {runtime + '_image': image, 'packages': ' '.join(packages)})


def node_build(image, node_image):
    """A toolchain image with Node copied in from `node_image`."""
    return render(read('node-build.stub'), {'image': image, 'node_image': node_image})


def build_tools(image, packages):
    """A build image with the apt packages a compile needs."""
    return render(read('build-tools.stub'), {'image': image, 'packages': ' '.join(packages)})


def ascending(check, kind):
    """A check of a list: each item by `check`, sorted and with no item twice, as core normalises it."""
    def checked(items):
        items = [check(item) for item in items]
        if any(left >= right for left, right in zip(items, items[1:])):
            values.refuse(kind, ' '.join(items))
        return items
    return checked


php_extras = ascending(extension, 'PHP extension set')
php_packages = ascending(system_package, 'system package set')
apt_packages = ascending(package, 'apt package set')


def runtime_packages(runtime):
    def checked(items):
        items = apt_packages(items)
        if not 1 <= len(items) <= RUNTIME_PACKAGE_LIMITS[runtime]:
            values.refuse(f'{runtime} package count', str(len(items)))
        return items
    return checked


def tool_packages(items):
    items = apt_packages(items)
    if not items:
        values.refuse('apt package count', '0')
    return items


def tagged_image(value):
    """An image named by a tag, never a digest: a recipe's tag is made from it."""
    if '@' in values.image(value) or not UPSTREAM_TAG.fullmatch(upstream_tag(value)):
        values.refuse('tagged image', value)
    return value


def upstream_tag(image):
    name, _, tag = image.rpartition(':')
    return tag if name and '/' not in tag else ''


def split_tag(tag):
    """A base image tag's repository and the part after its last colon."""
    if '@' in values.image(tag) or upstream_tag(tag) == '':
        values.refuse('image tag', tag)
    repository, _, rest = tag.rpartition(':')
    return repository, rest


def short_sha1(text):
    return hashlib.sha1(text if isinstance(text, bytes) else text.encode()).hexdigest()[:8]


def php_variant(extras, packages):
    if not extras and not packages:
        return ''
    joined = ' '.join(extras) + (' +apt ' + ' '.join(packages) if packages else '')
    return '-x' + short_sha1(joined)


def check_php_tag(tag, php_image, extras, packages):
    """`<repository>:<php tag>-pa<recipe date>`, with `-x<hash>` of the extras and packages for a variant."""
    _, rest = split_tag(tag)
    prefix, variant = upstream_tag(php_image) + '-pa', php_variant(extras, packages)
    date = rest[len(prefix):len(rest) - len(variant)] if rest.startswith(prefix) and rest.endswith(variant) else ''
    if not RECIPE_DATE.fullmatch(date) or rest != prefix + date + variant:
        raise Refused(f"'{tag}' is not the tag of the PHP base built from {php_image} with that set")
    return tag


def check_runtime_tag(tag, image, packages):
    """`<repository>:<image tag>-pa<hash of the packages>`."""
    _, rest = split_tag(tag)
    if rest != upstream_tag(image) + '-pa' + short_sha1(' '.join(packages)):
        raise Refused(f"'{tag}' is not the tag of the base built from {image} with those packages")
    return tag


def fingerprinted(repository, image, dockerfile):
    """`<repository>:<slug of the image>-pa<hash of the Dockerfile>`, FingerprintedTag's spelling."""
    slug = SLUGGED.sub('-', image.strip().lower()).strip('-.')
    return f'{repository}:{slug[:80]}-pa{short_sha1(dockerfile)}'


def check_fingerprinted_tag(tag, repositories, image, dockerfile):
    repository, _ = split_tag(tag)
    if repository not in repositories or tag != fingerprinted(repository, image, dockerfile):
        raise Refused(f"'{tag}' is not the tag of the image built from {image} by that recipe")
    return tag
