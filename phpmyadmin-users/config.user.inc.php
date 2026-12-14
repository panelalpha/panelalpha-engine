<?php

$cfg['Servers'][1]['auth_type']     = 'signon';
$cfg['Servers'][1]['SignonSession'] = 'PMASignonSession';
$cfg['Servers'][1]['SignonURL']     = 'signon.php';
$cfg['Servers'][1]['SignonCookieParams'] = ['path' => '/phpmyadmin/'];
$cfg['ShowServerInfo'] = false;
// The vhost proxies /phpmyadmin/ here with the prefix stripped, so phpMyAdmin would take / for its root: its
// redirects (an unknown database, a lost session) would land on the project's website, and its cookies would cover
// the whole site. A path only, so the scheme and host stay the request's.
$cfg['PmaAbsoluteUri'] = '/phpmyadmin/';
