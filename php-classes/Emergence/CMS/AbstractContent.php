<?php

namespace Emergence\CMS;

use ActiveRecord;
use Emergence\People\IPerson;
use Emergence\People\Person;
use HandleBehavior;
use JSON;

/**
 * Declared ActiveRecord fields served by __get (see static::$fields plus
 * ActiveRecord's universal fields and VersionedRecord's RevisionID);
 * timestamp fields hold a unix timestamp or a SQL datetime string.
 *
 * @property int|null $ID
 * @property string|null $Status
 * @property string|int|null $Published
 * @property string|int|null $Created
 * @property string|int|null $Modified
 * @property int|null $RevisionID
 */
abstract class AbstractContent extends \VersionedRecord
{
    // ActiveRecord configuration
    public static $tableName = 'content';
    public static $useCache = true;
    public static $singularNoun = 'content';
    public static $pluralNoun = 'contents';

    // required for shared-table subclassing support
    public static $rootClass = self::class;
    public static $defaultClass = self::class;
    public static $subClasses = [\Emergence\CMS\Page::class, \Emergence\CMS\BlogPost::class];

    public static $searchConditions = [
        'Title' => [
            'qualifiers' => ['any', 'title']
            ,'points' => 2
            ,'sql' => 'Title Like "%%%s%%"'
        ]
        ,'Handle' => [
            'qualifiers' => ['any', 'handle']
            ,'points' => 2
            ,'sql' => 'Handle Like "%%%s%%"'
        ]
    ];

    public static $fields = [
        'ContextClass' => [
            'type' => 'string'
            ,'notnull' => false
        ]
        ,'ContextID' => [
            'type' => 'uint'
            ,'notnull' => false
        ]
        ,'Title'
        ,'Handle' => [
            'unique' => true
        ]
        ,'AuthorID' => [
            'type'  =>  'integer'
            ,'unsigned' => true
        ]
        ,'Status' => [
            'type' => 'enum'
            ,'values' => ['Draft','Published','Hidden','Deleted']
            ,'default' => 'Published'
        ]
        ,'Published' => [
            'type'  =>  'timestamp'
            ,'notnull' => false
            ,'index' => true
        ]
        ,'Visibility' => [
            'type' => 'enum'
            ,'values' => ['Public','Private']
            ,'default' => 'Public'
        ]
        ,'Summary' => [
            'type' => 'clob'
            ,'notnull' => false
        ]
    ];


    public static $relationships = [
        'Context' => [
            'type' => 'context-parent'
        ]
        ,'Author' =>  [
            'type' =>  'one-one'
            ,'class' => Person::class
        ]
        ,'Items' => [
            'type' => 'one-many'
            ,'class' => \Emergence\CMS\Item\AbstractItem::class
            ,'foreign' => 'ContentID'
            ,'conditions' => 'Status != "Deleted"'
            ,'order' => ['Order','ID']
        ]
        ,'Tags' => [
            'type' => 'many-many'
            ,'class' => 'Tag'
            ,'linkClass' => 'TagItem'
            ,'linkLocal' => 'ContextID'
            ,'conditions' => ['Link.ContextClass = "Emergence\\\\CMS\\\\AbstractContent"']
        ]
        ,'Comments' => [
            'type' => 'context-children'
            ,'class' => \Emergence\Comments\Comment::class
            ,'order' => ['ID' => 'DESC']
        ]
    ];

    public static $dynamicFields = [
        'tags' => 'Tags'
        ,'items' => 'Items'
        ,'Author'
        ,'Context'
    ];


    public function userCanReadRecord(IPerson $User = null)
    {
        $User = $User ?: $this->getUserFromEnvironment();

        // author and staff can always read
        if ($User && ($User->ID == $this->AuthorID || $User->hasAccountLevel('Staff'))) {
            return true;
        }

        // only above exempted users can view non-published content
        if ($this->Status != 'Published') {
            return false;
        }

        // ... or content that is hidden along with its author; a script that
        // runs as nobody still can, to work on all content
        if (($User || PHP_SAPI !== 'cli') && $this->isHiddenWithAuthor()) {
            return false;
        }

        // only logged-in users can view non-public content
        if ($this->Visibility != 'Public' && (!$User || !$User->hasAccountLevel('User'))) {
            return false;
        }

        return true;
    }

    /**
     * Whether this is hidden because of who wrote it, whatever its Status
     */
    protected function isHiddenWithAuthor(): bool
    {
        return false;
    }

    /**
     * Add to a list's conditions the one that leaves out content hidden along
     * with its author. Returns them untouched when there is nothing to hide.
     *
     * The condition goes in without a key, so it stands beside any AuthorID
     * condition the list already has.
     */
    public static function addAuthorConditions(array $conditions): array
    {
        // a list across all classes of content
        if (static::class === self::class) {
            foreach (BlogPost::addAuthorConditions([]) as $condition) {
                $conditions[] = sprintf('Class NOT IN %s OR %s', static::quoteValue(BlogPost::getPostClasses()), $condition);
            }
        }

        return $conditions;
    }

    public static function getAllRecordsByWhere($conditions = [], $options = [])
    {
        // each record gets checked against these once the list is read: a query
        // for them at that point would change what DB::foundRows() returns
        if (($options['calcFoundRows'] ?? false) !== false) {
            BlogPost::getDisabledAuthorIds();
        }

        return parent::getAllRecordsByWhere($conditions, $options);
    }

    public static function getAllPublishedByContextObject(ActiveRecord $Context, $options = [])
    {
        $options = array_merge([
            'conditions' => [],
            'order' => ['Published' => 'DESC']
        ], $options);

        if (empty($GLOBALS['Session']) || !$GLOBALS['Session']->Person) {
            $options['conditions']['Visibility'] = 'Public';
        }

        $options['conditions']['Status'] = 'Published';
        $options['conditions'][] = 'Published IS NULL OR Published <= CURRENT_TIMESTAMP';

        if (static::class != self::class) {
            $options['conditions']['Class'] = static::class;
        }

        $options['conditions'] = static::addAuthorConditions($options['conditions']);

        return static::getAllByContextObject($Context, $options);
    }

    public static function getAllPublishedByAuthor(IPerson $Author, $options = [])
    {
        $options = array_merge([
            'conditions' => [],
            'order' => ['Published' => 'DESC']
        ], $options);

        if (empty($GLOBALS['Session']) || !$GLOBALS['Session']->Person) {
            $options['conditions']['Visibility'] = 'Public';
        }

        $options['conditions']['AuthorID'] = $Author->ID;
        $options['conditions']['Status'] = 'Published';
        $options['conditions'][] = 'Published IS NULL OR Published <= CURRENT_TIMESTAMP';

        if (static::class != self::class) {
            $options['conditions']['Class'] = static::class;
        }

        $options['conditions'] = static::addAuthorConditions($options['conditions']);

        return static::getAllByWhere($options['conditions'], $options);
    }

    public function validate($deep = true)
    {
        // call parent
        parent::validate();

        $this->_validator->validate([
            'field' => 'Title'
            ,'errorMessage' => 'A title is required'
        ]);

        // implement handles
        HandleBehavior::onValidate($this, $this->_validator);

        // save results
        return $this->finishValidation();
    }

    public function save($deep = true)
    {
        // set author
        if (!$this->AuthorID && $_SESSION !== [] && !empty($_SESSION['User'])) {
            $this->Author = $_SESSION['User'];
        }

        // set published (unless already set — same falsy set the previous
        // `!$this->Published` check treated as unset)
        if (in_array($this->Published, [null, '', 0, '0'], true) && $this->Status == 'Published') {
            $this->Published = time();
        }

        // implement handles
        HandleBehavior::onSave($this);

        // call parent
        parent::save($deep);
    }

    /**
     * Load what a list of posts renders (author, context, body items, tags
     * and comments) for the whole list in a handful of queries rather than
     * several per post. See ActiveRecord::prefetchRelated().
     *
     * @param AbstractContent[] $contents
     */
    public static function prefetchForDisplay(array $contents)
    {
        static::prefetchRelated($contents, 'Author', 'Context', 'Items', 'Tags', 'Comments');

        // each post's context renders as a link with its title; a context
        // class whose titles need related records (e.g. a course section's
        // course, teachers and schedule) can load those for the whole list
        // by offering prefetchTitles()
        $contextsByClass = [];
        foreach ($contents as $Content) {
            if ($Content instanceof self && is_string($Content->getValue('ContextClass')) && ($Context = $Content->getValue('Context')) instanceof ActiveRecord) {
                $contextsByClass[$Context::class][] = $Context;
            }
        }

        foreach ($contextsByClass as $contextClass => $contexts) {
            if (method_exists($contextClass, 'prefetchTitles')) {
                $contextClass::prefetchTitles($contexts);
            }
        }
    }

    public function renderBody()
    {
        return implode('', array_map(fn ($Item) => $Item->renderBody(), $this->Items));
    }
}
