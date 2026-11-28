"""The `acme` area: App\\System\\Privileged\\RootAcmeChallenges, the HTTP-01 challenge files the web servers serve.

Core names only the domains. The broker makes each directory below the engine's own from the name and walks to it
without following a link.
"""

import posixpath

from .. import paths, values
from ..paths import ENTRY
from ..refused import Refused
from .sequence import Command, reads, step

CHALLENGES = ('data', 'webserver', 'acme-challenges')


def challenge_domain(value):
    """A domain's name as its challenge directory is called: a hostname, never a wildcard."""
    if value.startswith('*'):
        values.refuse('domain', value)
    return values.hostname(value)


def at_least_one_domain(given):
    named = given.rest(challenge_domain)
    if not named:
        raise Refused('no domain given')
    return named


def placed_below_engine(context, *parts):
    engine = context.policy.roots['engine']
    return paths.place(context.placement, posixpath.join(engine, *parts), ENTRY, [engine])


def any_name(domains):
    tests = []
    for domain in domains:
        tests += (['-o'] if tests else []) + ['-name', domain]
    return ['(', *tests, ')']


def remove_challenges(context, domains):
    return ['rm', '-rf', '--', *[placed_below_engine(context, *CHALLENGES, domain) for domain in domains]]


def remove_stale_challenges(context, minutes, domains):
    """Only a directory nothing was added to or removed from for `minutes`, so an issuance in flight keeps its token."""
    return [
        'find', placed_below_engine(context, *CHALLENGES), '-mindepth', '1', '-maxdepth', '1', '-type', 'd',
        *any_name(domains), '-mmin', '+' + minutes, '-exec', 'rm', '-rf', '--', '{}', '+',
    ]


ACTIONS = {
    'removeChallenges': Command(reads(step(at_least_one_domain)), remove_challenges),
    'removeStaleChallenges': Command(reads(values.positive, step(at_least_one_domain)), remove_stale_challenges),
}
