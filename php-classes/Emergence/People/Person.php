<?php

namespace Emergence\People;

use DB;
use VersionedRecord;
use PhotoMedia;
use Emergence\Comments\Comment;

class Person extends VersionedRecord implements IPerson
{
    public static $classLabel = 'Person / Contact';

    // support subclassing
    public static $rootClass = self::class;
    public static $defaultClass = self::class;
    public static $subClasses = [self::class];

    // VersionedRecord configuration
    public static $historyTable = 'history_people';

    // ActiveRecord configuration
    public static $tableName = 'people';

    // rows looked up by ID/username are kept in the shared cache across
    // requests (every creator, author, teacher and advisor shown is a
    // person). Any write to people through this instance, from the UI, the
    // API or raw SQL, retires them, so an account change takes effect on
    // the person's next request; writes from elsewhere within the cache TTL.
    // Credential checks read fresh (User::getByLogin(), verifyPassword()).
    public static $useCache = true;
    public static $singularNoun = 'person';
    public static $pluralNoun = 'people';
    public static $collectionRoute = '/people';

    public static $fields = [
        'FirstName' => [
            'includeInSummary' => true
        ]
        ,'LastName' => [
            'includeInSummary' => true
        ]
        ,'MiddleName' => [
            'notnull' => false
        ]
        ,'PreferredName' => [
            'default' => null
        ]
        ,'Gender' => [
            'type' => 'enum'
            ,'values' => ['Male','Female']
            ,'notnull' => false
        ]
        ,'BirthDate' => [
            'type' => 'date'
            ,'notnull' => false
            ,'accountLevelEnumerate' => 'Staff'
        ]
        ,'Email' => [
            'notnull' => false
            ,'unique' => true
            ,'accountLevelEnumerate' => 'User'
        ]
        ,'Phone' => [
            'type' => 'decimal'
            ,'length' => '15,0'
            ,'unsigned' => true
            ,'notnull' => false
            ,'accountLevelEnumerate' => 'User'
        ]
        ,'Location' => [
            'notnull' => false
        ]
        ,'About' => [
            'type' => 'clob'
            ,'notnull' => false
        ]
        ,'PrimaryPhotoID' => [
            'type' => 'integer'
            ,'unsigned' => true
            ,'notnull' => false
        ]
    ];

    public static $relationships = [
        'GroupMemberships' => [
            'type' => 'one-many'
            ,'class' => Groups\GroupMember::class
            ,'indexField' => 'GroupID'
            ,'foreign' => 'PersonID'
        ]
        ,'Groups' => [
            'type' => 'many-many'
            ,'class' => Groups\Group::class
            ,'linkClass' => Groups\GroupMember::class
            ,'linkLocal' => 'PersonID'
            ,'linkForeign' => 'GroupID'
        ]
        ,'PrimaryPhoto' => [
            'type' => 'one-one'
            ,'class' => PhotoMedia::class
            ,'local' => 'PrimaryPhotoID'
        ]
        ,'Photos' => [
            'type' => 'context-children'
            ,'class' => PhotoMedia::class
            ,'contextClass' => self::class
        ]
        ,'Comments' => [
            'type' => 'context-children'
            ,'class' => Comment::class
            ,'contextClass' => self::class
            ,'order' => ['ID' => 'DESC']
        ]
    ];

    public static $dynamicFields = [
        'PrimaryPhoto'
        ,'Photos'
        ,'groupIDs' => [
            'method' => 'getGroupIDs'
        ]
    ];

    public static $searchConditions = [
        'FirstName' => [
            'qualifiers' => ['any','name','fname','firstname','first']
            ,'points' => 2
            ,'sql' => 'FirstName LIKE "%%%s%%"'
        ]
        ,'LastName' => [
            'qualifiers' => ['any','name','lname','lastname','last']
            ,'points' => 2
            ,'sql' => 'LastName LIKE "%%%s%%"'
        ]
        ,'Username' => [
            'qualifiers' => ['any','username','uname','user']
            ,'points' => 2
            ,'sql' => 'Username LIKE "%%%s%%"'
        ]
        ,'Gender' => [
            'qualifiers' => ['gender','sex']
            ,'points' => 2
            ,'sql' => 'Gender LIKE "%s"'
        ]
        ,'Class' => [
            'qualifiers' => ['class']
            ,'points' => 2
            ,'sql' => 'Class LIKE "%%%s%%"'
        ]
        ,'AccountLevel' => [
            'qualifiers' => ['accountlevel']
            ,'points' => 2
            ,'sql' => 'AccountLevel LIKE "%%%s%%"'
        ]
        ,'Group' => [
            'qualifiers' => ['group']
            ,'points' => 1
            ,'join' => [
                'className' => Groups\GroupMember::class
                ,'aliasName' => 'GroupMember'
                ,'localField' => 'ID'
                ,'foreignField' => 'PersonID'
            ]
            ,'callback' => 'getGroupConditions'
        ]
    ];

    public static $validators = [
        'Class' => [
            'validator' => 'selection'
            ,'choices' => [] // filled dynamically in __classLoaded
            ,'required' => false
        ]
        ,'FirstName' => [
            'minlength' => 2
            ,'required' => true
            ,'errorMessage' => 'First name is required.'
        ]
        ,'LastName' => [
            'minlength' => 2
            ,'required' => true
            ,'errorMessage' => 'Last name is required.'
        ]
        ,'Email' => [
            'field' => 'Email'
            ,'validator' => 'email'
            ,'required' => false
        ]
        ,'Phone' => [
            'validator' => 'phone'
            ,'required' => false
        ]
        ,'BirthDate' => [
            'validator' => 'date_ymd'
            ,'required' => false
        ]
        ,'Gender' => [
            'validator' => 'selection'
            ,'required' => false
            ,'choices' => [] // filled dynamically in __classLoaded
        ]
    ];

    // Person
    public static function __classLoaded()
    {
        if (static::class == self::class) {
            self::$validators['Gender']['choices'] = self::$fields['Gender']['values'];
        }

        self::$validators['Class']['choices'] = static::getStaticSubClasses();

        parent::__classLoaded();
    }

    public function getValue($name)
    {
        switch ($name) {
            case 'FullName':
                return $this->getFullName();
            case 'FirstInitial':
                return strtoupper(substr($this->FirstName, 0, 1));
            case 'LastInitial':
                return strtoupper(substr($this->LastName, 0, 1));
            case 'FirstNamePossessive':
                if (str_ends_with($this->FirstName, 's')) {
                    return $this->FirstName . '\'';
                }
                return $this->FirstName . '\'s';
            case 'FullNamePossessive':
                $fullName = $this->FullName;

                if (str_ends_with($fullName, 's')) {
                    return $fullName . '\'';
                }
                return $fullName . '\'s';
            case 'EmailRecipient':
                return sprintf('"%s" <%s>', $this->FullName, $this->Email);
            default:
                return parent::getValue($name);
        }
    }

    public function getTitle()
    {
        return $this->getFullName();
    }

    public function getFullName()
    {
        return $this->FirstName . ' ' . $this->LastName;
    }

    public static function getByEmail($email)
    {
        return static::getByField('Email', $email);
    }

    public static function getByFullName($firstName, $lastName, array $conditions = [])
    {
        return static::getByWhere(array_merge([
            'FirstName' => $firstName
            ,'LastName' => $lastName
        ], $conditions));
    }

    public static function getOrCreateByFullName($firstName, $lastName, $save = false)
    {
        if ($Person = static::getByFullName($firstName, $lastName)) {
            return $Person;
        }
        return static::create([
            'FirstName' => $firstName
            ,'LastName' => $lastName
        ], $save);
    }

    public static function parseFullName($fullName)
    {
        $parts = preg_split('/\s+/', trim((string) $fullName), 2);

        if (count($parts) != 2) {
            throw new \Exception('Full name must contain a first and last name separated by a space.');
        }

        return [
            'FirstName' => $parts[0]
            ,'LastName' => $parts[1]
        ];
    }

    public function validate($deep = true)
    {
        // call parent
        parent::validate($deep);

        // strip any non-digit characters from phone before validation
        if ($this->Phone) {
            $this->Phone = preg_replace('/\D/', '', $this->Phone);
        }

        // check email uniqueness
        if ($this->isDirty && !$this->_validator->hasErrors('Email') && $this->Email) {
            $ExistingPerson = static::getByField('Email', $this->Email);

            if ($ExistingPerson && ($ExistingPerson->ID != $this->ID)) {
                $this->_validator->addError('Email', 'Email already registered to another account.');
            }
        }

        // save results
        return $this->finishValidation();
    }

    public static function getGroupConditions($handle, $matchedCondition)
    {
        $group = Groups\Group::getByHandle($handle);

        if (!$group) {
            return false;
        }

        $containedGroups = DB::allRecords('SELECT ID FROM `%s` WHERE `Left` BETWEEN %u AND %u', [
            Groups\Group::$tableName
            ,$group->Left
            ,$group->Right
        ]);

        $containedGroups = array_map(fn ($group) => $group['ID'], $containedGroups);

        return $matchedCondition['join']['aliasName'].'.GroupID'.' IN ('.implode(',', $containedGroups).')';
    }

    public function getGroupIDs()
    {
        return array_map(fn ($Group) => $Group->ID, $this->Groups);
    }
}
