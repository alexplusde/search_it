<?php

namespace FriendsOfRedaxo\SearchIt\Helper;

use rex_socket;

/**
 * Socket for indexing requests without a proxy.
 *
 * rex_socket::factory() only applies the global socket_proxy when static::class === rex_socket::class; for any
 * subclass, factoryURL() returns a direct connection without affecting the global setting for other consumers.
 */
class DirectSocket extends rex_socket
{
    use EffectiveTimeout;
}
