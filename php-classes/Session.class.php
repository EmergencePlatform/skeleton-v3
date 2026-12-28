<?php

class Session extends ActiveRecord
{
    // Session configurables
    public static $cookieName;
    public static $cookieDomain;
    public static $cookiePath = '/';
    public static $cookieSecure = false;
    public static $cookieExpires = false;
    public static $cookieSameSite = 'Lax';
    public static $timeout = 3600;
    public static $pruneMargin = 604800; // 7 days, on top of the longest a session can stay idle

    // support subclassing
    public static $rootClass = self::class;
    public static $defaultClass = self::class;
    public static $subClasses = [self::class];

    // ActiveRecord configuration
    public static $tableName = 'sessions';
    public static $singularNoun = 'session';
    public static $pluralNoun = 'sessions';

    public static $fields = [
        'ContextClass' => null,
        'ContextID' => null,
        'Handle' => [
            'unique' => true,
            'description' => 'The session token that can be used to authenticate requests'
        ],
        'LastRequest' => [
            'type' => 'timestamp',
            'default' => null,
            'description' => 'Timestamp of last requested authenticated by session'
        ],
        'LastIP' => [
            'type' => 'uint',
            'default' => null,
            'description' => 'Long integer IP that made last request'
        ],
        'CreatorID' => null
    ];


    // Session
    public static function __classLoaded()
    {
        parent::__classLoaded();

        // generate cookie name
        if (!static::$cookieName) {
            static::$cookieName = 's_'.Site::getConfig('handle');
        }

        // auto-detect cookie domain by trimming leading www. from current hostname
        if (!static::$cookieDomain && !empty($_SERVER['HTTP_HOST'])) {
            static::$cookieDomain = preg_replace('/^www\.([^.]+\.[^.]+)$/i', '$1', $_SERVER['HTTP_HOST']);
            static::$cookieDomain = preg_replace('/^([^:]+):\d+$/i', '$1', static::$cookieDomain);
        }
    }

    public static function getFromRequest($create = true)
    {
        $clientIp = Emergence\Site\Client::getAddress();

        $sessionData = [
            'LastIP' => $clientIp ? ip2long($clientIp) : null
            ,'LastRequest' => time()
        ];

        $Session = null;

        // try to load from authorization header
        if (
            !empty($_SERVER['HTTP_AUTHORIZATION'])
            && str_starts_with($_SERVER['HTTP_AUTHORIZATION'], 'Token ')
            && ($Session = static::getByHandle(substr($_SERVER['HTTP_AUTHORIZATION'], 6)))
        ) {
            $Session = static::updateSession($Session, $sessionData);
        }

        // try to load from POST data
        if (
            !$Session
            && !empty($_POST['_session'])
            && ($Session = static::getByHandle($_POST['_session']))
        ) {
            $Session = static::updateSession($Session, $sessionData);
        }

        if (
            !$Session
            && !empty($_POST[static::$cookieName])
            && ($Session = static::getByHandle($_POST[static::$cookieName]))
        ) {
            $Session = static::updateSession($Session, $sessionData);

            Emergence\Logger::general_warning('Deprecated use of cookieName via POST');
        }

        // try to load from GET data
        if (
            !$Session
            && !empty($_GET['_session'])
            && ($Session = static::getByHandle($_GET['_session']))
        ) {
            $Session = static::updateSession($Session, $sessionData);
        }

        if (
            !$Session
            && !empty($_GET[static::$cookieName])
            && ($Session = static::getByHandle($_GET[static::$cookieName]))
        ) {
            $Session = static::updateSession($Session, $sessionData);

            Emergence\Logger::general_warning('Deprecated use of cookieName via GET');
        }

        // try to load from cookie data
        if (
            !$Session
            && !empty($_COOKIE[static::$cookieName])
            && ($Session = static::getByHandle($_COOKIE[static::$cookieName]))
        ) {
            $Session = static::updateSession($Session, $sessionData);
        }
        // return found or create new session
        if ($Session) {
            // session found
            return $Session;
        }


        // return found or create new session
        if ($create) {
            // create an UNSAVED session: anonymous guests (crawlers included)
            // get a valid in-memory session object so nothing null-fatals, but
            // no DB row (or cookie) is written until the session actually
            // persists — i.e. on authentication. Historically every anonymous
            // request wrote a row, and with GC unmaintained the table grew
            // without bound (a legacy e-commerce cart-holding relic).
            return static::create($sessionData, false);
        }

        // no session available
        return false;
    }

    public static function updateSession(Session $Session, $sessionData)
    {
        // check timestamp
        if (static::$timeout && $Session->LastRequest < (time() - static::$timeout)) {
            $Session->terminate();

            return false;
        }

        // update session
        $Session->setFields($sessionData);
        $Session->save();

        return $Session;
    }

    /**
     * Unix time before which an idle session can no longer be resumed, or null
     * when sessions have no end.
     *
     * $timeout is what updateSession() enforces. A site that turns it off keeps
     * a session usable for as long as the browser keeps the cookie, which is
     * renewed on every request.
     */
    public static function getStaleCutoff(): ?int
    {
        $idleLimit = (int)(static::$timeout ? static::$timeout : static::$cookieExpires);

        return $idleLimit > 0 ? time() - $idleLimit - static::$pruneMargin : null;
    }

    /**
     * Delete sessions idle since before getStaleCutoff(), never the current one.
     *
     * LastRequest has no index, so stale rows are found with plain reads that
     * walk the primary key, and deleted by ID in small batches: one big DELETE
     * would lock every row it scans, live sessions included.
     *
     * @return array{deleted: int, complete: bool} complete is false when $timeLimit (seconds) ran out first
     */
    public static function pruneStale(int $batchSize = 1000, int $timeLimit = 120): array
    {
        $deleted = 0;
        $cutoff = static::getStaleCutoff();

        if ($cutoff === null) {
            return ['deleted' => 0, 'complete' => true];
        }

        $deadline = time() + $timeLimit;
        $currentId = isset($GLOBALS['Session']) ? (int)$GLOBALS['Session']->ID : 0;
        $staleCondition = sprintf('COALESCE(LastRequest, Created) < FROM_UNIXTIME(%u) AND ID != %u', $cutoff, $currentId);
        $lastId = 0;

        do {
            $ids = array_map(intval(...), DB::allValues(
                'ID',
                'SELECT ID FROM `%s` WHERE ID > %u AND %s ORDER BY ID LIMIT %u',
                [static::$tableName, $lastId, $staleCondition, $batchSize]
            ));

            if ($ids === []) {
                break;
            }

            // the condition is repeated in case a session was used since the read
            DB::nonQuery(
                'DELETE FROM `%s` WHERE ID IN (%s) AND %s',
                [static::$tableName, implode(',', $ids), $staleCondition]
            );

            $deleted += DB::affectedRows();
            $lastId = end($ids);

            if (time() >= $deadline) {
                return ['deleted' => $deleted, 'complete' => count($ids) < $batchSize];
            }
        } while (count($ids) === $batchSize);

        return ['deleted' => $deleted, 'complete' => true];
    }

    public function save($deep = true)
    {
        // set handle
        if (!$this->Handle) {
            $this->Handle = HandleBehavior::generateRandomHandle($this);
        }

        // call parent
        parent::save($deep);

        // set cookie
        if (!headers_sent()) {
            $cookie = sprintf('Set-Cookie: %s=%s', static::$cookieName, $this->Handle);
            $cookie .= sprintf('; Path=%s', static::$cookiePath);

            if (static::$cookieExpires) {
                $cookie .= sprintf('; Expires=%s', date('D, d M Y H:i:s \G\M\T', time() + static::$cookieExpires));
            }

            if (static::$cookieDomain) {
                $cookie .= sprintf('; Domain=%s', static::$cookieDomain);
            }

            if (static::$cookieSameSite) {
                $cookie .= sprintf('; SameSite=%s', static::$cookieSameSite);
            }

            if (static::$cookieSecure) {
                $cookie .= '; Secure';
            }

            header($cookie);
        }
    }

    public function changeClass($className = false, $fieldValues = false, $autoSave = true)
    {
        $Record = parent::changeClass($className, $fieldValues, $autoSave);

        // an anonymous session is created unsaved (see getFromRequest); when it
        // becomes an authenticated UserSession it must persist so the login
        // sticks — parent::changeClass skips saving a phantom.
        if ($autoSave && $Record->isPhantom && $Record instanceof UserSession && (int)$Record->PersonID !== 0) {
            $Record->save();
        }

        return $Record;
    }

    public function terminate()
    {
        setcookie(static::$cookieName, '', ['expires' => time() - 3600]);
        unset($_COOKIE[static::$cookieName]);

        $this->destroy();
    }
}
