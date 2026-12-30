<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** A first-admin bootstrap cannot replace an existing or previously bootstrapped assignment. */
final class InstanceSuperAdminAlreadyBootstrappedException extends RuntimeException {}
