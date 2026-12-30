<?php

namespace Emergence\CMS;

use DB;
use Emergence\People\User;
use QueryException;

class BlogPost extends AbstractContent
{
    // ActiveRecord configuration
    public static $defaultClass = self::class;
    public static $singularNoun = 'blog post';
    public static $pluralNoun = 'blog posts';
    public static $collectionRoute = '/blog';

    /** @var array<int, true>|null */
    protected static $_disabledAuthorIds;

    /**
     * Posts by someone Disabled are hidden, as if each had the Status Hidden.
     * Those without an author, or whose author has no record anymore, are not.
     */
    protected function isHiddenWithAuthor(): bool
    {
        return isset(self::getDisabledAuthorIds()[(int)$this->getValue('AuthorID')]);
    }

    public static function addAuthorConditions(array $conditions): array
    {
        if (self::getDisabledAuthorIds() !== []) {
            $conditions[] = sprintf('AuthorID IS NULL OR AuthorID NOT IN (%s)', self::getDisabledAuthorsQuery());
        }

        return $conditions;
    }

    /**
     * Like addAuthorConditions, for a list of tag items
     */
    public static function addTagItemConditions(array $conditions): array
    {
        // things other than posts can be tagged before there is a table of posts
        if (self::getDisabledAuthorIds() !== [] && DB::oneValue('SELECT 1 FROM `%s` LIMIT 1', self::$tableName) !== false) {
            $conditions[] = sprintf(
                '(ContextClass = %s AND ContextID IN (SELECT ID FROM `%s` WHERE Class IN %s AND AuthorID IN (%s))) IS NOT TRUE',
                static::quoteValue(self::getStaticRootClass()),
                self::$tableName,
                static::quoteValue(self::getPostClasses()),
                self::getDisabledAuthorsQuery()
            );
        }

        return $conditions;
    }

    /**
     * This class and any of a site's that extend it
     *
     * @return class-string[]
     */
    public static function getPostClasses(): array
    {
        return array_values(array_unique([
            self::class,
            ...array_filter(self::getStaticSubClasses(), fn ($class) => is_subclass_of($class, self::class))
        ]));
    }

    protected static function getDisabledAuthorsQuery(): string
    {
        return sprintf('SELECT ID FROM `%s` WHERE AccountLevel = "Disabled"', User::$tableName);
    }

    /**
     * IDs of everyone Disabled, as keys: read once per request, so that a list
     * of posts takes one query rather than one per author. Empty where the
     * table of people, or its AccountLevel column, does not exist yet.
     *
     * @return array<int, true>
     */
    public static function getDisabledAuthorIds(): array
    {
        if (self::$_disabledAuthorIds === null) {
            try {
                $ids = DB::allValues('ID', self::getDisabledAuthorsQuery());
            } catch (QueryException $e) {
                // 1054: unknown column
                if ($e->getCode() !== 1054) {
                    throw $e;
                }

                $ids = [];
            }

            self::$_disabledAuthorIds = array_fill_keys(array_map(intval(...), $ids), true);
        }

        return self::$_disabledAuthorIds;
    }

    public static function getRecentlyPublished($limit = 5)
    {
        $conditions = [
            'Class' => \Emergence\CMS\BlogPost::class,
            'Status' => 'Published',
            'Published IS NULL OR Published <= CURRENT_TIMESTAMP'
        ];

        if (empty($GLOBALS['Session']) || !$GLOBALS['Session']->Person) {
            $conditions['Visibility'] = 'Public';
        }

        $conditions = static::addAuthorConditions($conditions);

        return static::getAllByWhere($conditions, [
            'order' => ['Published' => 'DESC']
            ,'limit' => $limit
        ]);
    }
}
