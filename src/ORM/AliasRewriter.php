<?php
declare(strict_types=1);

/**
 * CakePHP(tm) : Rapid Development Framework (https://cakephp.org)
 * Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright     Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 * @link          https://cakephp.org CakePHP(tm) Project
 * @since         5.5.0
 * @license       https://opensource.org/licenses/mit-license.php MIT License
 */
namespace Cake\ORM;

use Cake\Database\Exception\DatabaseException;
use Cake\Database\Expression\FieldInterface;
use Cake\Database\Expression\IdentifierExpression;
use Cake\Database\Expression\QueryExpression;
use Cake\Database\ExpressionInterface;
use Cake\Database\Query\SelectQuery;
use Cake\ORM\Query\SelectQuery as OrmSelectQuery;

/**
 * Rewrites table aliases referenced in `Alias.field` identifiers, conditions and
 * query clauses.
 *
 * Used when associations are joined under an alias derived from their association
 * path (see `Database.deepAssociations`) to point references to the original alias
 * at the alias used in the query.
 *
 * Sub-queries are rewritten as well, except for the aliases they define themselves,
 * so correlated sub-queries can reference aliases of the outer query.
 *
 * @internal
 */
class AliasRewriter
{
    /**
     * The aliases that have been rewritten, as original alias => new alias.
     *
     * @var array<string, string>
     */
    protected array $used = [];

    /**
     * Regex matching the aliases to rewrite or reject, null when there are none.
     *
     * @var string|null
     */
    protected ?string $pattern = null;

    /**
     * Constructor
     *
     * @param array<string, string> $aliasMap Map of original aliases to the aliases used in the query.
     * @param array<string, list<string>> $ambiguous Aliases that cannot be rewritten as they map to several
     *   aliases in the query. Referencing them throws an exception listing the candidates.
     */
    public function __construct(protected array $aliasMap, protected array $ambiguous = [])
    {
        $names = array_keys($aliasMap + $ambiguous);
        if ($names) {
            usort($names, fn(string $a, string $b): int => strlen($b) <=> strlen($a));
            $names = array_map(fn(string $name): string => preg_quote($name, '/'), $names);
            $names = implode('|', $names);
            // An alias, bare or quoted, followed by a dot and not preceded by a word character or a dot.
            $this->pattern = '/(?<![\w.])(?|"(' . $names . ')"|`(' . $names . ')`|\[(' . $names . ')\]|' .
                '(?<!["`\[])(' . $names . '))(?=\.)/u';
        }
    }

    /**
     * Returns the aliases that have been rewritten so far, as original alias => new alias.
     *
     * @return array<string, string>
     */
    public function used(): array
    {
        return $this->used;
    }

    /**
     * Rewrites the aliases referenced in a string such as `Alias.field`, `"Alias"."field"`,
     * `COUNT(Alias.field)` or a plain SQL condition.
     *
     * @param string $sql The string to rewrite.
     * @return string
     * @throws \Cake\Database\Exception\DatabaseException When an ambiguous alias is referenced.
     */
    public function rewriteString(string $sql): string
    {
        if ($this->pattern === null || !str_contains($sql, '.')) {
            return $sql;
        }

        return (string)preg_replace_callback(
            $this->pattern,
            function (array $matches): string {
                $name = $matches[1];
                if (isset($this->ambiguous[$name])) {
                    throw new DatabaseException(sprintf(
                        'The alias `%s` is ambiguous, the association is joined several times as %s. ' .
                        'Use one of these aliases instead.',
                        $name,
                        implode(', ', array_map(fn(string $alias) => "`{$alias}`", $this->ambiguous[$name])),
                    ));
                }
                $this->used[$name] = $this->aliasMap[$name];

                // Keep the quotes, if any.
                return str_replace($name, $this->aliasMap[$name], $matches[0]);
            },
            $sql,
        );
    }

    /**
     * Rewrites the aliases referenced by all the identifiers found in an expression tree.
     *
     * @param \Cake\Database\ExpressionInterface $expression The expression to rewrite.
     * @return void
     */
    public function rewriteExpression(ExpressionInterface $expression): void
    {
        if ($this->pattern === null) {
            return;
        }

        $rewrite = function (mixed $expression, ?string $clause = null): void {
            // Query::traverse() passes its clauses (with the clause name) instead of
            // nested expressions, sub-queries are handled by rewriteSubquery().
            if ($clause !== null || !$expression instanceof ExpressionInterface) {
                return;
            }
            if ($expression instanceof SelectQuery) {
                $this->rewriteSubquery($expression);

                return;
            }
            $this->rewriteNode($expression);
        };

        $rewrite($expression);
        $expression->traverse($rewrite);
    }

    /**
     * Rewrites the aliases referenced in the clauses of a query: select, distinct,
     * where, group, having, order, window, epilog and the conditions of joins.
     *
     * Common table expressions are left untouched, as they cannot reference the
     * tables joined by the query.
     *
     * @param \Cake\Database\Query\SelectQuery<mixed> $query The query to rewrite.
     * @return void
     */
    public function rewriteQuery(SelectQuery $query): void
    {
        if ($this->pattern === null) {
            return;
        }

        foreach (['select', 'distinct', 'group'] as $part) {
            $contents = $query->clause($part);
            if (!is_array($contents) || !$contents) {
                continue;
            }
            $rewritten = $this->rewriteArray($contents);
            if ($rewritten !== $contents) {
                match ($part) {
                    'select' => $query->select($rewritten, true),
                    'distinct' => $query->distinct($rewritten, true),
                    'group' => $query->groupBy($rewritten, true),
                };
            }
        }

        foreach (['where', 'having', 'order'] as $part) {
            $contents = $query->clause($part);
            if ($contents instanceof ExpressionInterface) {
                $this->rewriteExpression($contents);
            }
        }

        foreach ($query->clause('join') as $join) {
            if (($join['conditions'] ?? null) instanceof ExpressionInterface) {
                $this->rewriteExpression($join['conditions']);
            }
        }

        foreach ($query->clause('window') as $window) {
            if ($window['window'] instanceof ExpressionInterface) {
                $this->rewriteExpression($window['window']);
            }
        }

        $epilog = $query->clause('epilog');
        if (is_string($epilog)) {
            $query->epilog($this->rewriteString($epilog));
        } elseif ($epilog instanceof ExpressionInterface) {
            $this->rewriteExpression($epilog);
        }
    }

    /**
     * Rewrites the aliases a sub-query references from the outer query.
     *
     * The aliases defined by the sub-query itself (its tables, joins and, for ORM
     * queries, the associations it contains) are left untouched.
     *
     * @param \Cake\Database\Query\SelectQuery<mixed> $query The sub-query.
     * @return void
     */
    protected function rewriteSubquery(SelectQuery $query): void
    {
        $own = [];
        foreach (['from', 'join'] as $part) {
            foreach (array_keys($query->clause($part)) as $alias) {
                if (is_string($alias)) {
                    $own[$alias] = true;
                }
            }
        }
        if ($query instanceof OrmSelectQuery) {
            $own[$query->getRepository()->getAlias()] = true;
            $loader = $query->getEagerLoader();
            $this->collectNames($loader->getContain(), $own);
            $this->collectNames($loader->getMatching(), $own);
        }

        $rewriter = new self(
            array_diff_key($this->aliasMap, $own),
            array_diff_key($this->ambiguous, $own),
        );
        $rewriter->rewriteQuery($query);
        $this->used += $rewriter->used();
    }

    /**
     * Collects the keys of a nested contain array, which include the association names.
     *
     * @param array $contain The contain array.
     * @param array<string, true> $names The names collected so far.
     * @return void
     */
    protected function collectNames(array $contain, array &$names): void
    {
        foreach ($contain as $name => $nested) {
            if (is_string($name)) {
                $names[$name] = true;
            }
            if (is_array($nested)) {
                $this->collectNames($nested, $names);
            }
        }
    }

    /**
     * Rewrites the string values and expressions of a query part, keeping its keys.
     *
     * @param array $part The query part.
     * @return array
     */
    protected function rewriteArray(array $part): array
    {
        foreach ($part as $key => $value) {
            if (is_string($value)) {
                $part[$key] = $this->rewriteString($value);
            } elseif ($value instanceof ExpressionInterface) {
                $this->rewriteExpression($value);
            }
        }

        return $part;
    }

    /**
     * Rewrites a single expression, without visiting its children.
     *
     * @param \Cake\Database\ExpressionInterface $expression The expression to rewrite.
     * @return void
     */
    protected function rewriteNode(ExpressionInterface $expression): void
    {
        if ($expression instanceof IdentifierExpression) {
            $expression->setIdentifier($this->rewriteString($expression->getIdentifier()));

            return;
        }

        if ($expression instanceof FieldInterface) {
            $field = $expression->getField();
            if (is_string($field)) {
                $expression->setField($this->rewriteString($field));
            } elseif (is_array($field)) {
                foreach ($field as $k => $f) {
                    if (is_string($f)) {
                        $field[$k] = $this->rewriteString($f);
                    }
                }
                $expression->setField($field);
            }

            return;
        }

        if ($expression instanceof QueryExpression) {
            // Plain SQL conditions, and order by fields stored as keys.
            $expression->iterateParts(function ($part, &$key) {
                if (is_string($key)) {
                    $key = $this->rewriteString($key);
                }

                return is_string($part) ? $this->rewriteString($part) : $part;
            });
        }
    }
}
