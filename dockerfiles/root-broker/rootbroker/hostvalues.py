"""Values of host commands: addresses, interfaces, a ufw rule's values, a fail2ban list.

The same rules as App\\System\\Privileged\\HostValues, checked again.
"""

import ipaddress
import re

from .values import matching, one_of, optional, refuse

INTERFACE = re.compile(r'[A-Za-z0-9][A-Za-z0-9_.:@-]{0,31}')
PORTS = re.compile(r'[0-9]+(?::[0-9]+)?(?:,[0-9]+(?::[0-9]+)?)*')
PROTOCOL = re.compile(r'[a-z0-9]+')
COMMENT_REFUSED = re.compile(r"['\r\n\x00]")
URL = re.compile(r'https?://[^\s\x00-\x1f\x7f]+', re.IGNORECASE | re.ASCII)
DEVICE = re.compile(r'/dev/[A-Za-z0-9][A-Za-z0-9_.:/-]*')
MASK = re.compile(r'[0-9]{1,3}')
TRUSTED_LINE = re.compile(r'(\S+)(?: # [^\r\n\x00]*)?', re.ASCII)
UFW_ACTIONS = ('allow', 'deny', 'reject', 'limit')
RULE_SCOPES = ('host', 'published')
RULE_DIRECTIONS = ('in', 'out')


family = one_of(('4', '6'), 'IP family')


def parsed_address(value):
    if '%' in value:
        return None
    try:
        return ipaddress.ip_address(value)
    except ValueError:
        return None


def address(value):
    if parsed_address(value) is None:
        refuse('IP address', value)
    return value


def ipv4(value):
    if not isinstance(parsed_address(value), ipaddress.IPv4Address):
        refuse('IPv4 address', value)
    return value


def network(value):
    """`address/mask`, the mask within the address's own family."""
    host, _, mask = value.partition('/')
    parsed = parsed_address(host)
    if parsed is None or not MASK.fullmatch(mask) or int(mask) > parsed.max_prefixlen:
        refuse('network', value)
    return value


def address_or_network(value):
    return network(value) if '/' in value else address(value)


interface = matching(INTERFACE, 'network interface')
url = matching(URL, 'URL')


def device(value):
    if not DEVICE.fullmatch(value) or '/../' in value:
        refuse('block device', value)
    return value


rule_scope = one_of(RULE_SCOPES, 'firewall rule scope')
rule_direction = one_of(RULE_DIRECTIONS, 'firewall rule direction')
rule_action = one_of(UFW_ACTIONS, 'firewall rule action')
rule_protocol = optional(matching(PROTOCOL, 'protocol'))
rule_ports = optional(matching(PORTS, 'ports'))


def rule_address(value):
    """`any`, an address or a network."""
    return value if value == 'any' else address_or_network(value)


def rule_comment(value):
    """One line without a ', or '' for none."""
    if COMMENT_REFUSED.search(value):
        refuse('rule comment', value)
    return value


def trusted_list(value):
    """One `address # comment` line per entry, as UfwFirewall writes a fail2ban trusted list."""
    if value != '' and not value.endswith('\n'):
        refuse('trusted list', value)
    for line in (value.rstrip('\n').split('\n') if value else []):
        match = TRUSTED_LINE.fullmatch(line)
        if match is None:
            refuse('trusted list line', line)
        address_or_network(match.group(1))
    return value
