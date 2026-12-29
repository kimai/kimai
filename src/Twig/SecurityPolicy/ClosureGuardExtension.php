<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Twig\SecurityPolicy;

use Twig\AbstractTwigCallable;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Expression\ArrowFunctionExpression;
use Twig\Node\Expression\Binary\HasEveryBinary;
use Twig\Node\Expression\Binary\HasSomeBinary;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\TestExpression;
use Twig\Node\Node;
use Twig\Node\Nodes;
use Twig\NodeVisitor\NodeVisitorInterface;
use Twig\Sandbox\SecurityError;
use Twig\TwigFilter;

final class ClosureGuardExtension extends AbstractExtension implements NodeVisitorInterface
{
    /**
     * Functions that execute a given closure, but do not know whether they are called from a sandboxed template:
     * Symfony evaluates closures passed to is_granted() with the ClosureVoter.
     */
    private const array CLOSURE_FUNCTIONS = ['is_granted'];

    private readonly TwigFilter $guard;

    public function __construct()
    {
        $this->guard = new TwigFilter('closure_guard', [self::class, 'guard'], ['needs_is_sandboxed' => true]);
    }

    public function getNodeVisitors(): array
    {
        return [$this];
    }

    public function enterNode(Node $node, Environment $env): Node
    {
        return $node;
    }

    public function leaveNode(Node $node, Environment $env): Node
    {
        if ($node instanceof HasSomeBinary || $node instanceof HasEveryBinary) {
            $node->setNode('right', $this->wrap($node->getNode('right')));
        } elseif ($node instanceof FilterExpression || $node instanceof FunctionExpression || $node instanceof TestExpression) {
            $callable = $node->hasAttribute('twig_callable') ? $node->getAttribute('twig_callable') : null;
            if (!$callable instanceof AbstractTwigCallable || $callable->needsIsSandboxed() || ($node instanceof FunctionExpression && \in_array($callable->getName(), self::CLOSURE_FUNCTIONS, true))) {
                $arguments = $node->getNode('arguments');
                foreach ($arguments as $name => $argument) {
                    $arguments->setNode((string) $name, $this->wrap($argument));
                }
            }
        }

        return $node;
    }

    public function getPriority(): int
    {
        return 10;
    }

    public static function guard(bool $isSandboxed, mixed $value): mixed
    {
        if ($isSandboxed && $value instanceof \Closure) {
            throw new SecurityError('Sandboxed templates must pass arrow functions directly.');
        }

        return $value;
    }

    private function wrap(Node $node): Node
    {
        if ($node instanceof ArrowFunctionExpression || !$node instanceof AbstractExpression) {
            return $node;
        }

        return new FilterExpression($node, $this->guard, new Nodes(), $node->getTemplateLine());
    }
}
