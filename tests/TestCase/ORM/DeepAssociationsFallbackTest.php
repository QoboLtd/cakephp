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
namespace Cake\Test\TestCase\ORM;

use Cake\Core\Configure;
use Cake\Database\Exception\DatabaseException;
use Cake\Database\Exception\QueryException;
use Cake\Datasource\Paging\NumericPaginator;
use Cake\ORM\EagerLoader;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use Cake\TestSuite\TestCase;

/**
 * Tests the fallback that keeps plain association names working when nested
 * associations are joined under path based aliases (`Database.deepAssociations`).
 *
 * The tables are wired so that `Profiles` is reachable through two paths:
 *
 * - Comments -> Users -> Profiles
 * - Comments -> Articles -> Authors -> Profiles
 */
class DeepAssociationsFallbackTest extends TestCase
{
    /**
     * @var array<string>
     */
    protected array $fixtures = [
        'core.Articles',
        'core.ArticlesTags',
        'core.Authors',
        'core.Comments',
        'core.Profiles',
        'core.Tags',
        'core.Users',
    ];

    protected Table $comments;

    /**
     * @var list<string>
     */
    protected array $notices = [];

    protected function setUp(): void
    {
        parent::setUp();
        Configure::write('Database.deepAssociations', true);
        Configure::delete('Database.deepAssociationsFallback');
        EagerLoader::resetFallbackNotices();

        $this->comments = $this->getTableLocator()->get('Comments');
        $this->comments->belongsTo('Articles');
        $this->comments->belongsTo('Users');

        $articles = $this->comments->Articles->getTarget();
        $articles->belongsTo('Authors');
        $articles->belongsToMany('Tags');

        $authors = $articles->Authors->getTarget();
        $authors->hasOne('Profiles', ['foreignKey' => 'user_id']);

        $this->comments->Users->getTarget()->hasOne('Profiles', ['foreignKey' => 'user_id']);
    }

    protected function tearDown(): void
    {
        EagerLoader::resetFallbackNotices();
        parent::tearDown();
    }

    /**
     * Runs the callback collecting the notices triggered.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    protected function collectNotices(callable $callback): mixed
    {
        $this->notices = [];
        set_error_handler(function (int $level, string $message): bool {
            $this->notices[] = $message;

            return true;
        }, E_USER_NOTICE);
        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Strips identifier quoting so the SQL can be asserted regardless of the driver.
     */
    protected function sql(SelectQuery $query): string
    {
        return preg_replace('/[`"\[\]]/', '', $query->sql());
    }

    public function testFallbackSettings(): void
    {
        $loader = new EagerLoader();
        $this->assertTrue($loader->isDeepAssociationsFallbackEnabled(), 'Enabled by default');

        Configure::write('Database.deepAssociationsFallback', false);
        $this->assertFalse((new EagerLoader())->isDeepAssociationsFallbackEnabled());

        $this->assertSame($loader, $loader->setDeepAssociationsFallback(false));
        $this->assertFalse($loader->isDeepAssociationsFallbackEnabled());

        $loader->setDeepAssociationsFallback(true);
        $loader->setDeepAssociations(false);
        $this->assertFalse($loader->isDeepAssociationsFallbackEnabled(), 'Requires deep associations');
    }

    public function testConditionsUsingPlainName(): void
    {
        $query = $this->comments->find()
            ->contain('Articles.Authors')
            ->where(['Authors.name' => 'larry'])
            ->orderBy(['Comments.id' => 'ASC']);

        $ids = $this->collectNotices(fn() => $query->all()->extract('id')->toList());

        $this->assertSame([5, 6], $ids);
        $this->assertStringContainsString('WHERE Articles_Authors.name = ', $this->sql($query));
        $this->assertCount(1, $this->notices);
        $this->assertStringContainsString(
            'The association `Authors` is joined as `Articles_Authors`',
            $this->notices[0],
        );
    }

    public function testFieldsAndOrderUsingPlainName(): void
    {
        $query = $this->comments->find()
            ->select(['Comments.id', 'author' => 'Authors.name', 'total' => 'LENGTH(Authors.name)'])
            ->contain('Articles.Authors')
            ->where(['Comments.id IN' => [1, 5]])
            ->orderBy(['Authors.name' => 'ASC']);

        $rows = $this->collectNotices(fn() => $query->enableHydration(false)->all()->toList());

        $this->assertSame(['larry', 'mariano'], array_column($rows, 'author'));
        $sql = $this->sql($query);
        $this->assertStringContainsString('Articles_Authors.name AS author', $sql);
        $this->assertStringContainsString('LENGTH(Articles_Authors.name) AS total', $sql);
        $this->assertStringContainsString('ORDER BY Articles_Authors.name ASC', $sql);
        $this->assertCount(1, $this->notices);
    }

    public function testJunctionTableUsingPlainName(): void
    {
        $query = $this->comments->find()
            ->matching('Articles.Tags')
            ->where(['ArticlesTags.tag_id' => 3])
            ->orderBy(['Comments.id' => 'ASC']);

        $ids = $this->collectNotices(fn() => $query->all()->extract('id')->toList());

        $this->assertSame([5, 6], $ids);
        $this->assertStringContainsString('WHERE Articles_ArticlesTags.tag_id = ', $this->sql($query));
        $this->assertStringContainsString('`ArticlesTags` is joined as `Articles_ArticlesTags`', implode("\n", $this->notices));
    }

    public function testExistingAliasIsNotRewritten(): void
    {
        $query = $this->comments->find()
            ->contain('Articles.Authors')
            ->where(['Articles.id' => 2]);

        $this->collectNotices(fn() => $query->all()->toList());

        $this->assertStringContainsString('WHERE Articles.id = ', $this->sql($query));
        $this->assertSame([], $this->notices);
    }

    public function testAmbiguousPlainNameThrows(): void
    {
        $query = $this->comments->find()
            ->contain(['Users.Profiles', 'Articles.Authors.Profiles'])
            ->where(['Profiles.first_name' => 'mariano']);

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage(
            'The alias `Profiles` is ambiguous, the association is joined several times as ' .
            '`Users_Profiles`, `Articles_Authors_Profiles`.',
        );
        $query->sql();
    }

    public function testFallbackDisabled(): void
    {
        Configure::write('Database.deepAssociationsFallback', false);
        $query = $this->comments->find()
            ->contain('Articles.Authors')
            ->where(['Authors.name' => 'larry']);

        $this->assertStringContainsString('WHERE Authors.name = ', $this->sql($query));

        $this->expectException(QueryException::class);
        $query->all();
    }

    public function testMatchingDataUsingPlainName(): void
    {
        $query = $this->comments->find()
            ->matching('Articles.Authors')
            ->where(['Comments.id IN' => [1, 5]])
            ->orderBy(['Comments.id' => 'ASC']);

        $comments = $this->collectNotices(fn() => $query->all()->toList());

        $this->assertCount(2, $comments);
        $matching = $comments[0]->_matchingData;
        $this->assertIsArray($matching);
        $this->assertSame(['Articles', 'Articles_Authors', 'Authors'], array_keys($matching));
        $this->assertSame($matching['Articles_Authors'], $matching['Authors']);
        $this->assertSame('mariano', $matching['Authors']->name);
        $this->assertSame('larry', $comments[1]->_matchingData['Authors']->name);

        $this->assertCount(1, $this->notices, 'One notice for all the rows');
        $this->assertStringContainsString(
            'The `_matchingData` entries `Articles_Authors` as `Authors` are also available',
            $this->notices[0],
        );
    }

    public function testMatchingDataAmbiguousPlainNameIsNotAdded(): void
    {
        $comment = $this->collectNotices(fn() => $this->comments->find()
            ->matching('Users.Profiles')
            ->matching('Articles.Authors.Profiles')
            ->where(['Comments.id' => 1])
            ->firstOrFail());

        $this->assertArrayNotHasKey('Profiles', $comment->_matchingData);
        $this->assertArrayHasKey('Authors', $comment->_matchingData);
        $this->assertArrayHasKey('Users_Profiles', $comment->_matchingData);
        $this->assertArrayHasKey('Articles_Authors_Profiles', $comment->_matchingData);
    }

    public function testMatchingDataFallbackDisabled(): void
    {
        Configure::write('Database.deepAssociationsFallback', false);
        $comment = $this->collectNotices(fn() => $this->comments->find()
            ->matching('Articles.Authors')
            ->where(['Comments.id' => 1])
            ->firstOrFail());

        $this->assertSame(['Articles', 'Articles_Authors'], array_keys($comment->_matchingData));
        $this->assertSame([], $this->notices);
    }

    public function testPaginatorSortUsingPlainName(): void
    {
        $paginator = new NumericPaginator();
        $query = $this->comments->find()
            ->contain('Articles.Authors')
            ->where(['Comments.id IN' => [1, 5]]);

        $result = $this->collectNotices(fn() => $paginator->paginate($query, [
            'sort' => 'Authors.name',
            'direction' => 'desc',
        ], [
            'sortableFields' => ['Authors.name'],
        ]));

        $this->assertSame([1, 5], $result->items()->extract('id')->toList());
        $this->assertSame('Authors.name', $result->pagingParam('sort'));
        $this->assertCount(1, $this->notices);
    }

    public function testQuotedIdentifiersUsingPlainName(): void
    {
        $query = $this->comments->find()
            ->contain('Articles.Authors')
            ->where(['"Authors"."name" = :name'])
            ->bind(':name', 'larry')
            ->orderBy(['Comments.id' => 'ASC']);

        $this->collectNotices(fn() => $query->sql());

        $this->assertStringContainsString('"Articles_Authors"."name" = :name', $query->sql());
        $this->assertCount(1, $this->notices);
    }

    public function testCorrelatedSubqueryUsingPlainName(): void
    {
        $profiles = $this->getTableLocator()->get('Profiles');
        $subquery = $profiles->find()
            ->select(['Profiles.id'])
            ->where(function ($exp) {
                return $exp->equalFields('Profiles.user_id', 'Authors.id');
            });

        $query = $this->comments->find()
            ->contain('Articles.Authors')
            ->where(fn($exp) => $exp->exists($subquery))
            ->orderBy(['Comments.id' => 'ASC']);

        $ids = $this->collectNotices(fn() => $query->all()->extract('id')->toList());

        // Authors 1 (mariano) and 3 (larry) have profiles, so all the comments match.
        $this->assertSame([1, 2, 3, 4, 5, 6], $ids);
        $this->assertStringContainsString('Profiles.user_id = Articles_Authors.id', $this->sql($query));
        $this->assertCount(1, $this->notices);
    }

    public function testSubqueryDefiningThePlainNameIsNotRewritten(): void
    {
        $authors = $this->getTableLocator()->get('Authors');
        $subquery = $authors->find()
            ->select(['Authors.id'])
            ->where(['Authors.name' => 'larry']);

        $query = $this->comments->find()
            ->contain('Articles.Authors')
            ->where(['Articles_Authors.id IN' => $subquery])
            ->orderBy(['Comments.id' => 'ASC']);

        $ids = $this->collectNotices(fn() => $query->all()->extract('id')->toList());

        $this->assertSame([5, 6], $ids);
        $this->assertStringContainsString('WHERE Authors.name = ', $this->sql($subquery));
        $this->assertSame([], $this->notices);
    }

    public function testWindowAndEpilogUsingPlainName(): void
    {
        $query = $this->comments->find()
            ->contain('Articles.Authors')
            ->window('per_author', fn($window) => $window->partition('Authors.id'))
            ->epilog('/* Authors.name */');

        $this->collectNotices(fn() => $query->sql());

        $sql = $this->sql($query);
        $this->assertStringContainsString('per_author AS (PARTITION BY Articles_Authors.id)', $sql);
        $this->assertStringContainsString('/* Articles_Authors.name */', $sql);
        $this->assertCount(1, $this->notices);
    }

    public function testNoticesAreTriggeredOncePerProcess(): void
    {
        $find = fn() => $this->comments->find()
            ->contain('Articles.Authors')
            ->where(['Authors.name' => 'larry'])
            ->all();

        $this->collectNotices($find);
        $this->assertCount(1, $this->notices);

        $this->collectNotices($find);
        $this->assertSame([], $this->notices, 'The same notice is not triggered again');

        EagerLoader::resetFallbackNotices();
        $this->collectNotices($find);
        $this->assertCount(1, $this->notices);
    }

    public function testMatchingDataJunctionUsingPlainName(): void
    {
        $comment = $this->collectNotices(fn() => $this->comments->find()
            ->matching('Articles.Tags')
            ->where(['Comments.id' => 1])
            ->orderBy(['Tags.id' => 'ASC'])
            ->firstOrFail());

        $matching = $comment->_matchingData;
        $this->assertArrayHasKey('Articles_ArticlesTags', $matching);
        $this->assertSame($matching['Articles_ArticlesTags'], $matching['ArticlesTags']);
        $this->assertSame($matching['Articles_Tags'], $matching['Tags']);
        $this->assertSame(1, $matching['ArticlesTags']->tag_id);
    }
}
