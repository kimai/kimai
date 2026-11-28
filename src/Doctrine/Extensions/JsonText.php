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
 * Returns the raw text of a JSON column, so it can be used with string operators like LIKE.
 *
 * MySQL and MariaDB compare JSON columns as strings, PostgreSQL needs an explicit cast.
 */
final class JsonText extends FunctionNode
{
    private Node|string $value;

    public function getSql(SqlWalker $sqlWalker): string
    {
        $value = $sqlWalker->walkArithmeticPrimary($this->value);

        if ($sqlWalker->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return 'CAST(' . $value . ' AS TEXT)';
        }

        return $value;
    }

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->value = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }
}
