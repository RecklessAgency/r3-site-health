<?php

namespace Reckless\SiteHealth\Exceptions;

use RuntimeException;

/**
 * A configured table or column name is not a plain identifier.
 */
class InvalidConfig extends RuntimeException {}
