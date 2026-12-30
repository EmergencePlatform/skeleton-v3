<?php

namespace Emergence\CMS;

use DB;
use Emergence\People\User;

class BlogPost extends AbstractContent
{
    // ActiveRecord configuration
    public static $defaultClass = self::class;
    public static $singularNoun = 'blog post';
    public static $pluralNoun = 'blog posts';
    public static $collectionRoute = '/blog';

    /**
     * Hide posts whose author's AccountLevel is Disabled, as if each had the
     * Status Hidden: they are left out of lists, search, tags and the
     * sitemap, and only Staff can open one. Posts without an author, or whose
     * author has no record anymore, stay visible.
     *
     * Off by default; a site turns it on in
     * php-config/Emergence/CMS/BlogPost.config.d/*.php
     *
     * @var bool
     */
    public static $hideDisabledAuthors = false;

    /** @var array<int, true>|null */
    protected static $_disabledAuthorIds;

    protected function isHiddenWithAuthor(): bool
    {
        if (!self::$hideDisabledAuthors) {
            return false;
        }

        $authorId = (int)$this->getValue('AuthorID');

        return $authorId !== 0 && isset(self::getDisabledAuthorIds()[$authorId]);
    }

    public static function addAuthorConditions(array $conditions): array
    {
        if (self::$hideDisabledAuthors) {
            // load these ahead of the list, whose records are each checked
            // against them as they get instantiated: a query between a list's
            // and DB::foundRows() would change what the latter returns
            self::getDisabledAuthorIds();

            $conditions[] = sprintf('AuthorID IS NULL OR AuthorID NOT IN (%s)', self::getDisabledAuthorsQuery());
        }

        return $conditions;
    }

    /**
     * SQL condition on the tag_items table for items that aren't posts hidden
     * along with their author, regardless of $hideDisabledAuthors
     */
    public static function getTagItemCondition(): string
    {
        return sprintf(
            'ContextClass IS NULL OR ContextClass != %s OR ContextID IS NULL OR ContextID NOT IN (SELECT ID FROM `%s` WHERE Class IN %s AND AuthorID IN (%s))',
            static::quoteValue(self::getStaticRootClass()),
            self::$tableName,
            static::quoteValue(self::getPostClasses()),
            self::getDisabledAuthorsQuery()
        );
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
     * of posts takes one query rather than one per author
     *
     * @return array<int, true>
     */
    protected static function getDisabledAuthorIds(): array
    {
        if (self::$_disabledAuthorIds === null) {
            self::$_disabledAuthorIds = array_fill_keys(array_map(intval(...), DB::allValues('ID', self::getDisabledAuthorsQuery())), true);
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
