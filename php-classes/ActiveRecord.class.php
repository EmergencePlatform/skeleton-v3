<?php

use Emergence\People\IPerson;
use Emergence\People\Person;
use Emergence\Interfaces\Image as IImage;

class ActiveRecord implements IImage
{
    // configurables
    /**
     * Name of table
     * @var string
     */
    public static $tableName = 'records';

    /**
     * Noun to describe singular object
     * @var string
     */
    public static $singularNoun = 'record';

    /**
     * Noun to describe a plurality of objects
     * @var string
     */
    public static $pluralNoun = 'records';

    /**
     * String to identify this class with in administrative interfaces
     * @var string
     */
    public static $classTitle = 'Untitled Class';

    /**
     * URL that can be prefixed to this record's identifier by $this->getURL
     * to generate a domain-relative address to this record
     * @var string
     */
    public static $collectionRoute;


    /**
     * False to automatically update instead of insert when a duplicate
     * key exception is thrown during save
     * @var string
     */
    public static $updateOnDuplicateKey = false;

    /**
     * Defaults values for field definitions
     * @var array
     */
    public static $fieldDefaults = [
        'type' => 'string'
    ];

    /**
     * Field definitions
     * @var array
     */
    public static $fields = [
        'ID' => [
            'type' => 'integer'
            ,'autoincrement' => true
            ,'unsigned' => true
            ,'includeInSummary' => true
        ]
        ,'Class' => [
            'type' => 'enum'
            ,'notnull' => true
            ,'values' => []
            ,'description' => 'PHP class responsible for loading/saving this record instance'
        ]
        ,'Created' => [
            'type' => 'timestamp'
            ,'default' => 'CURRENT_TIMESTAMP'
            ,'description' => 'Timestamp capturing when this record was first saved to the database'
        ]
        ,'CreatorID' => [
            'type' => 'integer'
            ,'notnull' => false
            ,'description' => 'ID of person who first saved this record to the database'
        ]
    ];

    /**
     * Index definitions
     * @var array
     */
    public static $indexes = [];

    /*
    * Validation checks
    * @var array
    */
    public static $validators = [];

    /**
     * Relationship definitions
     * @var array
     */
    public static $relationships = [
        'Creator' => [
            'type' => 'one-one'
            ,'class' => Person::class
            ,'local' => 'CreatorID'
        ]
    ];

    /*
    * Dynamic field definitions
    * @var array
    */
    public static $dynamicFields = [
        'Creator',
        'validationErrors' => [
            'getter' => 'getValidationErrors',
            'description' => 'Map of field names to any errors registered in most recent validation'
        ],
        'recordTitle' => [
            'getter' => 'getTitle',
            'description' => 'The self-generated title for the record'
        ],
        'recordURL' => [
            'getter' => 'getURL',
            'description' => 'The self-generated canonical URL the record'
        ],
        'availableActions' => [
            'getter' => 'getAvailableActions',
            'description' => 'Map of capabilities to whether they are available to the current user'
        ]
    ];

    /*
    * Search Condition definitions
    * @var array
    */
    public static $searchConditions = [
        'ID' => [
            'qualifiers' => ['id'],
            'points' => 3,
            'callback' => 'getIdSearchConditions'
        ],
        'Class' => [
            'qualifiers' => ['class'],
            'callback' => 'getClassSearchConditions'
        ]
    ];

    /*
    * Virtual fields for sorting
    * @var array
    */
    public static $sorters = [];

    /**
     * True to cache rows looked up by a single field (getByID, getByHandle,
     * getByField) in the shared cache (APCu), across requests. A class opts
     * in by declaring its own `public static $useCache = true;` (assigning
     * the inherited property would switch it on for every class).
     */
    public static $useCache = false;

    /**
     * Seconds a row stays in the shared record cache. Writes through this
     * instance invalidate it at once; this bounds how long a write made
     * elsewhere (another instance, a CLI process) can go unseen.
     */
    public static $cacheTtl = 300;

    /**
     * Per-request copies of rows looked up by a single field, for every
     * class, keyed by table then "Field:value". An entry is trusted only
     * while no write to its table has happened since it was stored.
     */
    protected static $_requestRowCache = [];

    /**
     * Most rows kept per table in the per-request cache
     */
    public static $requestRowCacheLimit = 2000;

    /**
     * Depth of withoutCache() calls in progress
     */
    protected static $_bypassCacheDepth = 0;

    /**
     * True to track modification time/person
     */
    public static $trackModified = false;

    /**
     * Name of relationship to use for thumbnail media by default
     */
    public static $thumbnailRelationship = 'PrimaryPhoto';

    // support subclassing
    public static $rootClass;
    public static $defaultClass;
    public static $subClasses;

    // protected members
    protected static $_stackedConfigs = [];

    protected $_record;
    protected $_convertedValues;
    protected $_relatedObjects = [];
    protected $_isDirty;
    protected $_isPhantom;
    protected $_isValid = true;
    protected $_isNew = false;
    protected $_isUpdated = false;
    protected $_isDestroyed = false;
    protected $_validator;
    protected $_validationErrors = [];
    protected $_originalValues = [];


    // magic methods
    /**
     * Emergence extended magic method called after class and configuration are loaded
     */
    public static function __classLoaded()
    {
        if (static::$trackModified) {
            if (empty(static::$fields['Modified'])) {
                static::$fields['Modified'] = [
                    'type' => 'timestamp'
                    ,'notnull' => false
                    ,'description' => 'Timestamp capturing when changes to this record were last saved to the database'
                ];
            }

            if (empty(static::$fields['ModifierID'])) {
                static::$fields['ModifierID'] = [
                    'type' => 'uint'
                    ,'notnull' => false
                    ,'description' => 'ID of person who last saved changes to this record to the database'
                ];
            }

            if (empty(static::$relationships['Modifier'])) {
                static::$relationships['Modifier'] = [
                    'type' => 'one-one',
                    'class' => Person::class,
                    'local' => 'ModifierID'
                ];

                if (!in_array('Modifier', static::$dynamicFields)) {
                    static::$dynamicFields[] = 'Modifier';
                }
            }
        }
    }

    public function __construct($record = [], $isDirty = false, $isPhantom = null)
    {
        $this->_record = static::_convertRecord($record);
        $this->_isPhantom = $isPhantom ?? empty($record);
        $this->_isDirty = $this->_isPhantom || $isDirty;

        // authorize read access
        if (!$this->userCanReadRecord()) {
            throw new UserUnauthorizedException('read authorization denied');
        }

        // set Class
        if (static::_fieldExists('Class') && !$this->Class) {
            $this->Class = static::class;
        }
    }

    public function __toString()
    {
        return sprintf('[%s](%s)', $this->getTitle(), $this->getURL());
    }

    protected static function _initStackedConfig($propertyName)
    {
        $className = static::class;

        // merge fields from first ancestor up
        $classes = class_parents($className);
        array_unshift($classes, $className);

        $config = [];
        while ($class = array_pop($classes)) {
            // as of PHP 8.1, get_class_vars() returns the *declared default*
            // of a static property instead of its current value (5.6–8.0
            // returned the live value), which hid every runtime mutation made
            // by __classLoaded()/config layers — e.g. dynamically-populated
            // selection-validator choices — and made all such records fail
            // validation; read live statics via reflection instead
            $classVars = (new \ReflectionClass($class))->getStaticProperties() + get_class_vars($class);
            if (!empty($classVars[$propertyName])) {
                $config = array_merge($config, $classVars[$propertyName]);
            }
        }

        // filter out falsey configs
        $config = array_filter($config);

        // apply property-specific initialization
        if ($propertyName == 'fields') {
            $config = static::_initFields($config);
        } elseif ($propertyName == 'relationships') {
            $config = static::_initRelationships($config);
        } elseif ($propertyName == 'dynamicFields') {
            $config = static::_initDynamicFields($config);
        } elseif ($propertyName == 'validators') {
            $config = static::_initValidators($config);
        }

        return $config;
    }

    public static function &getStackedConfig($propertyName, $key = null)
    {
        $null = null;
        $className = static::class;

        if (!isset(static::$_stackedConfigs[$className][$propertyName])) {
            static::$_stackedConfigs[$className][$propertyName] = static::_initStackedConfig($propertyName);
        }

        if ($key) {
            if (array_key_exists($key, static::$_stackedConfigs[$className][$propertyName])) {
                return static::$_stackedConfigs[$className][$propertyName][$key];
            }
            return $null;
        }
        return static::$_stackedConfigs[$className][$propertyName];
    }

    public static function aggregateStackedConfig($propertyName)
    {
        $config = [];

        foreach (static::getSubClasses() as $subClass) {
            $config = array_merge($config, $subClass::getStackedConfig($propertyName));
        }

        return $config;
    }

    protected static function _convertRecord($record)
    {
        return $record;
    }

    public function __get($name)
    {
        return $this->getValue($name);
    }

    public function __set($name, $value)
    {
        return $this->setValue($name, $value);
    }

    public function __isset($name)
    {
        return $this->getValue($name) !== null;
    }

    public function getValue($name)
    {
        switch ($name) {
            case 'isDirty':
                return $this->_isDirty;

            case 'isPhantom':
                return $this->_isPhantom;

            case 'isValid':
                return $this->_isValid;

            case 'isNew':
                return $this->_isNew;

            case 'isUpdated':
                return $this->_isUpdated;

            case 'isDestroyed':
                return $this->_isDestroyed;

            case 'validationErrors':
                return $this->getValidationErrors();

            case 'originalValues':
                return $this->_originalValues;

            default:
                // handle field
                if (static::_fieldExists($name)) {
                    return $this->_getFieldValue($name);
                }
                // handle relationship
                if (static::_relationshipExists($name)) {
                    return $this->_getRelationshipValue($name);
                }
                // default Handle to ID if not caught by fieldExists
                if ($name == 'Handle') {
                    return $this->ID;
                }
                // handle field
                if (count($path = explode('.', (string) $name)) >= 2 && static::_relationshipExists($path[0])) {
                    $related = $this->_getRelationshipValue(array_shift($path));
                    while (is_array($related)) {
                        $related = $related[array_shift($path)];
                    }
                    return is_object($related) ? $related->getValue(implode('.', $path)) : $related;
                }
                return null;
        }
    }

    public function setValue($name, $value)
    {
        return $this->_setFieldValue($name, $value);
    }


    // public methods
    public function getTitle()
    {
        return static::fieldExists('Title') && $this->Title ? $this->Title : "$this->Class #$this->ID";
    }

    public function getHandle()
    {
        return static::fieldExists('Handle') ? $this->Handle : $this->ID;
    }

    public function getURL($suffix = '/', $params = [])
    {
        $url = static::$collectionRoute;

        if (!$url) {
            return null;
        }

        $url .= '/'.$this->getHandle();

        $suffix = ltrim((string) $suffix, '/');

        if ($suffix !== '' && $suffix !== '0') {
            $url .= '/'.$suffix;
        }

        if (!empty($params)) {
            $url .= '?'.http_build_query($params);
        }

        return $url;
    }

    /**
     * @deprecated
     */
    public function getThumbnailURL($maxWidth, $maxHeight = null, $exactSize = true)
    {
        return $this->getImageUrl($maxWidth, $maxHeight, [
            'fillColor' => $exactSize && is_string($exactSize) ? $exactSize : null,
            'cropped' => $exactSize && !is_string($exactSize)
        ]);
    }

    // implement Image interface:
    public function getProxiedImageObject()
    {
        if (
            static::$thumbnailRelationship &&
            static::_relationshipExists(static::$thumbnailRelationship) &&
            ($ThumbObject = $this->_getRelationshipValue(static::$thumbnailRelationship)) &&
            $ThumbObject instanceof IImage
        ) {
            return $ThumbObject;
        }

        return null;
    }

    public function getImageUrl($maxWidth = null, $maxHeight = null, array $options = [])
    {
        if ($proxiedImageObject = $this->getProxiedImageObject()) {
            return $proxiedImageObject->getImageUrl($maxWidth, $maxHeight, $options);
        }

        return null;
    }

    public function getImage(array $options = [])
    {
        if ($proxiedImageObject = $this->getProxiedImageObject()) {
            return $proxiedImageObject->getImage($options);
        }

        return null;
    }

    public function getAvailableActions(IPerson $User = null)
    {
        $User = $User ?: static::getUserFromEnvironment();

        return [
            'create' => $this->userCanCreateRecord($User),
            'read' => $this->userCanReadRecord($User),
            'update' => $this->userCanUpdateRecord($User),
            'delete' => $this->userCanDeleteRecord($User),
        ];
    }

    public function userCanCreateRecord(IPerson $User = null)
    {
        return true;
    }

    public function userCanReadRecord(IPerson $User = null)
    {
        return true;
    }

    public function userCanUpdateRecord(IPerson $User = null)
    {
        return true;
    }

    public function userCanDeleteRecord(IPerson $User = null)
    {
        return true;
    }

    public function userCanEnumerateField($field)
    {
        $fieldOptions = static::getStackedConfig('fields', $field);

        if (!empty($fieldOptions['accountLevelEnumerate'])) {
            return ($User = static::getUserFromEnvironment()) ? $User->hasAccountLevel($fieldOptions['accountLevelEnumerate']) : false;
        }

        return true;
    }

    public function userCanEnumerateDynamicField($field)
    {
        $fieldOptions = static::getStackedConfig('dynamicFields', $field);

        if (!empty($fieldOptions['accountLevelEnumerate'])) {
            return ($User = static::getUserFromEnvironment()) ? $User->hasAccountLevel($fieldOptions['accountLevelEnumerate']) : false;
        }

        return true;
    }

    public function userCanWriteField($field)
    {
        $fieldOptions = static::getFieldOptions($field);

        if (!empty($fieldOptions['accountLevelWrite'])) {
            return ($User = static::getUserFromEnvironment()) ? $User->hasAccountLevel($fieldOptions['accountLevelWrite']) : false;
        }

        return true;
    }

    public static function create($values = [], $save = false)
    {
        $className = static::class;

        // create class
        $ActiveRecord = new $className();
        $ActiveRecord->setFields($values);

        if ($save) {
            $ActiveRecord->save();
        }

        return $ActiveRecord;
    }

    public function clearRelatedObject($name)
    {
        if (!$name) {
            return false;
        }

        unset($this->_relatedObjects[$name]);
        return null;
    }

    public function isA($class)
    {
        return is_a($this, $class);
    }


    public function addValidationErrors($array)
    {
        foreach ($array as $field => $errorMessage) {
            $this->addValidationError($field, $errorMessage);
        }
    }

    public function addValidationError($field, $errorMessage)
    {
        $this->_isValid = false;
        $this->_validationErrors[$field] = $errorMessage;
    }

    public function getValidationError($field)
    {
        // break apart path
        $crumbs = explode('.', (string) $field);

        // resolve path recursively
        $cur = &$this->_validationErrors;
        while ($crumb = array_shift($crumbs)) {
            if (array_key_exists($crumb, $cur)) {
                $cur = &$cur[$crumb];
            } else {
                return null;
            }
        }

        // return current value
        return $cur;
    }

    public function getValidationErrors()
    {
        return array_filter($this->_validationErrors);
    }


    private $_isValidating = false;
    public function validate($deep = true)
    {
        if ($this->_isValidating) {
            return null;
        }

        $this->_isValidating = true;

        $this->_isValid = true;
        $this->_validationErrors = [];

        if (!isset($this->_validator)) {
            $this->_validator = new RecordValidator($this->_record);
        } else {
            $this->_validator->resetErrors();
        }

        // iterate through validators config
        static::getStackedConfig('validators');
        if (count(static::getStackedConfig('validators')) > 0) {
            foreach (static::getStackedConfig('validators') as $validator => $options) {
                $fieldId = empty($options['id'])
                    ? (empty($options['field']) ? $validator : $options['field'])
                    : (
                        $options['id']
                    );

                if (isset($options['validator']) && $options['validator'] == 'require-relationship') {
                    if (!$this->_getRelationshipValue($options['field'])) {
                        $this->_validator->addError($options['field'], empty($options['errorMessage']) ? sprintf(_('Required related %s is missing.'), Inflector::spacifyCaps($fieldId)) : $options['errorMessage']);
                    }
                } elseif (isset($options['validator']) && is_callable($options['validator'])) {
                    call_user_func($options['validator'], $this->_validator, $this, $options, $validator);
                } else {
                    $isValid = $this->_validator->validate($options);

                    // check uniqueness
                    if (
                        !empty($options['unique']) &&
                        $isValid &&
                        $this->isFieldDirty($options['field']) &&
                        ($value = $this->getValue($options['field'])) &&
                        static::getByWhere([$options['field'] => $value, 'ID != ' . ($this->ID ?: 0)])
                    ) {
                        $this->_validator->addError(
                            $fieldId,
                            empty($options['duplicateMessage']) ? sprintf(_('%s matches another existing record.'), Inflector::spacifyCaps($fieldId)) : _($options['duplicateMessage'])
                        );
                    }
                }
            }

            $this->finishValidation();
        }

        // validate related objects
        if ($deep) {
            foreach (static::getStackedConfig('relationships') as $relationship => $options) {
                if (empty($this->_relatedObjects[$relationship])) {
                    continue;
                }


                if ($options['type'] == 'one-one') {
                    if ($this->_relatedObjects[$relationship]->isDirty) {
                        if ($this->_relatedObjects[$relationship]->validate() !== null) {
                            $validationErrors = $this->_relatedObjects[$relationship]->validationErrors;

                            if (count($validationErrors) > 0) {
                                $this->_validationErrors[$relationship] = $validationErrors;
                            }
                        }

                        $this->_isValid = $this->_isValid && $this->_relatedObjects[$relationship]->isValid;
                    }
                } elseif ($options['type'] == 'one-many') {
                    foreach ($this->_relatedObjects[$relationship] as $i => $object) {
                        if ($object->isDirty) {
                            if ($object->validate() !== null) {
                                $validationErrors = $object->validationErrors;

                                if (count($validationErrors) > 0) {
                                    $this->_validationErrors[$relationship][$i] = $validationErrors;
                                }
                            }

                            $this->_isValid = $this->_isValid && $object->isValid;
                        }
                    }
                } elseif ($options['type'] == 'context-children') {
                    foreach ($this->_relatedObjects[$relationship] as $i => $object) {
                        if ($object->isDirty) {
                            if ($object->validate() !== null) {
                                $validationErrors = $object->validationErrors;

                                if (count($validationErrors) > 0) {
                                    $this->_validationErrors[$relationship][$i] = $validationErrors;
                                }
                            }

                            $this->_isValid = $this->_isValid && $object->isValid;
                        }
                    }
                }
            }
        }

        $this->_isValidating = false;

        return $this->_isValid;
    }

    protected function finishValidation()
    {
        $this->_isValid = $this->_isValid && !$this->_validator->hasErrors();

        if (!$this->_isValid) {
            $this->_validationErrors = array_merge($this->_validationErrors, $this->_validator->getErrors());
        }

        return $this->_isValid;
    }

    public function changeClass($className = false, $fieldValues = false, $autoSave = true)
    {
        if (!$className) {
            $className = $this->Class;
        }

        // return if no change needed
        if ($className == static::class) {
            $ActiveRecord = $this;
        } else {
            $this->_record[static::_cn('Class')] = $className;
            $ActiveRecord = new $className($this->_record, true, $this->isPhantom);
        }

        if ($fieldValues) {
            $ActiveRecord->setFields($fieldValues);
        }

        if (!$this->isPhantom && $autoSave) {
            $ActiveRecord->save();
        }


        return $ActiveRecord;
    }

    public function setFields($values)
    {
        foreach ($values as $field => $value) {
            $this->_setFieldValue($field, $value);
        }
    }

    public function setField($field, $value)
    {
        $this->_setFieldValue($field, $value);
    }

    public function getSummary($include = [])
    {
        $data = [];

        $summaryFields = array_filter(static::getStackedConfig('summaryFields'));

        if ($summaryFields !== []) {
            foreach (array_keys($summaryFields) as $field) {
                if (static::_fieldExists($field)) {
                    $data[$field] = $this->_getFieldValue($field);
                } elseif ($this->userCanEnumerateDynamicField($field)) {
                    $data[$field] = $this->getDynamicFieldValue($field, $include != '*' && !in_array($field, $include));
                }
            }
        } else {
            foreach (static::getClassFields() as $field => $options) {
                if (!empty($options['includeInSummary'])) {
                    $data[$field] = $this->_getFieldValue($field);
                }
            }

            foreach (static::getStackedConfig('dynamicFields') as $field => $options) {
                if (!empty($options['includeInSummary']) && $this->userCanEnumerateDynamicField($field)) {
                    $data[$field] = $this->getDynamicFieldValue($field, $include != '*' && !in_array($field, $include));
                }
            }
        }

        return $data;
    }

    public function getData()
    {
        $data = [];

        foreach (static::getClassFields() as $field => $options) {
            if (empty($options['excludeFromData']) && $this->userCanEnumerateField($field)) {
                $data[$field] = $this->_getFieldValue($field);
            }
        }

        return $data;
    }

    public function getDetails($include = '*', $stringsOnly = false)
    {
        $data = $this->getData();

        foreach (static::getStackedConfig('dynamicFields') as $field => $options) {
            if ($include != '*' && !in_array($field, $include)) {
                continue;
            }

            if (!$this->userCanEnumerateDynamicField($field)) {
                continue;
            }

            $data[$field] = $this->getDynamicFieldValue($field, $stringsOnly);
        }

        return $data;
    }

    public function isFieldDirty($field)
    {
        return $this->isPhantom || $this->isNew || array_key_exists($field, $this->_originalValues);
    }

    public function getOriginalValue($field)
    {
        return $this->_originalValues[$field];
    }

    public function dumpData($exit = false)
    {
        Debug::dump($this->getData(), $exit, static::class);
    }

    protected $_isSaving = false;
    public function save($deep = true)
    {
        // prevent concurrent operations
        if ($this->_isSaving) {
            return null;
        }

        $this->_isSaving = true;

        // fire event
        Emergence\EventBus::fireEvent('beforeRecordSave', static::getRootClass(), [
            'Record' => $this,
            'deep' => $deep
        ]);

        // set creator
        if (static::_fieldExists('CreatorID') && !$this->CreatorID) {
            $Creator = static::getUserFromEnvironment();
            $this->CreatorID = $Creator ? $Creator->ID : null;
        }

        // set created
        if (static::_fieldExists('Created') && (!$this->Created || ($this->Created == 'CURRENT_TIMESTAMP'))) {
            $this->Created = time();
        }


        // traverse relationships before validation
        if ($deep) {
            $this->_preSaveRelationships();
        }

        // validate
        if (!$this->validate($deep)) {
            throw new RecordValidationException($this, 'Cannot save invalid record');
        }

        // clear caches
        foreach (static::getClassFields() as $field => $options) {
            if (!empty($options['unique']) || !empty($options['primary'])) {
                $key = sprintf('%s/%s:%s', static::$tableName, $field, $this->getValue($field));
                DB::clearCachedRecord($key);
            }
        }

        // traverse relationships
        if ($deep) {
            $this->_saveRelationships();
        }

        $wasDirty = $this->isDirty;
        if ($wasDirty) {
            // authorize create/update access
            if ($this->_isPhantom && !$this->userCanCreateRecord()) {
                throw new UserUnauthorizedException('create authorization denied');
            }
            // authorize create/update access
            if (!$this->_isPhantom && !$this->userCanUpdateRecord()) {
                throw new UserUnauthorizedException('update authorization denied');
            }
            if (!$this->_isPhantom && static::$trackModified) {
                $this->Modified = time();

                $Modifier = static::getUserFromEnvironment();
                $this->ModifierID = $Modifier ? $Modifier->ID : null;
            }
            // prepare record values
            $recordValues = $this->_prepareRecordValues();
            // transform record to set array
            $set = static::_mapValuesToSet($recordValues);
            // create new or update existing
            if ($this->_isPhantom) {
                $insertQuery = DB::prepareQuery(
                    'INSERT INTO `%s` SET %s',
                    [
                        static::$tableName
                        , implode(',', $set)
                    ]
                );

                try {
                    try {
                        DB::nonQuery($insertQuery);
                    } catch (TableNotFoundException $e) {
                        // auto-create table and try insert again
                        DB::multiQuery(SQL::getCreateTable(static::class));

                        DB::nonQuery($insertQuery);
                    }

                    $this->_record['ID'] = DB::insertID();
                    $this->_isPhantom = false;
                    $this->_isNew = true;
                } catch (DuplicateKeyException $e) {
                    if (
                        static::$updateOnDuplicateKey &&
                        ($duplicateKeyName = $e->getDuplicateKey()) !== null &&
                        $duplicateKeyName !== '' &&
                        (
                            ($duplicateKeyName === 'PRIMARY') ||
                            ($duplicateKeyConfig = static::getStackedConfig('indexes', $duplicateKeyName))
                        )
                    ) {
                        if (!empty($duplicateKeyConfig)) {
                            $keyFields = $duplicateKeyConfig['fields'];
                        } else {
                            $keyFields = [];
                            foreach (static::getClassFields() as $fieldName => $fieldConfig) {
                                if (!empty($fieldConfig['primary'])) {
                                    $keyFields[] = $fieldName;
                                }
                            }
                        }

                        $keyValues = array_intersect_key($recordValues, array_flip($keyFields));
                        $deltaValues = array_diff_key($recordValues, array_flip(['Created', 'CreatorID']));

                        DB::nonQuery(
                            'UPDATE `%s` SET %s WHERE %s',
                            [
                                static::$tableName,
                                implode(',', static::_mapValuesToSet($deltaValues)),
                                implode(' AND ', static::_mapConditions($keyValues))
                            ]
                        );

                        $this->_record = static::getRecordByWhere($keyValues);

                        $this->_isPhantom = false;
                        $this->_isUpdated = true;
                    } else {
                        throw $e;
                    }
                }
            } elseif (count($set) > 0) {
                DB::nonQuery(
                    'UPDATE `%s` SET %s WHERE `%s` = %u',
                    [
                        static::$tableName
                        , implode(',', $set)
                        , static::_cn('ID')
                        , $this->ID
                    ]
                );

                $this->_isUpdated = true;
            }
            // clear cache
            static::_invalidateRecordCaches($this->ID);
            static::clearRequestRowCache();
            // update state
            $this->_isDirty = false;
        }

        // traverse relationships again
        if ($deep) {
            $this->_postSaveRelationships();
        }

        $this->_isSaving = false;

        // fire event
        Emergence\EventBus::fireEvent('afterRecordSave', static::getRootClass(), [
            'Record' => $this,
            'deep' => $deep,
            'wasDirty' => $wasDirty
        ]);
        return null;
    }

    protected function _preSaveRelationships()
    {
        // save relationship objects
        foreach (static::getStackedConfig('relationships') as $relationship => $options) {
            if (!isset($this->_relatedObjects[$relationship])) {
                continue;
            }

            if ($options['type'] == 'one-many' && $options['local'] == 'ID') {
                foreach ($this->_relatedObjects[$relationship] as $related) {
                    foreach ($related::getStackedConfig('relationships') as $otherRelationship => $otherOptions) {
                        if ($otherOptions['type'] == 'one-one' && $otherOptions['local'] == $options['foreign']) {
                            $related->_setRelationshipValue($otherRelationship, $this);
                            break;
                        }
                    }
                }
            } elseif ($options['type'] == 'context-children') {
                foreach ($this->_relatedObjects[$relationship] as $related) {
                    $related->_setRelationshipValue('Context', $this);
                }
            }
        }
    }

    protected function _saveRelationships()
    {
        // save relationship objects
        foreach (static::getStackedConfig('relationships') as $relationship => $options) {
            if (!isset($this->_relatedObjects[$relationship])) {
                continue;
            }

            if ($options['type'] == 'one-one') {
                $related = $this->_relatedObjects[$relationship];
                $related->save();

                if (!empty($options['link']) && is_array($options['link'])) {
                    foreach ($options['link'] as $linkLocal => $linkForeign) {
                        $this->_setFieldValue(is_string($linkLocal) ? $linkLocal : $linkForeign, $this->_relatedObjects[$relationship]->getValue($linkForeign));
                    }
                } elseif ($options['local'] != 'ID') {
                    $this->_setFieldValue($options['local'], $related->getValue($options['foreign']));
                }
            } elseif ($options['type'] == 'one-many') {
                if ($options['local'] != 'ID') {
                    foreach ($this->_relatedObjects[$relationship] as $related) {
                        if ($related->isPhantom) {
                            $related->_setFieldValue($options['foreign'], $this->_getFieldValue($options['local']));
                        }

                        $related->save();
                    }
                }
            } elseif ($options['type'] == 'context-children') {
                foreach ($this->_relatedObjects[$relationship] as $related) {
                    $related->save();
                }
            } elseif ($options['type'] == 'handle') {
                $this->_setFieldValue($options['local'], $this->_relatedObjects[$relationship]->Handle);
            } else {
                // TODO: Implement other methods
            }
        }
    }

    protected function _postSaveRelationships()
    {
        //die('psr');
        // save relationship objects
        foreach (static::getStackedConfig('relationships') as $relationship => $options) {
            if (!isset($this->_relatedObjects[$relationship])) {
                continue;
            }

            if ($options['type'] == 'handle') {

                $this->_relatedObjects[$relationship]->Context = $this;
                $this->_relatedObjects[$relationship]->save();

            } elseif ($options['type'] == 'one-one') {

                $related = $this->_relatedObjects[$relationship];

                if ($options['local'] == 'ID') {
                    $related->setField($options['foreign'], $this->getValue($options['local']));
                }

                if ($related::relationshipExists('Context') && $related->Context === $this) {
                    $related->setField('ContextID', $this->ID);
                }

                if ($related->isDirty) {
                    $related->save();
                }

            } elseif ($options['type'] == 'one-many' && $options['local'] == 'ID') {

                $relatedObjectClass = $options['class'];
                $relatedObjects = [];
                foreach ($this->_relatedObjects[$relationship] as $related) {
                    $related->setField($options['foreign'], $this->getValue($options['local']));
                    $related->save();
                    $relatedObjects[$related->ID] = $related;
                }

                if (isset($options['prune']) && $options['prune'] == 'delete') {
                    $orphans = $relatedObjectClass::getAllByWhere([
                        $options['foreign'] => $this->ID,
                        'ID' => [
                            'operator' => 'NOT IN',
                            'values' => array_keys($relatedObjects)
                        ]
                    ]);

                    foreach ($orphans as $orphan) {
                        $orphan->destroy();
                    }
                }

            } elseif ($options['type'] == 'context-children') {

                $relatedObjectClass = $options['class'];
                $relatedObjects = [];
                foreach ($this->_relatedObjects[$relationship] as $related) {
                    $related->Context = $this;
                    $related->save();
                    $relatedObjects[$related->ID] = $related;
                }
                if (isset($options['prune'])) {
                    $orphans = $relatedObjectClass::getAllByWhere([
                        $options['foreign'] => $this->ID,
                        'ID' => [
                            'operator' => 'NOT IN',
                            'values' => array_keys($relatedObjects)
                        ]
                    ]);

                    switch ($options['prune']) {
                        case 'unlink':
                            foreach ($orphans as $orphan) {
                                $orphan->Context = null;
                                $orphan->save();
                            }

                            break;

                        case 'delete':
                            foreach ($orphans as $orphan) {
                                $orphan->destroy();
                            }

                            break;

                        default:
                            throw new Exception('Unhandled prune option');
                    }
                }

            } elseif ($options['type'] == 'many-many') {

                $relatedObjectClass = $options['linkClass'];
                $relatedObjects = [];
                foreach ($this->_relatedObjects[$relationship] as $related) {
                    $related->setValue($options['relationshipLocal'], $this);
                    $related->save();
                    $relatedObjects[$related->ID] = $related;
                }

                if (isset($options['prune']) && $options['prune'] == 'delete') {
                    $orphans = $relatedObjectClass::getAllByWhere([
                        $options['linkLocal'] => $this->ID,
                        'ID' => [
                            'operator' => 'NOT IN',
                            'values' => array_keys($relatedObjects)
                        ]
                    ]);

                    foreach ($orphans as $orphan) {
                        $orphan->destroy();
                    }
                }
            }
        }
    }


    public function destroy()
    {
        return $this->_isDestroyed = static::delete($this->ID);
    }

    public static function delete($id)
    {
        if (!$Record = static::getByID($id)) {
            return false;
        }

        // authorize delete access
        if (!$Record->userCanDeleteRecord()) {
            throw new UserUnauthorizedException('delete authorization denied');
        }

        DB::nonQuery('DELETE FROM `%s` WHERE `%s` = %u', [
            static::$tableName
            ,static::_cn('ID')
            ,$id
        ]);

        static::_invalidateRecordCaches($id);
        static::clearRequestRowCache();

        return DB::affectedRows() > 0;
    }

    public static function getByContextObject(ActiveRecord $Record, $options = [])
    {
        return static::getByContext($Record->getRootClass(), $Record->ID, $options);
    }

    public static function getByContext($contextClass, $contextID, $options = [])
    {
        $options = array_merge([
            'conditions' => []
            ,'order' => false
        ], $options);

        $options['conditions']['ContextClass'] = $contextClass;
        $options['conditions']['ContextID'] = $contextID;

        $record = static::getRecordByWhere($options['conditions'], $options);

        $className = static::_getRecordClass($record);

        return $record ? new $className($record) : null;
    }

    public static function getByHandle($handle)
    {
        return static::fieldExists('Handle') ? static::getByField('Handle', $handle) : static::getByID($handle);
    }

    public static function getByID($id)
    {
        $record = static::getRecordByField('ID', $id, true);

        return static::instantiateRecord($record);
    }

    public static function getByField($field, $value)
    {
        $record = static::getRecordByField($field, $value);

        return static::instantiateRecord($record);
    }

    public static function getRecordByField($field, $value)
    {
        // the per-request row cache and the shared cache are both consulted
        // before anything that needs the database connection (quoteValue()
        // escapes through it), so a cached lookup opens no connection
        $cacheable = is_scalar($value);
        $bypass = self::$_bypassCacheDepth > 0;

        if ($cacheable) {
            $requestKey = $field.':'.$value;
            $cacheKey = static::$useCache ? static::getRecordCacheKey($field, $value) : null;
        }

        if ($cacheable && !$bypass) {
            if (static::_hasRequestCachedRow($requestKey)) {
                return static::_getRequestCachedRow($requestKey);
            }

            if (is_string($cacheKey)) {
                $record = Cache::fetch($cacheKey);

                // an array is the row; 0 records that no row matched
                if (is_array($record) || $record === 0) {
                    $record = is_array($record) ? $record : null;
                    static::_storeRequestCachedRow($requestKey, $record);

                    return $record;
                }
            }
        }

        $query = 'SELECT * FROM `%s` WHERE `%s` = %s LIMIT 1';
        $params = [
            static::$tableName
            , static::_cn($field)
            , static::quoteValue($value)
        ];

        try {
            $record = DB::oneRecord($query, $params);
        } catch (TableNotFoundException) {
            return null;
        }

        if ($cacheable) {
            static::_storeRequestCachedRow($requestKey, $record);

            if (static::$useCache && is_string($cacheKey ?? null)) {
                if (is_array($record) && isset($record['ID']) && $record['ID'] !== '') {
                    Cache::store($cacheKey, $record, static::$cacheTtl);

                    if (!method_exists(DB::class, 'getTableCacheGeneration')) {
                        static::mapDependentCacheKey($record['ID'], $cacheKey);
                    }
                } elseif (!$record && method_exists(DB::class, 'getTableCacheGeneration')) {
                    // remember the miss too (a page config looks up a handle
                    // that may not exist on every request); the generation in
                    // the key retires it as soon as a row is written here
                    Cache::store($cacheKey, 0, static::$cacheTtl);
                }
            }
        }

        return $record;
    }

    /**
     * Run $fn with every single-field lookup (getByID, getByHandle,
     * getByField) read from the database instead of either cache, for code
     * that must see what was just written anywhere: credential checks, for
     * one. The fresh rows still refresh both caches.
     *
     * @return mixed what $fn returns
     */
    public static function withoutCache(callable $fn)
    {
        self::$_bypassCacheDepth++;

        try {
            return $fn();
        } finally {
            self::$_bypassCacheDepth--;
        }
    }

    /**
     * Key for a row in the shared (cross-request) record cache, or null when
     * the shared cache isn't usable. The key carries the table's write
     * generation, so any write to the table made through this instance
     * (ActiveRecord or raw SQL) retires every cached row of it at once.
     */
    public static function getRecordCacheKey($field, $value)
    {
        if (!method_exists(DB::class, 'getTableCacheGeneration')) {
            // older emergence/php-core: legacy key, invalidated per record
            // by _invalidateRecordCaches()
            return sprintf('ar/%s/%s:%s', static::$tableName, $field, $value);
        }

        return sprintf('ar/%s/%s/%s:%s', static::$tableName, DB::getTableCacheGeneration(static::$tableName), $field, $value);
    }

    protected static function _requestRowCacheGeneration()
    {
        return method_exists(DB::class, 'getWriteGeneration') ? DB::getWriteGeneration(static::$tableName) : 0;
    }

    protected static function _hasRequestCachedRow($key)
    {
        $table = static::$tableName;

        if (!isset(self::$_requestRowCache[$table]) || !array_key_exists($key, self::$_requestRowCache[$table]['rows'])) {
            return false;
        }

        if (self::$_requestRowCache[$table]['generation'] !== static::_requestRowCacheGeneration()) {
            unset(self::$_requestRowCache[$table]);

            return false;
        }

        return true;
    }

    protected static function _getRequestCachedRow($key)
    {
        return self::$_requestRowCache[static::$tableName]['rows'][$key];
    }

    protected static function _storeRequestCachedRow($key, $record)
    {
        $table = static::$tableName;
        $generation = static::_requestRowCacheGeneration();

        if (!isset(self::$_requestRowCache[$table]) || self::$_requestRowCache[$table]['generation'] !== $generation) {
            self::$_requestRowCache[$table] = ['generation' => $generation, 'rows' => []];
        } elseif (count(self::$_requestRowCache[$table]['rows']) >= static::$requestRowCacheLimit) {
            return;
        }

        self::$_requestRowCache[$table]['rows'][$key] = is_array($record) ? $record : null;
    }

    /**
     * Drop this class's table from the per-request row cache
     */
    public static function clearRequestRowCache()
    {
        unset(self::$_requestRowCache[static::$tableName]);
    }

    /**
     * Seed the per-request row cache with full rows of this class's table
     * (as returned by SELECT *), keyed by ID, and remember IDs looked for but
     * not found, so later getByID() calls for any of them make no query.
     *
     * @param array $rows full table rows
     * @param array $missingIds IDs that were looked up and do not exist
     */
    public static function primeRequestRowCache(array $rows, array $missingIds = [])
    {
        foreach ($rows as $row) {
            if (isset($row['ID'])) {
                static::_storeRequestCachedRow('ID:'.$row['ID'], $row);
            }
        }

        foreach ($missingIds as $id) {
            static::_storeRequestCachedRow('ID:'.$id, null);
        }
    }

    /**
     * Load relationships for a whole list of records in a few queries
     * instead of one or more per record.
     *
     * The results land exactly where each record's own lazy load would put
     * them, so reading `$Record->Relationship` afterwards behaves as before
     * (same rows, same order, same read-authorization checks), minus the
     * queries:
     *
     * - one-one (on the related ID) and context-parent: the related rows are
     *   loaded with one `ID IN (...)` query per class and seeded into the
     *   per-request row cache; each record still instantiates its own
     *   related record on access, through the usual read checks
     * - one-many, context-children and many-many: one query per
     *   relationship for all records, split per record and stored on it
     *
     * Relationship kinds or shapes not listed (callable conditions, `link`,
     * one-one on a field other than ID, handle) are left to load lazily.
     *
     * @param ActiveRecord[] $records
     * @param string ...$relationships
     */
    public static function prefetchRelated(array $records, ...$relationships)
    {
        $groups = [];

        foreach ($records as $Record) {
            if ($Record instanceof self && $Record->_isPhantom !== true) {
                $groups[$Record::class][] = $Record;
            }
        }

        foreach ($groups as $className => $groupRecords) {
            foreach ($relationships as $relationship) {
                if ($className::_relationshipExists($relationship)) {
                    $className::_prefetchRelationship($groupRecords, $relationship);
                }
            }
        }
    }

    protected static function _prefetchRelationship(array $records, $relationship)
    {
        $rel = static::getStackedConfig('relationships', $relationship);

        // only records that haven't loaded it yet
        $records = array_values(array_filter($records, fn ($Record) => !array_key_exists($relationship, $Record->_relatedObjects)));

        if ($records === [] || is_callable($rel['conditions'] ?? null)) {
            return;
        }

        switch ($rel['type']) {
            case 'one-one':
                if (static::_isOptionSet($rel['link'] ?? null) || static::_isOptionSet($rel['conditions'] ?? null) || static::_isOptionSet($rel['order'] ?? null) || $rel['foreign'] !== 'ID') {
                    return;
                }

                $rel['class']::_prefetchRowsByID(array_map(fn ($Record) => $Record->_getFieldValue($rel['local']), $records));
                return;

            case 'context-parent':
                $idsByClass = [];

                foreach ($records as $Record) {
                    if (($className = $Record->_getFieldValue($rel['classField'])) && class_exists($className) && is_subclass_of($className, self::class)) {
                        $idsByClass[$className::$tableName]['class'] = $className;
                        $idsByClass[$className::$tableName]['ids'][] = $Record->_getFieldValue($rel['local']);
                    }
                }

                foreach ($idsByClass as $table) {
                    $table['class']::_prefetchRowsByID($table['ids']);
                }
                return;

            case 'one-many':
            case 'context-children':
                if (isset($rel['indexField']) && is_string($rel['indexField']) && !$rel['class']::_fieldExists($rel['indexField'])) {
                    $rel['indexField'] = false;
                }

                $values = array_values(array_unique(array_filter(array_map(fn ($Record) => $Record->_getFieldValue($rel['local']), $records), fn ($value) => $value !== null && $value !== '')));

                if ($rel['type'] === 'one-many') {
                    $foreign = $rel['foreign'];
                    $conditions = $rel['conditions'];
                } else {
                    $foreign = 'ContextID';
                    $conditions = array_merge($rel['conditions'], ['ContextClass' => $rel['contextClass']]);
                }

                $conditions[$foreign] = ['values' => $values];
                $related = $values !== [] ? $rel['class']::getAllByWhere($conditions, ['order' => $rel['order']]) : [];

                $byValue = [];
                foreach ($related as $Related) {
                    $key = (string) $Related->_getFieldValue($foreign);

                    if ($rel['indexField']) {
                        $byValue[$key][$Related->_getFieldValue($rel['indexField'])] = $Related;
                    } else {
                        $byValue[$key][] = $Related;
                    }
                }

                foreach ($records as $Record) {
                    $Record->_relatedObjects[$relationship] = $byValue[(string) $Record->_getFieldValue($rel['local'])] ?? [];
                }

                static::_linkFieldToRelationship($rel['local'], $relationship);
                return;

            case 'many-many':
                if (isset($rel['indexField']) && is_string($rel['indexField']) && !$rel['class']::_fieldExists($rel['indexField'])) {
                    $rel['indexField'] = false;
                }

                $values = array_values(array_unique(array_filter(array_map(fn ($Record) => (int) $Record->_getFieldValue($rel['local']), $records), fn ($value) => $value > 0)));

                if ($values === []) {
                    $rows = [];
                } else {
                    try {
                        $rows = DB::allRecords(
                            'SELECT Related.*, Link.`%5$s` AS `_prefetchKey` FROM `%1$s` Link JOIN `%2$s` Related ON (Related.`%3$s` = Link.%4$s) WHERE Link.`%5$s` IN (%6$s) AND %7$s %8$s',
                            [
                                $rel['linkClass']::$tableName
                                ,$rel['class']::$tableName
                                ,$rel['foreign']
                                ,$rel['linkForeign']
                                ,$rel['linkLocal']
                                ,implode(',', $values)
                                ,$rel['conditions'] ? implode(' AND ', $rel['conditions']) : '1'
                                // same ORDER BY (or none) as each record's own query
                                ,static::_isOptionSet($rel['order'] ?? null) ? ' ORDER BY '.implode(',', static::_mapFieldOrder($rel['order'])) : ''
                            ]
                        );
                    } catch (TableNotFoundException) {
                        $rows = [];
                    }
                }

                $rowsByValue = [];
                foreach ($rows as $row) {
                    $key = $row['_prefetchKey'];
                    unset($row['_prefetchKey']);

                    if ($rel['indexField']) {
                        $rowsByValue[$key][$row[$rel['class']::_cn($rel['indexField'])]] = $row;
                    } else {
                        $rowsByValue[$key][] = $row;
                    }
                }

                foreach ($records as $Record) {
                    $Record->_relatedObjects[$relationship] = $rel['class']::instantiateRecords($rowsByValue[(int) $Record->_getFieldValue($rel['local'])] ?? []);
                }

                static::_linkFieldToRelationship($rel['local'], $relationship);
                return;
        }
    }

    /**
     * Whether a relationship option holds a value (not null, false, '' or [])
     */
    protected static function _isOptionSet($value)
    {
        return !in_array($value, [null, false, '', []], true);
    }

    /**
     * Load rows of this class's table by ID into the per-request row cache,
     * skipping IDs it already holds
     */
    protected static function _prefetchRowsByID(array $ids)
    {
        $ids = array_values(array_unique(array_filter(array_map(intval(...), $ids), fn ($id) => $id > 0)));
        $ids = array_values(array_filter($ids, fn ($id) => !static::_hasRequestCachedRow('ID:'.$id)));

        // take what the shared record cache already holds
        if (static::$useCache && $ids !== []) {
            $cachedRows = [];

            foreach ($ids as $i => $id) {
                if (($cacheKey = static::getRecordCacheKey('ID', $id)) && is_array($row = Cache::fetch($cacheKey))) {
                    $cachedRows[] = $row;
                    unset($ids[$i]);
                }
            }

            static::primeRequestRowCache($cachedRows);
            $ids = array_values($ids);
        }

        if ($ids === []) {
            return;
        }

        try {
            $rows = DB::allRecords('SELECT * FROM `%s` WHERE `%s` IN (%s)', [
                static::$tableName,
                static::_cn('ID'),
                implode(',', $ids)
            ]);
        } catch (TableNotFoundException) {
            return;
        }

        $found = [];
        foreach ($rows as $row) {
            $found[$row['ID']] = true;

            if (static::$useCache && ($cacheKey = static::getRecordCacheKey('ID', $row['ID']))) {
                Cache::store($cacheKey, $row, static::$cacheTtl);
            }
        }

        static::primeRequestRowCache($rows, array_filter($ids, fn ($id) => !isset($found[$id])));
    }

    public static function getByWhere($conditions, $options = [])
    {
        $record = static::getRecordByWhere($conditions, $options);

        return static::instantiateRecord($record);
    }

    public static function getRecordByWhere($conditions, $options = [])
    {
        if (!is_array($conditions)) {
            $conditions = [$conditions];
        }

        $options = array_merge([
            'order' => false
        ], $options);

        // initialize conditions and order
        $conditions = static::_mapConditions($conditions);
        $order = $options['order'] ? static::_mapFieldOrder($options['order']) : [];

        try {
            return DB::oneRecord(
                'SELECT * FROM `%s` WHERE (%s) %s LIMIT 1',
                [
                    static::$tableName
                    , implode(') AND (', $conditions)
                    , $order ? 'ORDER BY '.implode(',', $order) : ''
                ]
            );
        } catch (TableNotFoundException) {
            return null;
        }
    }

    public static function getByQuery($query, $params = [])
    {
        return static::instantiateRecord(DB::oneRecord($query, $params));
    }

    public static function getAllByClass($className = false, $options = [])
    {
        return static::getAllByField('Class', $className ? $className : static::class, $options);
    }

    public static function getAllByContextObject(ActiveRecord $Record, $options = [])
    {
        return static::getAllByContext($Record->getRootClass(), $Record->ID, $options);
    }

    public static function getAllByContext($contextClass, $contextID, $options = [])
    {
        $options = array_merge([
            'conditions' => []
        ], $options);

        $options['conditions']['ContextClass'] = $contextClass;
        $options['conditions']['ContextID'] = $contextID;

        return static::instantiateRecords(static::getAllRecordsByWhere($options['conditions'], $options));
    }

    public static function getAllByField($field, $value, $options = [])
    {
        return static::getAllByWhere([$field => $value], $options);
    }

    public static function getAllByWhere($conditions = [], $options = [])
    {
        return static::instantiateRecords(static::getAllRecordsByWhere($conditions, $options));
    }

    public static function getAllRecordsByWhere($conditions = [], $options = [])
    {
        $options = array_merge([
            'indexField' => false
            ,'order' => false
            ,'limit' => false
            ,'offset' => 0
            ,'calcFoundRows' => false
            ,'joinRelated' => false
            ,'extraColumns' => false
            ,'having' => false
        ], $options);


        // handle joining related tables
        $tableAlias = static::getTableAlias();
        $join = '';
        if ($options['joinRelated']) {
            if (is_string($options['joinRelated'])) {
                $options['joinRelated'] = [$options['joinRelated']];
            }

            // prefix any conditions

            foreach ($options['joinRelated'] as $relationship) {
                if (!$rel = static::getStackedConfig('relationships', $relationship)) {
                    die("joinRelated specifies a relationship that does not exist: $relationship");
                }

                switch ($rel['type']) {
                    case 'one-one':
                        $join .= sprintf(' JOIN `%1$s` AS `%2$s` ON(`%2$s`.`%3$s` = `%4$s`.`%5$s`)', $rel['class']::$tableName, $rel['class']::getTableAlias(), $rel['foreign'], $tableAlias, $rel['local']);
                        break;
                    default:
                        die("getAllRecordsByWhere does not support relationship type $rel[type]");
                }
            }
        }

        // initialize conditions
        if ($conditions) {
            if (is_string($conditions)) {
                $conditions = [$conditions];
            }

            $conditions = static::_mapConditions($conditions);
        }

        // build query
        $query  = 'SELECT %1$s `%3$s`.*';

        if (!empty($options['extraColumns'])) {
            if (is_array($options['extraColumns'])) {
                foreach ($options['extraColumns'] as $key => $value) {
                    $query .= ', '.$value.' AS '.$key;
                }
            } else {
                $query .= ', '.$options['extraColumns'];
            }
        }
        $query .= ' FROM `%2$s` AS `%3$s` %4$s';
        $query .= ' WHERE (%5$s)';

        if (!empty($options['having'])) {
            $query .= ' HAVING ('.(is_array($options['having']) ? implode(') AND (', static::_mapConditions($options['having'])) : $options['having']).')';
        }

        $params = [
            $options['calcFoundRows'] ? 'SQL_CALC_FOUND_ROWS' : ''
            , static::$tableName
            , $tableAlias
            , $join
            , $conditions ? implode(') AND (', $conditions) : '1'
        ];



        if ($options['order']) {
            $query .= ' ORDER BY '.implode(',', static::_mapFieldOrder($options['order']));
        }

        if ($options['limit']) {
            $query .= sprintf(' LIMIT %u,%u', $options['offset'], $options['limit']);
        }

        try {
            if ($options['indexField']) {
                return DB::table(static::_cn($options['indexField']), $query, $params);
            }
            return DB::allRecords($query, $params);
        } catch (TableNotFoundException) {
            return [];
        }
    }

    public static function getAll($options = [])
    {
        return static::instantiateRecords(static::getAllRecords($options));
    }

    public static function getAllRecords($options = [])
    {
        $options = array_merge([
            'indexField' => false
            ,'order' => false
            ,'limit' => false
            ,'offset' => 0
        ], $options);

        $query = 'SELECT * FROM `%s`';
        $params = [
            static::$tableName
        ];

        if ($options['order']) {
            $query .= ' ORDER BY '.implode(',', static::_mapFieldOrder($options['order']));
        }

        if ($options['limit']) {
            $query .= sprintf(' LIMIT %u,%u', $options['offset'], $options['limit']);
        }

        try {
            if ($options['indexField']) {
                return DB::table(static::_cn($options['indexField']), $query, $params);
            }
            return DB::allRecords($query, $params);
        } catch (TableNotFoundException) {
            return [];
        }
    }

    public static function getAllByQuery($query, $params = [])
    {
        try {
            return static::instantiateRecords(DB::allRecords($query, $params));
        } catch (TableNotFoundException) {
            return [];
        }
    }

    public static function getTableByQuery($keyField, $query, $params = [])
    {
        try {
            return static::instantiateRecords(DB::table($keyField, $query, $params));
        } catch (TableNotFoundException) {
            return [];
        }
    }

    public static function getCount($conditions = [])
    {
        // initialize conditions
        if ($conditions) {
            if (is_string($conditions)) {
                $conditions = [$conditions];
            }

            $conditions = static::_mapConditions($conditions);
        }

        try {
            return intval(DB::oneValue('SELECT COUNT(*) FROM `%s` WHERE (%s)', [
                static::$tableName
                ,$conditions ? implode(') AND (', $conditions) : '1'
            ]));
        } catch (TableNotFoundException) {
            return 0;
        }
    }


    public static function instantiateRecord($record)
    {
        $className = static::_getRecordClass($record);
        return $record ? new $className($record) : null;
    }

    public static function instantiateRecords($records, $skipUnauthorized = true)
    {
        foreach ($records as &$record) {
            $className = static::_getRecordClass($record);

            try {
                $record = new $className($record);
            } catch (UserUnauthorizedException $e) {
                if ($skipUnauthorized) {
                    $record = null;
                } else {
                    throw $e;
                }
            }
        }

        return array_filter($records);
    }

    public static function getSqlSearchConditions($qualifier, $term)
    {
        $sqlSearchConditions = [
            'conditions' => []
            ,'points' => 1
            ,'joins' => []
            ,'qualifierFound' => false
        ];

        foreach (static::aggregateStackedConfig('searchConditions') as $condition) {
            if (!in_array($qualifier, $condition['qualifiers'])) {
                continue;
            }

            if (!$sqlSearchConditions['qualifierFound']) {
                $sqlSearchConditions['qualifierFound'] = true;
            }

            if (!empty($condition['join'])) {
                $joinConditions = $condition['join'];

                if (empty($joinConditions['aliasName'])) {
                    $joinConditions['aliasName'] = $joinConditions['className']::getTableAlias();
                }

                $sqlSearchConditions['joins'][] = 'JOIN `'.$joinConditions['className']::$tableName.'` '
                    .$joinConditions['aliasName']
                    .' ON ('
                    .$joinConditions['aliasName'].'.'.$joinConditions['foreignField']
                    .' = '
                    .static::getTableAlias().'.'.$joinConditions['localField']
                    .')';
            }

            $callback = empty($condition['callback']) ? false : $condition['callback'];
            $sqlCondition = empty($condition['sql']) ? false : sprintf($condition['sql'], DB::escape($term));

            if ($callback && !$sqlCondition) {
                if (is_string($callback)) {
                    $sqlCondition = static::$callback($term, $condition);
                } elseif (is_callable($callback)) {
                    $sqlCondition = call_user_func($callback, $term, $condition);
                }
            }

            if ($sqlCondition) {
                $sqlSearchConditions['conditions'][] = [
                    'condition' => is_array($sqlCondition) ? implode(' AND ', static::mapConditions($sqlCondition)) : $sqlCondition
                    ,'points' => $condition['points']
                    ,'qualifier' => $qualifier
                ];
            }
        }

        return $sqlSearchConditions;
    }

    // protected methods
    protected static function getIdSearchConditions($ids)
    {
        $ids = array_filter(array_map(intval(...), explode(',', (string) $ids)));

        if (count($ids)) {
            return sprintf('`%s`.ID IN (%s)', static::getTableAlias(), implode(', ', $ids));
        }
        return '0';
    }

    protected static function getClassSearchConditions($class)
    {
        foreach (static::getSubclasses() as $subClass) {
            if (stripos($subClass, (string) $class) !== false) {
                return ['Class' => $subClass];
            }
        }

        return false;
    }


    /**
     * Called after _defineFields to initialize and apply defaults to the fields property
     * Must be idempotent as it may be applied multiple times up the inheritence chain
     */
    protected static function _initFields($config)
    {
        $fields = [];

        // apply defaults to relationship definitions
        foreach ($config as $field => $options) {
            if (!$options) {
                continue;
            }

            if (is_string($field)) {
                $fields[$field] = static::_initField($field, is_array($options) ? $options : ['type' => $options]);
            } elseif (is_string($options)) {
                $field = $options;
                $fields[$field] = static::_initField($field);
            }
        }

        return $fields;
    }

    protected static function _initField($field, $options = [])
    {
        $options = array_merge([
            'type' => null
            ,'length' => null
            ,'primary' => null
            ,'unique' => null
            ,'autoincrement' => null
            ,'notnull' => array_key_exists('default', $options) && $options['default'] === null ? false : true
            ,'unsigned' => null
            ,'default' => null
            ,'values' => null
        ], static::$fieldDefaults, ['columnName' => $field], $options);

        if ($field == 'Class') {
            // apply Class enum values
            $options['values'] = static::getSubClasses();
        }

        if (!isset($options['blankisnull']) && empty($options['notnull'])) {
            $options['blankisnull'] = true;
        }

        if ($options['autoincrement']) {
            $options['primary'] = true;
        }

        if (empty($options['label'])) {
            $rootClass = static::getRootClass() ?: static::class;
            $options['label'] = Inflector::labelIdentifier($field == 'ID' ? $rootClass::$singularNoun.' ID' : $field);
        }

        if ($options['type'] == 'decimal') {
            if (empty($options['length'])) {
                $options['length'] = '10,0';
            } elseif (is_int($options['length']) || ctype_digit($options['length'])) {
                $options['length'] .= ',0';
            }
        }

        return $options;
    }

    protected static function _linkFieldToRelationship($field, $relationship)
    {
        $fieldOptions = &static::getFieldOptions($field);
        $fieldOptions['relationships'][$relationship] = true;
    }


    /**
     * Called after _defineRelationships to initialize and apply defaults to the relationships property
     * Must be idempotent as it may be applied multiple times up the inheritence chain
     */
    protected static function _initRelationships($relationships)
    {
        // apply defaults to relationship definitions
        foreach ($relationships as $relationship => &$options) {
            $options = static::_initRelationship($relationship, $options);
        }

        return $relationships;
    }

    public static function getDefaultForeignRelationshipName()
    {
        $className = static::getRootClass();
        $slashPosition = strrpos((string) $className, '\\');
        return $slashPosition === false ? $className : substr((string) $className, $slashPosition + 1);
    }

    public static function getDefaultForeignIdentifierColumnName()
    {
        return static::getDefaultForeignRelationshipName().'ID';
    }

    protected static function _initRelationship($relationship, $options)
    {
        if (is_string($options)) {
            $options = [
                'type' => 'one-one'
                ,'class' => $options
            ];
        }

        if (!is_string($relationship) || !is_array($options)) {
            die('Relationship must be specified as a name => options pair');
        }

        // apply defaults
        $options['name'] = $relationship;

        if (empty($options['type'])) {
            $options['type'] = 'one-one';
        }

        if ($options['type'] == 'one-one') {
            if (!empty($options['link'])) {
                if (is_string($options['link'])) {
                    $options['link'] = [$options['link']];
                }
            } else {
                if (empty($options['local'])) {
                    $options['local'] = $relationship.'ID';
                }

                if (empty($options['foreign'])) {
                    $options['foreign'] = 'ID';
                }
            }

            if (!isset($options['conditions'])) {
                $options['conditions'] = [];
            }

            if (!isset($options['order'])) {
                $options['order'] = false;
            }
        } elseif ($options['type'] == 'one-many') {
            if (empty($options['local'])) {
                $options['local'] = 'ID';
            }

            if (empty($options['foreign'])) {
                $options['foreign'] = static::getDefaultForeignIdentifierColumnName();
            }

            if (!isset($options['indexField'])) {
                $options['indexField'] = false;
            }

            if (!isset($options['conditions'])) {
                $options['conditions'] = [];
            } elseif (is_string($options['conditions'])) {
                $options['conditions'] = [$options['conditions']];
            }

            if (!isset($options['order'])) {
                $options['order'] = false;
            }
        } elseif ($options['type'] == 'context-children') {
            if (empty($options['local'])) {
                $options['local'] = 'ID';
            }

            if (empty($options['contextClass'])) {
                $options['contextClass'] = static::getRootClass();
            }

            if (!isset($options['indexField'])) {
                $options['indexField'] = false;
            }

            if (!isset($options['conditions'])) {
                $options['conditions'] = [];
            }

            if (!isset($options['order'])) {
                $options['order'] = false;
            }
        } elseif ($options['type'] == 'context-child') {
            if (empty($options['local'])) {
                $options['local'] = 'ID';
            }

            if (empty($options['contextClass'])) {
                $options['contextClass'] = static::getRootClass();
            }

            if (!isset($options['indexField'])) {
                $options['indexField'] = false;
            }

            if (!isset($options['conditions'])) {
                $options['conditions'] = [];
            }

            if (!isset($options['order'])) {
                $options['order'] = ['ID' => 'DESC'];
            }
        } elseif ($options['type'] == 'context-parent') {
            if (empty($options['local'])) {
                $options['local'] = 'ContextID';
            }

            if (empty($options['foreign'])) {
                $options['foreign'] = 'ID';
            }

            if (empty($options['classField'])) {
                $options['classField'] = 'ContextClass';
            }
        } elseif ($options['type'] == 'handle') {
            if (empty($options['local'])) {
                $options['local'] = 'Handle';
            }

            if (empty($options['class'])) {
                $options['class'] = 'GlobalHandle';
            }
        } elseif ($options['type'] == 'many-many') {
            if (empty($options['class'])) {
                die('required many-many option "class" missing');
            }

            if (empty($options['linkClass'])) {
                die('required many-many option "linkClass" missing');
            }

            if (empty($options['linkLocal'])) {
                $options['linkLocal'] = static::getDefaultForeignIdentifierColumnName();
            }

            if (empty($options['relationshipForeign'])) {
                $options['relationshipForeign'] = static::getDefaultForeignRelationshipName();
            }

            if (empty($options['linkForeign'])) {
                $options['linkForeign'] = $options['class']::getDefaultForeignIdentifierColumnName();
            }

            if (empty($options['relationshipForeign'])) {
                $options['relationshipForeign'] = $options['class']::getDefaultForeignRelationshipName();
            }

            if (empty($options['local'])) {
                $options['local'] = 'ID';
            }

            if (empty($options['foreign'])) {
                $options['foreign'] = 'ID';
            }

            if (!isset($options['indexField'])) {
                $options['indexField'] = false;
            }

            if (!isset($options['conditions'])) {
                $options['conditions'] = [];
            }

            if (!isset($options['order'])) {
                $options['order'] = false;
            }
        }

        return $options;
    }

    protected static function _initDynamicFields($config)
    {
        $dynamicFields = [];

        // apply defaults to relationship definitions
        foreach ($config as $field => $options) {
            if (!$options) {
                continue;
            }

            if (is_string($field)) {
                $dynamicFields[$field] = static::_initDynamicField($field, is_array($options) ? $options : ['relationship' => $options]);
            } elseif (is_string($options)) {
                $field = $options;
                $dynamicFields[$field] = static::_initDynamicField($field);
            }
        }

        return $dynamicFields;
    }

    protected static function _initDynamicField($field, $options = [])
    {
        if (empty($options['label'])) {
            $options['label'] = Inflector::labelIdentifier($field);
        }

        if (empty($options['method']) && empty($options['relationship'])) {
            $options['relationship'] = $field;
        }

        return $options;
    }

    public function getDynamicFieldValue($field, $stringsOnly = false)
    {
        $options = static::getStackedConfig('dynamicFields', $field);
        $method = $options['method'];
        $getter = $options['getter'];

        if ($method && is_string($method) && method_exists($this, $method)) {
            $value = $this->$method($stringsOnly, $options, $field);
        } elseif ($method && is_callable($method)) {
            $value = call_user_func($method, $this, $stringsOnly, $options, $field);
        } elseif ($getter && is_string($getter) && method_exists($this, $getter)) {
            $value = $this->$getter();
        } elseif ($getter && is_callable($getter)) {
            $value = call_user_func($getter);
        } elseif (!empty($options['relationship']) && static::_relationshipExists($options['relationship'])) {
            $value = $this->_getRelationshipValue($options['relationship']);
        } else {
            $value = null;
        }

        if ($stringsOnly && !is_string($value)) {
            if (is_array($value)) {
                $strings = [];
                foreach ($value as $key => $attr) {
                    $strings[] = is_string($key) ? "$key=$attr" : $attr;
                }
                $value = implode(',', $strings);
            } else {
                $value = (string)$value;
            }
        }

        return $value;
    }

    protected static function _initValidators($config)
    {
        $validators = [];

        // apply defaults to relationship definitions
        foreach ($config as $validator => $options) {
            if (!$options) {
                continue;
            }

            if (is_string($validator)) {
                $validators[$validator] = static::_initValidator($validator, is_array($options) ? $options : ['validator' => $options]);
            } elseif (is_string($options)) {
                $validator = $options;
                $validators[$validator] = static::_initValidator($validator);
            }
        }

        return $validators;
    }

    protected static function _initValidator($validator, $options = [])
    {
        if (empty($options['field']) && (empty($options['validator']) || !is_callable($options['validator']))) {
            $options['field'] = $validator;
        }

        return $options;
    }


    /**
     * Returns class name for instantiating given record
     * @param array $record record
     * @return string class name
     */
    protected static function _getRecordClass($record)
    {
        if (!empty($record['Class'])) {
            return $record['Class'];
        }

        return static::class;
    }

    protected static function _fieldExists($field)
    {
        $fields = static::getStackedConfig('fields');
        return array_key_exists($field, $fields);
    }

    public static function fieldExists($field)
    {
        return static::_fieldExists($field);
    }


    protected static function _relationshipExists($relationship)
    {
        $relationships = static::getStackedConfig('relationships');
        return array_key_exists($relationship, $relationships);
    }

    public static function relationshipExists($relationship)
    {
        return static::_relationshipExists($relationship);
    }


    public static function getClassFields()
    {
        return static::getStackedConfig('fields');
    }

    public static function &getFieldOptions($field, $optionKey = false)
    {
        $fieldOptions = &static::getStackedConfig('fields', $field);

        if ($optionKey) {
            return $fieldOptions[$optionKey];
        }
        return $fieldOptions;
    }

    /**
     * Returns columnName for given field
     * @param string $field name of field
     * @return string column name
     */
    public static function getColumnName($field)
    {
        if (!static::_fieldExists($field)) {
            throw new Exception('getColumnName called on nonexisting column: '.static::class.'->'.$field);
        }

        return static::getFieldOptions($field, 'columnName');
    }

    /**
     * Shorthand alias for _getColumnName
     * @param string $field name of field
     * @return string column name
     */
    protected static function _cn($field)
    {
        return static::getColumnName($field);
    }


    /**
     * Retrieves given field's value
     * @param string $field Name of field
     * @return mixed value
     */
    protected function _getFieldValue($field, $useDefault = true)
    {
        $fieldOptions = static::getFieldOptions($field);

        if (isset($this->_record[$fieldOptions['columnName']])) {
            $value = $this->_record[$fieldOptions['columnName']];

            // apply type-dependent transformations
            switch ($fieldOptions['type']) {
                case 'datetime':
                case 'timestamp':
                    if (!isset($this->_convertedValues[$field])) {
                        if ($fieldOptions['type'] == 'timestamp') {
                            static $timestampSuffix;

                            if ($timestampSuffix === null) {
                                $timestampSuffix = static::getDatabaseOffsetTimezone();
                                if (!$timestampSuffix) {
                                    $timestampSuffix = '';
                                }
                            }

                            $value .= $timestampSuffix;
                        }
                        $this->_convertedValues[$field] = $value && $value != '0000-00-00 00:00:00' ? strtotime((string) $value) : null;
                    }
                    return $this->_convertedValues[$field];
                case 'json':
                    if (!isset($this->_convertedValues[$field])) {
                        $this->_convertedValues[$field] = is_string($value) ? json_decode($value, true) : $value;
                    }
                    return $this->_convertedValues[$field];
                case 'serialized':
                    if (!isset($this->_convertedValues[$field])) {
                        $this->_convertedValues[$field] = is_string($value) ? unserialize($value) : $value;
                    }
                    return $this->_convertedValues[$field];
                case 'set':
                case 'list':
                    if (!isset($this->_convertedValues[$field])) {
                        $delim = empty($fieldOptions['delimiter']) ? ',' : $fieldOptions['delimiter'];
                        $this->_convertedValues[$field] = array_filter(preg_split('/\s*'.$delim.'\s*/', $value));
                    }
                    return $this->_convertedValues[$field];

                case 'boolean':
                    if (!isset($this->_convertedValues[$field])) {
                        $this->_convertedValues[$field] = (bool)$value;
                    }
                    return $this->_convertedValues[$field];

                case 'float':
                case 'double':
                case 'decimal':
                    if (!isset($this->_convertedValues[$field])) {
                        $this->_convertedValues[$field] = (float)$value;
                    }
                    return $this->_convertedValues[$field];

                case 'year':
                case 'int':
                case 'uint':
                case 'integer':
                case 'tinyint':
                case 'smallint':
                case 'mediumint':
                case 'bigint':
                    if (!isset($this->_convertedValues[$field])) {
                        $this->_convertedValues[$field] = (int)$value;
                    }
                    return $this->_convertedValues[$field];

                default:
                    return $value;
            }
        } elseif (
            $useDefault
            && isset($fieldOptions['default'])
            && (
                $fieldOptions['notnull']
                || !array_key_exists($fieldOptions['columnName'], $this->_record)
            )
        ) {
            // return default
            return $fieldOptions['default'];
        } else {
            switch ($fieldOptions['type']) {
                case 'set':
                case 'list':
                    return [];
                default:
                    return null;
            }
        }
    }

    /**
     * Sets given field's value
     * @param string $field Name of field
     * @param mixed $value New value
     * @return mixed value
     */
    protected function _setFieldValue($field, $value)
    {
        // ignore overwriting meta fields
        if (in_array($field, ['Created','CreatorID']) && $this->_getFieldValue($field, false)) {
            return false;
        }

        if (!static::_fieldExists($field)) {
            // set relationship
            if (static::_relationshipExists($field)) {
                return $this->_setRelationshipValue($field, $value);
            }
            return false;
        }

        if (!$this->userCanWriteField($field)) {
            throw new Exception("Access denied for current user to write field '$field'");
        }

        $fieldOptions = static::getFieldOptions($field);
        $originalValue = $this->_getFieldValue($field);

        // no overriding autoincrements
        if ($fieldOptions['autoincrement']) {
            return false;
        }

        // pre-process value
        $forceDirty = false;
        switch ($fieldOptions['type']) {
            case 'enum':
            case 'clob':
            case 'string':
                if (empty($fieldOptions['notnull']) && !empty($fieldOptions['blankisnull']) && ($value === '' || $value === null)) {
                    $value = null;
                    break;
                }
                // normalize encoding to ASCII
                $value = @mb_convert_encoding($value, 'UTF-8', 'auto');
                // remove any remaining non-printable characters
                //$value = preg_replace('/[^[:print:][:space:]]/', '', $value);
                break;

            case 'boolean':
                $this->_convertedValues[$field] = (bool)$value;
                $value = $this->_convertedValues[$field] ? '1' : '0';

                // no break
            case 'float':
            case 'double':
            case 'decimal':
                if (is_string($value)) {
                    $value = preg_replace('/(.)-/', '$1', (string) preg_replace('/[^\-\d.]/', '', $value));
                }
                if (!$fieldOptions['notnull'] && ($value === '' || $value === null)) {
                    $this->_convertedValues[$field] = $value = null;
                } else {
                    $value = (float)$value;
                    $this->_convertedValues[$field] = $value;

                    if ($fieldOptions['type'] == 'decimal') {
                        [$precision, $decimals] = explode(',', $fieldOptions['length']);
                        $value = number_format($value, $decimals, '.', '');
                    } else {
                        $value = (string)$value;
                    }
                }
                break;

            case 'json':
                $this->_convertedValues[$field] = $value;
                $value = json_encode($value);
                break;

            case 'year':
            case 'int':
            case 'uint':
            case 'integer':
            case 'tinyint':
            case 'smallint':
            case 'mediumint':
            case 'bigint':
                if (!$fieldOptions['notnull'] && ($value === '' || $value === null)) {
                    $this->_convertedValues[$field] = $value = null;
                } else {
                    $value = (int)$value;
                    $this->_convertedValues[$field] = $value;
                    $value = (string)$value;
                }
                break;

            case 'datetime':
            case 'timestamp':
                if (!$value) {
                    $value = null;
                } elseif (is_numeric($value)) {
                    static $offsetTimezone;

                    // when MySQL only supports offset-based timezones, use same offset timezone to render dates without transition-awareness
                    if ($offsetTimezone === null) {
                        if (version_compare(PHP_VERSION, '5.6.0') >= 0) {
                            $offsetTimezone = static::getDatabaseOffsetTimezone();

                            if ($offsetTimezone) {
                                $offsetTimezone = new DateTimeZone($offsetTimezone);
                            }
                        } else {
                            // PHP <5.6 has various DateTime/DateTimeZone issues, so don't even bother trying to correct issues
                            $offsetTimezone = false;
                        }
                    }

                    if ($offsetTimezone) {
                        $dateTime = new DateTime();
                        $dateTime->setTimestamp($value);
                        $dateTime->setTimezone($offsetTimezone);
                        $value = $dateTime->format('Y-m-d H:i:s');
                    } else {
                        $value = date('Y-m-d H:i:s', $value);
                    }
                } elseif (is_string($value)) {
                    // trim any extra crap, or leave as-is if it doesn't fit the pattern
                    $value = preg_replace('/^(\d{4})\D?(\d{2})\D?(\d{2})T?(\d{2})\D?(\d{2})\D?(\d{2})/', '$1-$2-$3 $4:$5:$6', $value);
                }
                unset($this->_convertedValues[$field]);
                break;

            case 'date':
                if (is_numeric($value)) {
                    $value = date('Y-m-d', $value);
                } elseif (is_string($value)) {
                    // trim time and any extra crap, or leave as-is if it doesn't fit the pattern
                    $value = preg_replace('/^(\d{4})\D?(\d{2})\D?(\d{2}).*/', '$1-$2-$3', $value);
                } elseif (is_array($value) && count(array_filter($value))) {
                    // collapse array date to string
                    $value = sprintf(
                        '%04u-%02u-%02u',
                        is_numeric($value['yyyy']) ? $value['yyyy'] : 0,
                        is_numeric($value['mm']) ? $value['mm'] : 0,
                        is_numeric($value['dd']) ? $value['dd'] : 0
                    );
                } else {
                    $value = null;
                }
                break;

                // these types are converted to strings from another PHP type on save
            case 'serialized':
                $this->_convertedValues[$field] = $value;
                $value = serialize($value);
                break;
            case 'set':
            case 'list':
                if (!is_array($value)) {
                    $delim = empty($fieldOptions['delimiter']) ? ',' : $fieldOptions['delimiter'];
                    $value = array_filter(preg_split('/\s*'.$delim.'\s*/', (string) $value));
                }
                $this->_convertedValues[$field] = $value;
                $forceDirty = true;
                break;

        }

        $columnName = static::_cn($field);

        if ($forceDirty || !array_key_exists($columnName, $this->_record) || $this->_record[$columnName] !== $value) {
            $this->_record[$columnName] = $value;

            if (!$this->isPhantom) {
                if (array_key_exists($field, $this->_originalValues) && $this->_originalValues[$field] === $this->_getFieldValue($field)) { // the value was reverted back to it's original value
                    unset($this->_originalValues[$field]);
                } else {
                    $this->_originalValues[$field] = $originalValue;
                }
            }

            // unset invalidated relationships
            if (!empty($fieldOptions['relationships'])) {
                foreach ($fieldOptions['relationships'] as $relationship => $isCached) {
                    if ($isCached) {
                        unset($this->_relatedObjects[$relationship]);
                    }
                }
            }
        }

        // set record dirty if there are still dirty fields remaining
        $this->_isDirty = !empty($this->_originalValues) || $forceDirty || $this->isPhantom;

        return $this->_isDirty;
    }

    /**
     * Retrieves given relationships' value
     * @param string $relationship Name of relationship
     * @return mixed value
     */
    protected function _getRelationshipValue($relationship)
    {
        if (!isset($this->_relatedObjects[$relationship])) {
            $rel = static::getStackedConfig('relationships', $relationship);

            if ($rel['type'] == 'one-one') {
                if (!empty($rel['link'])) {
                    $conditions = is_callable($rel['conditions']) ? call_user_func($rel['conditions'], $this, $relationship, $rel) : $rel['conditions'];

                    if (is_callable($rel['link'])) {
                        $conditions = array_merge($conditions, call_user_func($rel['link'], $this, $rel) ?: []);
                    } else {
                        foreach ($rel['link'] as $linkLocal => $linkForeign) {
                            $conditions[$linkForeign] = $this->_getFieldValue(is_string($linkLocal) ? $linkLocal : $linkForeign);
                        }
                    }

                    if (count($conditions) > 0) {
                        $this->_relatedObjects[$relationship] = $rel['class']::getByWhere($conditions, [
                            'order' => $rel['order']
                        ]);
                    } else {
                        $this->_relatedObjects[$relationship] = null;
                    }
                } elseif ($value = $this->_getFieldValue($rel['local'])) {
                    $conditions = is_callable($rel['conditions']) ? call_user_func($rel['conditions'], $this, $relationship, $rel, $value) : $rel['conditions'];

                    if (!empty($conditions) || !empty($rel['order'])) {
                        $conditions[$rel['foreign']] = $value;

                        $this->_relatedObjects[$relationship] = $rel['class']::getByWhere($conditions, [
                            'order' => $rel['order']
                        ]);
                    } else {
                        // use cachable single-field lookup
                        $this->_relatedObjects[$relationship] = $rel['class']::getByField($rel['foreign'], $value);
                    }

                    // hook relationship for invalidation
                    static::_linkFieldToRelationship($rel['local'], $relationship);
                } else {
                    $this->_relatedObjects[$relationship] = null;
                }
            } elseif ($rel['type'] == 'one-many') {
                if (!empty($rel['indexField']) && !$rel['class']::_fieldExists($rel['indexField'])) {
                    $rel['indexField'] = false;
                }

                $this->_relatedObjects[$relationship] = $rel['class']::getAllByWhere(
                    array_merge(
                        is_callable($rel['conditions']) ? call_user_func($rel['conditions'], $this, $relationship, $rel) : $rel['conditions'],
                        [
                            $rel['foreign'] => $this->_getFieldValue($rel['local'])
                        ]
                    ),
                    [
                        'indexField' => $rel['indexField']
                        ,'order' => $rel['order']
                        ,'conditions' => $rel['conditions']
                    ]
                );


                // hook relationship for invalidation
                static::_linkFieldToRelationship($rel['local'], $relationship);
            } elseif ($rel['type'] == 'context-children') {
                if (!empty($rel['indexField']) && !$rel['class']::_fieldExists($rel['indexField'])) {
                    $rel['indexField'] = false;
                }

                $conditions = array_merge(is_callable($rel['conditions']) ? call_user_func($rel['conditions'], $this, $relationship, $rel) : $rel['conditions'], [
                    'ContextClass' => $rel['contextClass']
                    ,'ContextID' => $this->_getFieldValue($rel['local'])
                ]);

                $this->_relatedObjects[$relationship] = $rel['class']::getAllByWhere(
                    $conditions,
                    [
                        'indexField' => $rel['indexField']
                        ,'order' => $rel['order']
                    ]
                );

                // hook relationship for invalidation
                static::_linkFieldToRelationship($rel['local'], $relationship);
            } elseif ($rel['type'] == 'context-child') {
                $conditions = array_merge(is_callable($rel['conditions']) ? call_user_func($rel['conditions'], $this, $relationship, $rel) : $rel['conditions'], [
                    'ContextClass' => $rel['contextClass']
                    ,'ContextID' => $this->_getFieldValue($rel['local'])
                ]);

                $this->_relatedObjects[$relationship] = $rel['class']::getByWhere(
                    $conditions,
                    [
                        'order' => $rel['order']
                    ]
                );
            } elseif ($rel['type'] == 'context-parent') {
                $className = $this->_getFieldValue($rel['classField']);
                $this->_relatedObjects[$relationship] = $className ? $className::getByID($this->_getFieldValue($rel['local'])) : null;

                // hook both relationships for invalidation
                static::_linkFieldToRelationship($rel['classField'], $relationship);
                static::_linkFieldToRelationship($rel['local'], $relationship);
            } elseif ($rel['type'] == 'handle') {
                if ($handle = $this->_getFieldValue($rel['local'])) {
                    $this->_relatedObjects[$relationship] = $rel['class']::getByHandle($handle);

                    // hook relationship for invalidation
                    static::_linkFieldToRelationship($rel['local'], $relationship);
                } else {
                    $this->_relatedObjects[$relationship] = null;
                }
            } elseif ($rel['type'] == 'many-many') {
                if (!empty($rel['indexField']) && !$rel['class']::_fieldExists($rel['indexField'])) {
                    $rel['indexField'] = false;
                }

                $conditions = is_callable($rel['conditions']) ? call_user_func($rel['conditions'], $this, $relationship, $rel) : $rel['conditions'];

                $query = 'SELECT Related.* FROM `%s` Link JOIN `%s` Related ON (Related.`%s` = Link.%s) WHERE Link.`%s` = %u AND %s %s';
                $params = [
                    $rel['linkClass']::$tableName
                    ,$rel['class']::$tableName
                    ,$rel['foreign']
                    ,$rel['linkForeign']
                    ,$rel['linkLocal']
                    ,$this->_getFieldValue($rel['local'])
                    ,$conditions ? implode(' AND ', $conditions) : '1'
                    ,empty($rel['order']) ? '' : ' ORDER BY ' . implode(',', static::_mapFieldOrder($rel['order']))
                ];

                if ($rel['indexField']) {
                    $this->_relatedObjects[$relationship] = $rel['class']::getTableByQuery($rel['class']::_cn($rel['indexField']), $query, $params);
                } else {
                    $this->_relatedObjects[$relationship] = $rel['class']::getAllByQuery($query, $params);
                }

                // hook relationship for invalidation
                static::_linkFieldToRelationship($rel['local'], $relationship);
            }
        }

        return $this->_relatedObjects[$relationship];
    }


    protected function _setRelationshipValue($relationship, $value)
    {
        $rel = static::getStackedConfig('relationships', $relationship);

        if ($rel['type'] ==  'one-one') {
            if ($value !== null && !is_a($value, self::class)) {
                return false;
            }

            if ($rel['local'] != 'ID') {
                $this->_setFieldValue($rel['local'], $value instanceof \ActiveRecord ? $value->getValue($rel['foreign']) : null);
            }
        } elseif ($rel['type'] ==  'context-parent') {
            if ($value !== null && !is_a($value, self::class)) {
                return false;
            }

            if (!$value instanceof \ActiveRecord) {
                // set Class and ID
                $this->_setFieldValue($rel['classField'], null);
                $this->_setFieldValue($rel['local'], null);
            } else {
                // set Class and ID
                $this->_setFieldValue($rel['classField'], $value->getRootClass());
                $this->_setFieldValue($rel['local'], $value->_getFieldValue($rel['foreign']));
            }
        } elseif ($rel['type'] == 'one-many' && is_array($value)) {
            $set = [];

            foreach ($value as $related) {
                if (!$related) {
                    continue;
                }
                if (!is_a($related, self::class)) {
                    continue;
                }
                $related->_setFieldValue($rel['foreign'], $this->_getFieldValue($rel['local']));
                $set[] = $related;
            }

            // so any invalid values are removed
            $value = $set;
            $this->_isDirty = true;
        } elseif ($rel['type'] ==  'handle') {
            if ($value !== null && !is_a($value, self::class)) {
                return false;
            }

            $this->_setFieldValue($rel['local'], $value instanceof \ActiveRecord ? $value->Handle : null);
        } elseif ($rel['type'] == 'context-children') {
            $set = [];

            if (!is_array($value)) {
                $value = empty($value) ? [] : [$value];
            }
            foreach ($value as $related) {
                if (!$related) {
                    continue;
                }
                if (!is_a($related, self::class)) {
                    continue;
                }
                $related->Context = $this;
                $set[] = $related;
            }

            $value = $set;
            $this->_isDirty = true;

        } elseif ($rel['type'] == 'many-many') {
            $set = [];

            if (!is_array($value)) {
                $value = empty($value) ? [] : [$value];
            }

            foreach ($value as $related) {
                if (empty($related)) {
                    continue;
                }
                if (!is_a($related, self::class)) {
                    continue;
                }
                if ($related->isA($rel['class'])) {
                    if ($existing = $rel['linkClass']::getByWhere([$rel['linkLocal'] => $this->getValue($rel['local']), $rel['linkForeign'] => $related->getValue($rel['foreign'])])) {
                        $set[] = $existing;
                    } else {
                        $set[] = $rel['linkClass']::create([
                            $rel['relationshipLocal'] => $this,
                            $rel['relationshipForeign'] => $related
                        ]);
                    }
                } elseif ($related->isA($rel['linkClass'])) {
                    $set[] = $related;
                }
            }

            $value = $set;
            $this->_isDirty = true;
        } else {
            return false;
        }

        $this->_relatedObjects[$relationship] = $value;
        $this->_isDirty = true;
        return null;
    }

    public function appendRelated($relationship, $values)
    {
        $rel = static::getStackedConfig('relationships', $relationship);

        if ($rel['type'] != 'one-many') {
            throw new Exception('Can only append to one-many relationship');
        }

        if (!is_array($values)) {
            $values = [$values];
        }

        foreach ($values as $relatedObject) {
            if (!$relatedObject) {
                continue;
            }
            if (!is_a($relatedObject, self::class)) {
                continue;
            }
            $relatedObject->_setFieldValue($rel['foreign'], $this->_getFieldValue($rel['local']));
            $this->_relatedObjects[$relationship][] = $relatedObject;
            $this->_isDirty = true;
        }
    }

    protected function _prepareRecordValues()
    {
        $record = [];

        foreach (static::getStackedConfig('fields') as $field => $options) {
            $columnName = static::_cn($field);

            if (array_key_exists($columnName, $this->_record)) {
                $value = $this->_record[$columnName];

                if ($value === '' && !empty($options['blankisnull'])) {
                    $value = null;
                }
            } elseif (isset($options['default'])) {
                $value = $options['default'];
            } else {
                continue;
            }

            if ($value === null && !empty($options['notnull']) && isset($options['default'])) {
                $value = $options['default'];
            }

            if (($options['type'] == 'date') && ($value == '0000-00-00') && !empty($options['blankisnull'])) {
                $value = null;
            }
            if ($options['type'] == 'timestamp' || $options['type'] == 'datetime') {
                if (is_numeric($value)) {
                    $value = date('Y-m-d H:i:s', $value);
                } elseif ($value == '0000-00-00 00:00:00') {
                    $value = null;
                }
            }

            if (($options['type'] == 'serialized') && !is_string($value)) {
                $value = serialize($value);
            }

            if (($options['type'] == 'list') && is_array($value)) {
                $delim = empty($options['delimiter']) ? ',' : $options['delimiter'];
                $value = implode($delim, $value);
            }

            $record[$field] = $value;
        }

        return $record;
    }

    protected static function _mapValuesToSet($recordValues)
    {
        $set = [];

        foreach ($recordValues as $field => $value) {
            $fieldConfig = static::getFieldOptions($field);

            if ($value === null) {
                $set[] = sprintf('`%s` = NULL', $fieldConfig['columnName']);
            } elseif ($fieldConfig['type'] == 'timestamp' && $value == 'CURRENT_TIMESTAMP') {
                $set[] = sprintf('`%s` = CURRENT_TIMESTAMP', $fieldConfig['columnName']);
            } elseif ($fieldConfig['type'] == 'set' && is_array($value)) {
                $set[] = sprintf('`%s` = %s', $fieldConfig['columnName'], static::quoteValue(implode(',', $value)));
            } elseif ($fieldConfig['type'] == 'boolean') {
                $set[] = sprintf('`%s` = %u', $fieldConfig['columnName'], $value ? 1 : 0);
            } else {
                $set[] = sprintf('`%s` = %s', $fieldConfig['columnName'], static::quoteValue($value));
            }
        }

        return $set;
    }

    public static function mapFieldOrder($order)
    {
        return static::_mapFieldOrder($order);
    }

    protected static function _mapFieldOrder($order)
    {
        if (is_string($order)) {
            return [$order];
        }
        if (is_array($order)) {
            $r = [];
            foreach ($order as $key => $value) {
                if (is_string($key)) {
                    $columnName = static::_cn($key);
                    $direction = strtoupper((string) $value) === 'DESC' ? 'DESC' : 'ASC';
                } else {
                    $columnName = static::_cn($value);
                    $direction = 'ASC';
                }

                $r[] = sprintf('`%s` %s', $columnName, $direction);
            }
            return $r;
        }
        return null;
    }

    public static function mapConditions($conditions, $useTableAliases = false)
    {
        return static::_mapConditions($conditions, $useTableAliases);
    }

    protected static function _mapConditions($conditions, $useTableAliases = false)
    {
        foreach ($conditions as $field => &$condition) {
            if (is_string($field)) {
                $fieldOptions = static::getFieldOptions($field);
                $columnName = '`'.static::_cn($field, $useTableAliases).'`';

                if ($useTableAliases) {
                    if (!is_string($useTableAliases)) {
                        $useTableAliases = static::getTableAlias();
                    }

                    $columnName = '`'.$useTableAliases.'`.'.$columnName;
                }

                if ($condition === null || ($condition == '' && !empty($fieldOptions['blankisnull']))) {
                    $condition = sprintf('%s IS NULL', $columnName);
                } elseif (is_array($condition)) {
                    if (isset($condition['operator']) && $condition['operator'] == 'BETWEEN') {
                        $condition = sprintf(
                            '%s BETWEEN %s AND %s',
                            $columnName,
                            static::quoteValue($condition['min']),
                            static::quoteValue($condition['max'])
                        );
                    } else {
                        $isArray = isset($condition['values']) && is_array($condition['values']);

                        $operator = empty($condition['operator'])
                            ? ($isArray ? 'IN' : '=')
                            : ($condition['operator']);

                        if ($isArray && $operator != 'IN' && $operator != 'NOT IN') {
                            throw new Exception('operator not compatible with array of values');
                        }

                        if ($isArray && !count($condition['values'])) {
                            $condition = $operator == 'IN' ? 'FALSE' : 'TRUE';
                        } else {
                            $value = $isArray
                                ? static::quoteValue($condition['values'])
                                : static::quoteValue($condition['value']);

                            $condition = "$columnName $operator $value";
                        }
                    }
                } else {
                    $condition = sprintf('%s = %s', $columnName, static::quoteValue($condition));
                }
            }
        }

        return $conditions;
    }

    protected static function quoteValue($value)
    {
        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        if (is_array($value)) {
            return '('.implode(',', array_map(self::quoteValue(...), $value)).')';
        }

        return '"'.DB::escape($value).'"';
    }


    public static function getNoun($count = 1)
    {
        return ($count == 1) ? static::$singularNoun : static::$pluralNoun;
    }

    public static function getRootClass($boundingParentClass = self::class)
    {
        if (static::$rootClass) {
            return static::$rootClass;
        }

        // detect root class by crawling up the inheritence tree until an ActiveRecord parent is found
        $class = static::class;
        while ($parentClass = get_parent_class($class)) {
            if ($parentClass == $boundingParentClass) {
                return $class;
            }

            $class = $parentClass;
        }
    }

    public static function getDefaultClass()
    {
        if (static::$defaultClass) {
            return static::$defaultClass;
        }

        return static::getRootClass();
    }

    public static function getSubClasses()
    {
        if (static::$subClasses) {
            return static::$subClasses;
        }

        return array_unique([static::getRootClass(), static::class]);
    }

    // @deprecated
    public static function getStaticRootClass($boundingParentClass = self::class)
    {
        return static::getRootClass($boundingParentClass);
    }

    // @deprecated
    public static function getStaticDefaultClass()
    {
        return static::getDefaultClass();
    }

    // @deprecated
    public static function getStaticSubClasses()
    {
        return static::getSubClasses();
    }

    public static function sorterExists($name)
    {
        $sorters = static::getStackedConfig('sorters');
        return array_key_exists($name, $sorters);
    }

    public static function &getSorter($name)
    {
        return static::getStackedConfig('sorters', $name);
    }

    protected static function _invalidateRecordCaches($recordID)
    {
        if (!static::$useCache) {
            return;
        }

        // clear mapped caches
        $cacheMapKey = sprintf('ar/%s/m/%s', static::$tableName, $recordID);
        $cacheMap = Cache::fetch($cacheMapKey);

        if (is_array($cacheMap)) {
            foreach ($cacheMap as $cacheKey) {
                Cache::delete($cacheKey);
            }
            Cache::delete($cacheMapKey);
        }
    }

    public static function mapDependentCacheKey($recordID, $cacheKey)
    {
        $cacheMapKey = sprintf('ar/%s/m/%s', static::$tableName, $recordID);
        $cacheMap = Cache::fetch($cacheMapKey);

        if (is_array($cacheMap)) {
            if (!in_array($cacheKey, $cacheMap)) {
                $cacheMap[] = $cacheKey;
            }
        } else {
            $cacheMap = [$cacheKey];
        }

        Cache::store($cacheMapKey, $cacheMap);
    }

    public static function getTableAlias()
    {
        return str_replace('\\', '_', static::getRootClass());
    }

    protected static function getUserFromEnvironment()
    {
        if ($_SESSION !== [] && !empty($_SESSION['User'])) {
            return $_SESSION['User'];
        }

        return null;
    }

    /*
    *   Handles adding related fields to the query via $dynamicFields.
    *   Accepts dot-separated string value of relationship (RelationshipName.RelationshipName) or an array of relationships to loop through
    *   @params boolean Return only strings
    *   @params array Options
    */
    public function getRelatedData($stringsOnly = false, array $options = [])
    {
        $relationships = $options['relationship'];
        $value = null;

        if (is_string($relationships)) {
            $relationships = explode('.', $relationships);
        }

        $relatedObject = $this->getValue(array_shift($relationships));

        while (is_object($relatedObject) && $relName = array_shift($relationships)) {
            $relatedObject = $relatedObject->getValue($relName);
        }

        if ($relatedObject && is_object($relatedObject)) {
            $value = $relatedObject->getValue($options['field']);
        }

        if ($stringsOnly && !is_string($value)) {
            if (is_array($value)) {
                $strings = [];
                foreach ($value as $key => $attr) {
                    $strings[] = is_string($key) ? "$key=$attr" : $attr;
                }
                $value = implode(',', $strings);
            } else {
                $value = (string)$value;
            }
        }

        return $value;
    }

    /**
     * Get the currently configured database timezone
     */
    public static function getDatabaseTimezone()
    {
        static $mysqlStaticTimezone;

        if ($mysqlStaticTimezone === null) {
            // emergence/php-core knows the zone it set the connection to, and
            // can answer from cache without connecting
            $mysqlStaticTimezone = method_exists(DB::class, 'getTimezone')
                ? DB::getTimezone()
                : DB::oneValue('SELECT @@SESSION.time_zone');
        }

        return $mysqlStaticTimezone;
    }

    /**
     * If the database is currently configured with a UTC-offset timezone, return it
     */
    public static function getDatabaseOffsetTimezone()
    {
        static $mysqlStaticTimezoneOffset;

        if ($mysqlStaticTimezoneOffset === null) {
            $mysqlStaticTimezoneOffset = static::getDatabaseTimezone();
            if (!preg_match('/^-?\d+:\d+$/', (string) $mysqlStaticTimezoneOffset)) {
                $mysqlStaticTimezoneOffset = false;
            }
        }

        return $mysqlStaticTimezoneOffset;
    }
}
