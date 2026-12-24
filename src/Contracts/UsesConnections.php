<?php

namespace Reckless\SiteHealth\Contracts;

/**
 * Optional: implement this alongside Check when a check reads from a database
 * connection other than the one the command runs on.
 */
interface UsesConnections
{
    /**
     * Names of the extra connections (keys of database.connections) the check
     * queries. Each one is wrapped in the same read-only, rolled-back
     * transaction as the main connection. A check that queries a connection it
     * has not declared is reported as an error.
     *
     * @return array<int, string>
     */
    public function connections(): array;
}
