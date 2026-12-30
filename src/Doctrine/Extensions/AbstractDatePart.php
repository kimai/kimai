<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Doctrine\Extensions;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * Base class for the DQL functions YEAR(), MONTH() and DAY().
 *
 * MySQL and MariaDB have a function with the same name, PostgreSQL uses the SQL standard EXTRACT(),
 * which returns a numeric value and is cast to integer, so all databases return the same type.
 *
 * @see https://www.postgresql.org/docs/current/functions-datetime.html#FUNCTIONS-DATETIME-EXTRACT
 */
abstract class AbstractDatePart extends FunctionNode
{
    private Node|string $value;

    /**
     * @return 'YEAR'|'MONTH'|'DAY'
     */
    abstract protected function getDatePart(): string;

    public function getSql(SqlWalker $sqlWalker): string
    {
        $value = $sqlWalker->walkArithmeticPrimary($this->value);
        $part = $this->getDatePart();

        if ($sqlWalker->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return 'CAST(EXTRACT(' . $part . ' FROM ' . $value . ') AS INTEGER)';
        }

        return $part . '(' . $value . ')';
    }

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->value = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }
}
