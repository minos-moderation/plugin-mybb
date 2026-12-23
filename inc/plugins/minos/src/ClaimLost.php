<?php

declare(strict_types=1);

namespace Minos\MyBB;

/**
 * The step that was applying a row no longer holds it ({@see Platform::finishClaim}): another
 * run gave its claim back, and the row belongs to whoever takes it next. The step records
 * nothing. No PHP 8 syntax.
 */
final class ClaimLost extends \RuntimeException
{
}
