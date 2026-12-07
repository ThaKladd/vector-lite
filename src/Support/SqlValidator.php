<?php

namespace ThaKladd\VectorLite\Support;

class SqlValidator
{
    /**
     * Validate the operator to avoid SQL injection.
     */
    public static function validateOperator(string $operator): void
    {
        $allowed = ['=', '>', '<', '>=', '<=', '<>', '!='];
        if (! in_array($operator, $allowed, true)) {
            throw new \InvalidArgumentException("Invalid operator [$operator] provided.");
        }
    }

    /**
     * Validate a name that goes into SQL as an identifier (a column alias):
     * letters, digits and underscores, not starting with a digit.
     */
    public static function validateIdentifier(string $identifier): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier) !== 1) {
            throw new \InvalidArgumentException("Invalid identifier [$identifier] provided: use letters, digits and underscores.");
        }
    }

    /**
     * Validate the direction to avoid SQL injection or mistakes.
     */
    public static function validateDirection(string $direction): void
    {
        if (! in_array(strtoupper($direction), ['ASC', 'DESC'], true)) {
            throw new \InvalidArgumentException("Invalid direction [$direction] provided.");
        }
    }
}
