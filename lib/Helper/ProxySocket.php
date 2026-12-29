<?php

namespace FriendsOfRedaxo\SearchIt\Helper;

use rex_socket_proxy;

/**
 * Socket for indexing requests via the global socket_proxy setting.
 */
class ProxySocket extends rex_socket_proxy
{
    use EffectiveTimeout;
}
