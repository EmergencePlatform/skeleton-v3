<?php

use Emergence\CMS\AbstractContent;
use Emergence\CMS\BlogPost;
use Emergence\People\Person;

class Tag extends ActiveRecord
{
    // support subclassing
    public static $rootClass = self::class;
    public static $defaultClass = self::class;
    public static $subClasses = [self::class];

    // configure ActiveRecord
    public static $tableName = 'tags';
    public static $singularNoun = 'tag';
    public static $pluralNoun = 'tags';
    public static $collectionRoute = '/tags';
    public static $useCache = true;

    public static $fields = [
        'Title' => [
            'includeInSummary' => true
        ]
        ,'Handle' => [
            'unique' => true,
            'includeInSummary' => true
        ]
        ,'Description' => [
            'notnull' => false
        ]
    ];

    public static $relationships = [
        'Creator' => [
            'type' => 'one-one'
            ,'local' => 'CreatorID'
            ,'class' => Person::class
        ]
        ,'Items' => [
            'type' => 'one-many'
            ,'class' => 'TagItem'
        ]
    ];

    public static $searchConditions = [
        'Prefix' => [
            'qualifiers' => ['prefix']
            ,'points' => 2
            ,'sql' => 'Handle LIKE "%1$s.%%"'
        ],
        'Title' => [
            'qualifiers' => ['any', 'title'],
            'points' => 1,
            'sql' => 'Title LIKE "%%%1$s%%"'
        ],
        'Handle' => [
            'qualifiers' => ['any', 'handle'],
            'points' => 1,
            'sql' => 'Handle LIKE "%%%1$s%%"'
        ]
    ];

    // public methods
    public static function assignTags($contextClass, $contextID, $tags, $autoCreate = true)
    {
        $assignedTags = [];

        foreach ($tags as $tagTitle) {
            if (!$tagTitle) {
                continue;
            }

            if ($Tag = static::getFromHandle($tagTitle, $autoCreate)) {
                $Tag->assignItem($contextClass, $contextID);
                $assignedTags[] = $Tag;
            }
        }

        return $assignedTags;
    }


    public static function splitTags($tags)
    {
        return $tags = preg_split('/\s*[,]+\s*/', trim($tags));
    }

    public static function setTags(ActiveRecord $Context, $tags, $autoCreate = true, $prefix = null)
    {
        $assignedTags = [];

        if (is_string($tags)) {
            $tags = static::splitTags($tags);
        } elseif (is_array($tags)) {
            $newTags = [];

            foreach ($tags as $string) {
                $splitString = static::splitTags($string);

                foreach ($splitString as $newTagTitle) {
                    $newTags[] = $newTagTitle;
                }
            }

            $tags = $newTags;
        }

        foreach ($tags as $tag) {
            if ($tag && (is_string($tag) || is_int($tag))) {
                $tag = static::getFromHandle($tag, $autoCreate, $prefix);
            }

            if (!$tag) {
                continue;
            }

            $tag->assignItem($Context);
            $assignedTags[$tag->ID] = $tag;
        }

        if ($prefix) {
            try {
                $prefixTags = DB::allValues('ID', 'SELECT ID FROM `%s` WHERE Handle LIKE "%s.%%"', [
                    \Tag::$tableName,
                    DB::escape($prefix)
                ]);
            } catch (TableNotFoundException) {
                $prefixTags = [];
            }
        }

        // delete tags
        if (!$prefix || count($prefixTags)) { // if there are no existing tags with this prefix there are no items to delete
            try {
                DB::query(
                    'DELETE FROM `%s` WHERE ContextClass = "%s" AND ContextID = %u AND TagID NOT IN (%s) %s',
                    [
                        TagItem::$tableName
                        ,DB::escape($Context->getRootClass())
                        ,$Context->ID
                        ,count($assignedTags) ? implode(',', array_keys($assignedTags)) : '0'
                        ,empty($prefixTags) ? ('') : ' AND TagID IN ('.implode(',', $prefixTags).')'
                    ]
                );
            } catch (TableNotFoundException) {
            }
        }

        return $assignedTags;
    }

    public static function getFromHandle($handle, $autoCreate = true, $prefix = null)
    {
        $Tag = false;

        if (is_numeric($handle)) {
            $Tag = static::getByID($handle);
        }

        if (!$Tag) {
            $Tag = static::getByHandle($handle);
        }

        if (!$Tag) {
            $Tag = static::getByTitle($handle, $prefix);
        }

        if (!$Tag && $autoCreate) {
            return static::create([
                'Title' => $handle,
                'Handle' => HandleBehavior::getUniqueHandle(self::class, $prefix ? "$prefix.$handle" : $handle)
            ], true);
        }

        return $Tag;
    }

    public static function getAllByPrefix($prefix)
    {
        return static::getAllByWhere('Handle LIKE "'.DB::escape($prefix).'.%"');
    }

    public static function getAllPrefixes()
    {
        return DB::allValues('Handle', 'SELECT DISTINCT(SUBSTRING_INDEX(tags.Handle, ".", 1 )) AS Handle FROM `%s` tags WHERE Handle LIKE "%%.%%"', [
            static::$tableName
        ]);
    }

    public static function getByTitle($title, $prefix = null)
    {
        if ($prefix) {
            return static::getByWhere([
                'Title' => $title,
                'Handle LIKE "'.DB::escape($prefix).'.%%"'
            ]);
        }
        return static::getByField('Title', $title, true);
    }

    public function getValue($name)
    {
        switch ($name) {
            case 'Prefix':
                return preg_replace('/\..*$/', '', $this->Title);
            case 'UnprefixedTitle':
                return preg_replace('/^[^.]+\.\s*/', '', $this->Title);
            case 'HandlePrefix':
                return preg_replace('/\..*$/', '', $this->Handle);
            case 'UnprefixedHandle':
                return preg_replace('/^[^.]+\.\s*/', '', $this->Handle);
            default:
                return parent::getValue($name);
        }
    }

    public function validate($deep = true)
    {
        // call parent
        parent::validate();

        $this->_validator->validate([
            'field' => 'Title'
        ]);

        // check title uniqueness
        if ($this->isDirty && !$this->_validator->hasErrors('Title') && $this->Title) {
            $ExistingTag = Tag::getByTitle($this->Title);

            if ($ExistingTag && ($ExistingTag->ID != $this->ID)) {
                $this->_validator->addError('Title', 'A tag by this title already exists');
            }

            // Existing handle
            $ExistingHandle = Tag::getByHandle($this->Handle);

            if ($ExistingHandle && ($ExistingHandle->ID != $this->ID)) {
                $this->_validator->addError('Handle', 'A tag by this handle already exists');
            }
        }

        // save results
        return $this->finishValidation();
    }

    public function save($deep = true)
    {
        HandleBehavior::onSave($this, $this->Title);

        return parent::save(true);
    }

    public function destroy()
    {
        // delete all TagItems
        DB::nonQuery('DELETE FROM `%s` WHERE TagID = %u', [TagItem::$tableName, $this->ID]);

        return parent::destroy();
    }

    public function assignItem($contextClass, $contextID = false)
    {
        if (is_object($contextClass) && is_a($contextClass, 'ActiveRecord')) {
            $contextID = $contextClass->ID;
            $contextClass = $contextClass->getRootClass();
        }

        $tagData = [
            'TagID' => $this->ID
            ,'ContextClass' => $contextClass
            ,'ContextID' => $contextID
        ];

        try {
            return TagItem::create($tagData, true);
        } catch (DuplicateKeyException) {
            return TagItem::getByWhere($tagData);
        }
    }


    public static function getAll($options = [])
    {
        $options = array_merge([
            'order' => ['Title' => 'ASC']
        ], $options);

        return parent::getAll($options);
    }


    public function getRandomItem($options)
    {
        return array_shift(static::getRandomItems(array_merge(['limit' => 1], $options)));
    }

    public function getRandomItems($options = [])
    {
        // apply defaults
        $options = array_merge([
            'contextClass' => false
            ,'conditions' => false
            ,'limit' => false
        ], $options);

        $where[] = sprintf('`%s` = %u', TagItem::getColumnName('TagID'), $this->ID);

        if ($options['contextClass']) {
            $where[] = sprintf('`%s` = "%s"', TagItem::getColumnName('ContextClass'), $options['contextClass']);
        }

        $where = BlogPost::addTagItemConditions($where);

        return TagItem::instantiateRecords(DB::allRecords(
            'SELECT * FROM `%s` WHERE (%s) ORDER BY rand() %s',
            [
                TagItem::$tableName
                , implode(') AND (', $where)
                , $options['limit'] ? sprintf('LIMIT %u', $options['limit']) : ''
            ]
        ));
    }


    public function getItems($options = [])
    {
    }

    public function getItemsByClass($class, $options = [])
    {
        // apply defaults
        $options = array_merge([
            'conditions' => false
            ,'order' => false
            ,'limit' => is_numeric($options) ? $options : false
            ,'offset' => 0
            ,'overlayTag' => false
            ,'calcFoundRows' => false
        ], $options);

        // build TagItem query
        $tagWhere = [];
        $tagWhere[] = sprintf('`%s` = %u', TagItem::getColumnName('TagID'), $this->ID);
        $tagWhere[] = sprintf('`%s` = "%s"', TagItem::getColumnName('ContextClass'), DB::escape($class::getStaticRootClass()));

        $tagQuery = sprintf(
            'SELECT ContextID FROM `%s` TagItem WHERE (%s)',
            TagItem::$tableName,
            count($tagWhere) ? implode(') AND (', $tagWhere) : '1',
            ($options['limit'] ? sprintf('LIMIT %u', $options['limit']) : '')
        );

        if (!empty($options['overlayTag'])) {
            if (!is_object($OverlayTag = $options['overlayTag']) && !$OverlayTag = Tag::getByHandle($options['overlayTag'])) {
                throw new Exception('Overlay tag not found');
            }

            $tagQuery .= sprintf(
                ' AND (TagItem.`%s`,TagItem.`%s`) IN (SELECT OverlayTagItem.`%s`, OverlayTagItem.`%s` FROM `%s` OverlayTagItem WHERE OverlayTagItem.`%s` = %u)',
                TagItem::getColumnName('ContextClass'),
                TagItem::getColumnName('ContextID'),
                TagItem::getColumnName('ContextClass'),
                TagItem::getColumnName('ContextID'),
                TagItem::$tableName,
                TagItem::getColumnName('TagID'),
                $OverlayTag->ID
            );
        }

        // built class table query
        if ($options['conditions']) {
            if (!is_array($options['conditions'])) {
                $options['conditions'] = [$options['conditions']];
            }

            $classWhere = $class::_mapConditions($options['conditions']);
        } else {
            $classWhere = [];
        }

        if (is_a($class, AbstractContent::class, true)) {
            $classWhere = $class::addAuthorConditions($classWhere);
        }

        // return objects
        $classQuery = sprintf(
            'SELECT %s'
            .' Content.*'
            .' FROM (%s) TagItem'
            .' JOIN `%s` Content ON (Content.ID = TagItem.ContextID)'
            .' WHERE (%s)',
            $options['calcFoundRows'] ? 'SQL_CALC_FOUND_ROWS' : '',
            $tagQuery                                                 // tag_items query
            ,
            $class::$tableName                                        // item's table name
            ,
            count($classWhere) > 0 ? implode(') AND (', $classWhere) : '1'   // optional where clause
        );


        if ($options['order']) {
            $classQuery .= ' ORDER BY '.implode(',', $class::_mapFieldOrder($options['order']));
        }

        if ($options['limit']) {
            $classQuery .= sprintf(' LIMIT %u,%u', $options['offset'], $options['limit']);
        }

        return $class::instantiateRecords(DB::allRecords($classQuery));
    }

    public static function getTagsString($tags, $prefix = null)
    {
        if ($prefix) {
            $tags = array_filter($tags, fn ($Tag) => $Tag->HandlePrefix == $prefix);
        }

        return implode(', ', array_map(fn ($Tag) => $Tag->Title, $tags));
    }

    public static function getAllTitles()
    {
        return array_map(fn ($Tag) => $Tag->Title, static::getAll());
    }

    public static function filterTagsByPrefix(array $tags, $prefix)
    {
        return array_filter($tags, fn ($Tag) => $Tag->HandlePrefix == $prefix);
    }

    /**
     * Number of items to show for this tag: without posts that are hidden along
     * with their author, except to Staff
     */
    public function getItemsCount(): int
    {
        $conditions = ['TagID' => $this->getValue('ID')];
        $User = static::getUserFromEnvironment();

        return TagItem::getCount($User && $User->hasAccountLevel('Staff') ? $conditions : BlogPost::addTagItemConditions($conditions));
    }

    public function getReadableItems()
    {
        $items = [];

        // tag items for this tag, from the shared cache when it has them; the
        // key carries tag_items' write generation, so adding or removing an
        // item through this instance retires it
        $rows = null;
        $tagId = $this->getValue('ID');
        $cacheKey = method_exists(DB::class, 'getTableCacheGeneration')
            ? sprintf('tags/%u/items/%s', $tagId, DB::getTableCacheGeneration(TagItem::$tableName))
            : null;

        if ($cacheKey !== null) {
            $rows = Cache::fetch($cacheKey);
        }

        if (!is_array($rows)) {
            $rows = TagItem::getAllRecordsByWhere(['TagID' => $tagId]);

            if ($cacheKey !== null) {
                Cache::store($cacheKey, $rows, static::$cacheTtl);
            }
        }

        $tagItems = TagItem::instantiateRecords($rows);

        // load every item's context in one query per class (or from cache)
        static::prefetchRelated($tagItems, 'Context');

        foreach ($tagItems as $item) {
            try {
                if (!$item->Context) {
                    continue;
                }

                $items[] = $item;
            } catch (UserUnauthorizedException) {
                continue;
            }
        }

        return $items;
    }
}
