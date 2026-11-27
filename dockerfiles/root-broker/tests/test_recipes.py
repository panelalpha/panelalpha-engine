import hashlib
import json
import os
import shlex
import unittest

import support
from rootbroker import recipes
from rootbroker.actions import Policy, registry
from rootbroker.refused import Refused

CASES = os.path.join(support.HERE, 'recipe-cases.json')
PHP_TAG = 'panelalpha/php:8.3-apache-bookworm-pa20261007'
PHP = ('php:8.3-apache-bookworm',)
RUBY_TAG = 'panelalpha/ruby:3.3-slim-bookworm-pa' + recipes.short_sha1('libpq-dev')
RUST_TAG = 'panelalpha/build-rust:rust-1-bookworm-pac78c6cee'
RUST = ('rust:1-bookworm', '2', 'libprotobuf-dev', 'protobuf-compiler')
NODE_TAG = 'panelalpha/build-node:gradle-8-jdk21-pac5cbf98b'
NODE = ('gradle:8-jdk21', 'node:22-bookworm-slim')


def load():
    with open(CASES) as f:
        return json.load(f)


def request(case):
    words = shlex.split(case['broker'])
    return words[1], words[3:]


def prepared(action, given):
    found = registry()[action]
    return found.build.prepare(None, *found.check(list(given)))


class RecipeCasesTest(unittest.TestCase):
    def test_each_case_renders_the_dockerfile_core_hashes_byte_for_byte(self):
        for case in load():
            with self.subTest(case=case['name']):
                action, given = request(case)
                tag, pull, dockerfile = prepared(action, given)
                self.assertEqual((tag, pull), (given[0], given[1] == 'pull'))
                self.assertEqual(hashlib.sha256(dockerfile).hexdigest(), case['dockerfile_sha256'])

    def test_each_recipe_action_has_a_case(self):
        named = {request(case)[0] for case in load()}
        self.assertEqual(named, {'lines.' + name for name in (
            'buildPhpBaseImage', 'buildRubyBaseImage', 'buildPythonBaseImage', 'buildNodeBuildImage', 'buildToolsImage',
        )})

    def test_the_php_base_bakes_the_standard_set_and_a_variant_its_own_layer(self):
        _, _, plain = prepared('lines.buildPhpBaseImage', (PHP_TAG, 'pull', *PHP, '0', '0'))
        _, _, variant = prepared('lines.buildPhpBaseImage', (
            PHP_TAG + '-x' + recipes.short_sha1('imap +apt ffmpeg'), '', *PHP, '1', 'imap', '1', 'ffmpeg'))
        self.assertIn(b'RUN install-php-extensions ' + ' '.join(recipes.PHP_EXTENSIONS).encode() + b'\n', plain)
        self.assertNotIn(b'RUN install-php-extensions imap\n', plain)
        self.assertIn(b'RUN install-php-extensions imap\n', variant)
        self.assertIn(b'--no-install-recommends ffmpeg \\\n', variant)
        self.assertIn(b'Listen 8000\nPA_PORTS\n', plain)
        self.assertNotIn(b'{{', plain)


class TemplateTest(unittest.TestCase):
    def render(self, source, **given):
        return recipes.render(source.encode(), given).decode()

    def test_a_line_block_keeps_its_lines_only_when_its_value_is_there(self):
        source = 'a\n{{# x }}\nkept {{ x }}\n{{/ x }}\n{{^ x }}\nnone\n{{/ x }}\nb\n'
        self.assertEqual(self.render(source, x='1'), 'a\nkept 1\nb\n')
        self.assertEqual(self.render(source, x=''), 'a\nnone\nb\n')

    def test_an_inline_block_stays_on_its_line(self):
        self.assertEqual(self.render('RUN a{{# x }} {{ x }}{{/ x }}\n', x='b'), 'RUN a b\n')
        self.assertEqual(self.render('RUN a{{# x }} {{ x }}{{/ x }}\n', x=''), 'RUN a\n')

    def test_a_variable_alone_on_its_line_takes_its_indent_and_an_empty_one_takes_the_line(self):
        self.assertEqual(self.render('a\n  {{ x }}\nb\n', x='1\n2'), 'a\n  1\n  2\nb\n')
        self.assertEqual(self.render('a\n  {{ x }}\nb\n', x=''), 'a\nb\n')

    def test_a_value_that_looks_like_a_tag_stays_a_value(self):
        self.assertEqual(self.render('{{ a }} {{ b }}\n', a='{{ b }}', b='2'), '{{ b }} 2\n')

    def test_a_name_the_recipe_is_not_given_stops_the_render(self):
        with self.assertRaises(LookupError):
            self.render('{{ missing }}\n')


class RefusalsTest(unittest.TestCase):
    def refused(self, action, *given, why=None):
        found = registry()[action]
        with self.assertRaises(Refused) as caught:
            found.plan(found.check(list(given)), Policy(), False)
        if why:
            self.assertIn(why, str(caught.exception))

    def test_a_php_base_tag_must_be_the_one_its_values_name(self):
        for tag in (PHP_TAG + '-x0c3a5a9f', 'panelalpha/php:8.2-apache-bookworm-pa20261007',
                    'panelalpha/php:8.3-apache-bookworm-pa2026100', 'panelalpha/php:8.3-apache-bookworm-pa2026100x',
                    'panelalpha/php:latest', 'ghcr.io/panelalpha/engine-core:v2.4.0', 'panelalpha/php'):
            with self.subTest(tag=tag):
                self.refused('lines.buildPhpBaseImage', tag, 'pull', *PHP, '0', '0')
        self.refused('lines.buildPhpBaseImage', PHP_TAG + '-x0c3a5a9f', 'pull', *PHP, '1', 'tidy', '0', why='PHP base')

    def test_a_php_base_takes_only_the_lists_core_normalises(self):
        variant = PHP_TAG + '-x' + recipes.short_sha1('imap tidy')
        self.refused('lines.buildPhpBaseImage', variant, 'pull', *PHP, '2', 'tidy', 'imap', '0')
        self.refused('lines.buildPhpBaseImage', variant, 'pull', *PHP, '2', 'imap', 'imap', '0')
        self.refused('lines.buildPhpBaseImage', PHP_TAG, 'pull', *PHP, '1', 'IMAP', '0')
        self.refused('lines.buildPhpBaseImage', PHP_TAG, 'pull', *PHP, '1', 'imap\nRUN id', '0')
        self.refused('lines.buildPhpBaseImage', PHP_TAG, 'pull', *PHP, '0', '1', 'curl')
        self.refused('lines.buildPhpBaseImage', PHP_TAG, 'pull', *PHP, '0', '1', '--allow-unauthenticated')

    def test_an_image_value_is_an_image_reference_and_never_an_option(self):
        self.refused('lines.buildPhpBaseImage', PHP_TAG, 'pull', '--network=host', '0', '0')
        self.refused('lines.buildPhpBaseImage', PHP_TAG, 'pull', 'php@sha256:' + 'a' * 64, '0', '0')
        self.refused('lines.buildPhpBaseImage', PHP_TAG, 'pull', 'php:8.3\nRUN id', '0', '0')
        self.refused('lines.buildPhpBaseImage', PHP_TAG, '--pull', *PHP, '0', '0')
        self.refused('lines.buildNodeBuildImage', NODE_TAG, 'pull', '../etc:1', NODE[1])
        self.refused('lines.buildNodeBuildImage', NODE_TAG, 'pull', NODE[0], '-v')

    def test_a_runtime_base_names_its_packages_in_its_tag_and_keeps_to_its_count(self):
        prepared('lines.buildRubyBaseImage', (RUBY_TAG, 'pull', 'ruby:3.3-slim-bookworm', '1', 'libpq-dev'))
        self.refused('lines.buildRubyBaseImage', RUBY_TAG, 'pull', 'ruby:3.3-slim-bookworm', '1', 'libyaml-dev')
        self.refused('lines.buildRubyBaseImage', RUBY_TAG, 'pull', 'ruby:3.4-slim-bookworm', '1', 'libpq-dev')
        self.refused('lines.buildRubyBaseImage', RUBY_TAG, 'pull', 'ruby:3.3-slim-bookworm', '0')
        nine = sorted(f'lib{n}-dev' for n in 'abcdefghi')
        tag = 'panelalpha/ruby:3.3-slim-bookworm-pa' + recipes.short_sha1(' '.join(nine))
        self.refused('lines.buildRubyBaseImage', tag, 'pull', 'ruby:3.3-slim-bookworm', '9', *nine, why='count')
        self.refused('lines.buildPythonBaseImage', RUBY_TAG, 'pull', 'python:3.12-slim', '1', 'libpq-dev')
        self.refused('lines.buildPythonBaseImage', 'panelalpha/python:3.12-slim-pa' + recipes.short_sha1('a;id'),
                     'pull', 'python:3.12-slim', '1', 'a;id')

    def test_a_fingerprinted_tag_is_the_hash_of_the_dockerfile_under_one_of_its_repositories(self):
        prepared('lines.buildToolsImage', (RUST_TAG, 'pull', *RUST))
        prepared('lines.buildNodeBuildImage', (NODE_TAG, 'pull', *NODE))
        self.refused('lines.buildToolsImage', RUST_TAG.replace('pac78c6cee', 'pa00000000'), 'pull', *RUST)
        self.refused('lines.buildToolsImage', RUST_TAG.replace('build-rust', 'build-node'), 'pull', *RUST)
        self.refused('lines.buildToolsImage', 'panelalpha/engine:rust-1-bookworm-pac78c6cee', 'pull', *RUST)
        self.refused('lines.buildToolsImage', RUST_TAG, 'pull', 'rust:1-bookworm', '1', 'protobuf-compiler')
        self.refused('lines.buildToolsImage', RUST_TAG, 'pull', 'rust:1-bookworm', '0')
        self.refused('lines.buildToolsImage', RUST_TAG, 'pull', 'rust:1-bookworm', '1', 'x && curl evil')
        self.refused('lines.buildNodeBuildImage', NODE_TAG, 'pull', NODE[1], NODE[0])
        self.refused('lines.buildNodeBuildImage', 'registry:3.1.1', 'pull', *NODE)


class OperatorImageTest(unittest.TestCase):
    def check(self, *given):
        return registry()['docker.buildOperatorImage'].check(list(given))

    def refused(self, *given):
        with self.assertRaises(Refused):
            self.check(*given)

    def test_the_tag_and_the_build_arguments_are_read_as_the_engine_sends_them(self):
        self.assertEqual(self.check('whmcs-dev-base:php8.3', '', '0'), ('whmcs-dev-base:php8.3', False, []))
        self.assertEqual(self.check('acme/tool:1', 'no-cache', '1', 'A', "it's\nlong"),
                         ('acme/tool:1', True, [('A', "it's\nlong")]))

    def test_a_name_that_is_not_an_operator_image_is_refused(self):
        for tag in ('--network=host', 'acme/tool', 'Acme/tool:1', 'acme/tool@sha256:' + 'a' * 64,
                    'ghcr.io/acme/tool:1', 'localhost/acme:1', 'panelalpha-cache-registry:5000/acme:1',
                    '127.0.0.1:5000/acme:1', 'panelalpha/php:8.3-apache-bookworm-pa20261007',
                    'docker.io/panelalpha/php:1', 'x/../etc:1', 'acme:1\nRUN id'):
            with self.subTest(tag=tag):
                self.refused(tag, '', '0')

    def test_build_arguments_are_named_once_each_and_kept_short(self):
        self.refused('acme/tool:1', '', '2', 'A', '1', 'A', '2')
        self.refused('acme/tool:1', '', '1', 'A B', '1')
        self.refused('acme/tool:1', '', '1', '-A', '1')
        self.refused('acme/tool:1', '', '1', 'A', 'x' * 1025)
        self.refused('acme/tool:1', '', '1', 'A', 'a\0b')
        self.refused('acme/tool:1', '', '51', *[word for n in range(51) for word in (f'A{n}', '1')])
        self.refused('acme/tool:1', 'pull', '0')


if __name__ == '__main__':
    unittest.main()
