<?php

namespace Emergence\People;

use DB;
use HandleBehavior;

class User extends Person implements IUser
{
    public static $minPasswordLength = 5;
    public static $usernameGenerator = 'flast';
    public static $onPasswordSet;

    public static $classLabel = 'User';

    public static $defaultClass = self::class;
    public static $subClasses = [self::class];
    public static $singularNoun = 'user';
    public static $pluralNoun = 'users';

    // ActiveRecord configuration
    public static $fields = [
        'Username' => [
            'unique' => true
            ,'includeInSummary' => true
        ]
        ,'Password' => [
            'type' => 'string'
            ,'excludeFromData' => true
        ]
        ,'AccountLevel' => [
            'type' => 'enum'
            ,'values' => ['Disabled','Contact','User','Staff','Administrator','Developer']
            ,'default' => 'User'
        ]
    ];

    public static $searchConditions = [
        'Username' => [
            'qualifiers' => ['any','username','uname','user']
            ,'points' => 3
            ,'sql' => 'Username LIKE "%%%s%%"'
        ]
        ,'AccountLevel' => [
            'qualifiers' => ['accountlevel']
            ,'points' => 2
            ,'sql' => 'AccountLevel LIKE "%%%s%%"'
        ]
    ];

    public static $validators = [
        'Username' => [
            'validator' => 'handle'
            ,'required' => true
            ,'errorMessage' => 'Username can only contain letters, numbers, hyphens, and underscores.'
        ]
        ,'AccountLevel' => [
            'validator' => 'selection'
            ,'choices' => [] // filled dynamically in __classLoaded
            ,'required' => false
        ]
    ];

    public static $dynamicFields = [];

    public static function __classLoaded()
    {
        // merge User classes into valid Person classes, but not again when child classes are loaded
        if (static::class == self::class) {
            Person::$subClasses = static::$subClasses = array_merge(Person::$subClasses, static::$subClasses);
            self::$validators['AccountLevel']['choices'] = self::$fields['AccountLevel']['values'];
        }

        // finish ActiveRecord initialization
        parent::__classLoaded();
    }

    public function getValue($name)
    {
        switch ($name) {
            case 'AccountLevelNumeric':
                return static::_getAccountLevelIndex($this->AccountLevel);
            case 'Handle':
                return $this->Username;
            default:
                return parent::getValue($name);
        }
    }

    public function validate($deep = true)
    {
        // call parent
        parent::validate($deep);

        // disallow 'system' username
        if ($this->isFieldDirty('Username') && strtolower($this->Username) === 'system') {
            $this->_validator->addError('Username', "Username 'system' is forbidden");
        }

        // check username uniqueness
        if ($this->isDirty && !$this->_validator->hasErrors('Username') && $this->Username) {
            $ExistingUser = static::getByUsername($this->Username);

            if ($ExistingUser && ($ExistingUser->ID != $this->ID)) {
                $this->_validator->addError('Username', 'Username already registered.');
            }
        }

        // save results
        return $this->finishValidation();
    }

    public function save($deep = true)
    {
        // generate user name if none provided
        if (!$this->Username) {
            $this->Username = static::getUniqueUsername($this->FirstName, $this->LastName);
        }

        // generate password if none provided
        if (!$this->Password) {
            $this->setClearPassword(static::generatePassword());
        }

        return parent::save($deep);
    }

    public function getTitle()
    {
        return sprintf('%s (%s)', $this->Username, $this->AccountLevel);
    }

    public function getHandle()
    {
        return $this->Username;
    }

    public static function getByHandle($handle)
    {
        return static::getByUsername($handle);
    }

    // enable login by email
    public static function getByLogin($username, $password)
    {
        // a login must see the account as stored now (account level,
        // password), not a cached copy
        $User = static::withoutCache(fn () => static::getByUsername($username));

        if ($User instanceof self && $User->hasAccountLevel('User') && $User->verifyPassword($password)) {
            return $User;
        }
        return null;
    }

    public static function getByUsername($username)
    {
        if (static::fieldExists('Email')) {
            return static::getByWhere([
                sprintf('`%2$s` = "%1$s" OR `%3$s` = "%1$s"', DB::escape($username), static::_cn('Username'), static::_cn('Email'))
            ]);
        }
        return static::getByField('Username', $username);
    }

    public function verifyPassword($password)
    {
        $storedPassword = $this->getStoredPassword();

        if ($storedPassword[0] == '$') {
            return password_verify((string) $password, (string) $storedPassword);
        }
        if (SHA1((string) $password) == $storedPassword) {
            $wasDirty = $this->isDirty;
            $this->setClearPassword($password);
            if (!$wasDirty) {
                $this->save();
            }
            return true;
        }

        return false;
    }

    /**
     * The password hash to verify against: for a saved record whose
     * password isn't being changed, read from the database, so a check never
     * passes on a cached copy of a password that has since changed
     */
    protected function getStoredPassword()
    {
        if ($this->getValue('isPhantom') || $this->isFieldDirty('Password')) {
            return (string) $this->getValue('Password');
        }

        try {
            $storedPassword = DB::oneValue(
                'SELECT `%s` FROM `%s` WHERE `%s` = %u',
                [static::_cn('Password'), static::$tableName, static::_cn('ID'), $this->getValue('ID')]
            );
        } catch (\TableNotFoundException) {
            $storedPassword = false;
        }

        return is_string($storedPassword) ? $storedPassword : (string) $this->getValue('Password');
    }

    public function setClearPassword($password)
    {
        $this->Password = password_hash((string) $password, PASSWORD_DEFAULT);

        if (is_callable(static::$onPasswordSet)) {
            call_user_func(static::$onPasswordSet, $password, $this);
        }
    }

    public function hasAccountLevel($accountLevel)
    {
        $accountLevelIndex = static::_getAccountLevelIndex($accountLevel);

        if ($accountLevelIndex === false) {
            return false;
        }
        return ($this->AccountLevelNumeric >= $accountLevelIndex);
    }

    public static function getUniqueUsername($firstName, $lastName, $options = [])
    {
        // apply default options
        $options = array_merge(
            ['suffixFormat' => '%s%u'],
            is_string(static::$usernameGenerator) || is_callable(static::$usernameGenerator) ? ['format' => static::$usernameGenerator] : static::$usernameGenerator,
            $options,
            ['handleField' => 'Username']
        );

        // create seed username
        switch ($options['format']) {
            case 'flast':
                $username = $firstName[0].$lastName;
                break;
            case 'firstl':
                $username = $firstName.$lastName[0];
                break;
            case 'first.last':
                $username = $firstName.'.'.$lastName;
                break;
            default:
                if (is_callable($options['format'])) {
                    $username = call_user_func($options['format'], $firstName, $lastName, $options);
                } else {
                    throw new Exception('Unknown format format.');
                }
        }

        // use HandleBehavior to transform characters and guarantee uniqueness
        return HandleBehavior::getUniqueHandle(static::class, $username, $options);
    }

    protected static function _getAccountLevelIndex($accountLevel)
    {
        return array_search($accountLevel, self::$fields['AccountLevel']['values']);
    }

    protected static function generatePassword($length = 8)
    {
        $chars = ['2', '3', '4', '5', '6', '7', '8', '9', 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'j', 'k', 'm', 'n', 'p', 'q', 'r', 's' ,'t', 'u', 'v', 'w', 'x', 'y', 'z'];
        $password = '';

        for ($i = 0; $i < $length; $i++) {
            $password .= $chars[mt_rand(0, count($chars) - 1)];
        }

        return $password;
    }
}
