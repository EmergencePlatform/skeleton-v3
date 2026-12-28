<?php

namespace Emergence\Site;

use DateTimeImmutable;
use Site;

class Storage
{
    /**
     * Per-bucket filesystem configs consumed by getFilesystem(), keyed by
     * bucket id, in the shape accepted by
     * \Emergence\Storage\FilesystemFactory::createFromConfig():
     *
     *     Storage::$filesystemConfigs['media'] = [
     *         'driver' => 'gcs',
     *         'bucket' => 'my-site-media',
     *     ];
     *
     * Sites can populate this from php-config (this class's .config.php /
     * .config.d) or equivalently via the 'storage' site config passed to
     * Site::initialize():
     *
     *     'storage' => ['filesystems' => ['media' => [...]]]
     *
     * Any bucket without a config gets the legacy local filesystem rooted
     * at getLocalStorageRoot()/{bucketId}.
     */
    public static $filesystemConfigs = [];

    protected static $filesystems;

    /**
     * Get the root path for all local storage
     *
     * @return string $localRootStoragePath
     */
    public static function getLocalStorageRoot()
    {
        $siteStorageConfig = Site::getConfig('storage');

        if ($siteStorageConfig && !empty($siteStorageConfig['local_root'])) {
            return $siteStorageConfig['local_root'];
        }

        return Site::$rootPath.'/site-data';
    }

    /**
     * Get the filesystem config declared for the given bucket id, or null
     *
     * @param string $bucketId
     *
     * @return array|null
     */
    public static function getFilesystemConfig($bucketId)
    {
        if (isset(static::$filesystemConfigs[$bucketId])) {
            return static::$filesystemConfigs[$bucketId];
        }

        $siteStorageConfig = Site::getConfig('storage');

        return $siteStorageConfig['filesystems'][$bucketId] ?? null;
    }

    /**
     * Whether the given bucket id is backed by remote storage rather than
     * a directly-accessible local filesystem path
     *
     * @param string $bucketId
     *
     * @return bool
     */
    public static function isRemote($bucketId)
    {
        $config = static::getFilesystemConfig($bucketId);

        return $config !== null && ($config['driver'] ?? 'local') !== 'local';
    }

    /**
     * Register filesystem for given bucket id
     *
     * @param string $bucketId
     * @param mixed $fs a Flysystem filesystem (FilesystemOperator with
     *                  emergence/php-core on Flysystem 3, FilesystemInterface
     *                  before)
     */
    public static function registerFilesystem($bucketId, $fs)
    {
        static::$filesystems[$bucketId] = $fs;
    }

    /**
     * Get registered or configured filesystem for given bucket id, falling
     * back to default local storage
     *
     * @param string $bucketId
     *
     * @return mixed a Flysystem filesystem (see registerFilesystem())
     */
    public static function getFilesystem($bucketId)
    {
        if (empty(static::$filesystems[$bucketId])) {
            $config = static::getFilesystemConfig($bucketId);

            // build from declared config via emergence/php-core's factory
            // when available (class_exists keeps this a soft dependency so
            // sites without a declared config never need the factory)
            $factoryClass = \Emergence\Storage\FilesystemFactory::class;

            if ($config !== null && class_exists($factoryClass)) {
                static::$filesystems[$bucketId] = call_user_func(
                    [$factoryClass, 'createFromConfig'],
                    array_merge(
                        ['root' => static::getLocalStorageRoot().'/'.$bucketId],
                        $config
                    )
                );
            } else {
                static::$filesystems[$bucketId] = static::createLocalFilesystem(static::getLocalStorageRoot().'/'.$bucketId);
            }
        }

        return static::$filesystems[$bucketId];
    }

    /**
     * Get a short-lived signed URL that reads one object in the given
     * bucket without other credentials, or null when the bucket's storage
     * cannot sign (local storage, or a signing failure such as missing
     * signBlob permission for the runtime identity)
     *
     * The URL supports HTTP range requests, so a consumer such as ffmpeg
     * reads only the byte ranges it needs. It is a bearer credential for
     * the object until it expires: never log it.
     *
     * @param string $bucketId
     * @param string $path bucket-relative object path
     * @param int $ttl seconds until the URL expires
     * @param array<string,mixed> $signingOptions options for Google Cloud
     *     Storage's StorageObject::signedUrl(), such as responseType and
     *     responseDisposition to set headers on the response
     *
     * @return string|null
     */
    public static function getTemporaryUrl($bucketId, $path, $ttl = 60, array $signingOptions = [])
    {
        if (!static::isRemote($bucketId)) {
            return null;
        }

        $fs = static::getFilesystem($bucketId);

        try {
            if (static::isFlysystem3($fs)) {
                $url = $fs->temporaryUrl(
                    $path,
                    new DateTimeImmutable('+'.(int) $ttl.' seconds'),
                    ['gcp_signing_options' => $signingOptions]
                );
            } else {
                // Flysystem 1 (emergence/php-core before its Flysystem 3 move)
                $adapter = method_exists($fs, 'getAdapter') ? $fs->getAdapter() : null;

                if (!$adapter || !method_exists($adapter, 'getTemporaryUrl')) {
                    return null;
                }

                $url = $adapter->getTemporaryUrl($path, time() + (int) $ttl, $signingOptions);
            }
        } catch (\Exception $e) {
            \Emergence\Logger::getLogger()->warning('Could not sign a URL for {bucketId} storage: {exceptionClass}: {exceptionMessage}', [
                'bucketId' => $bucketId,
                'exceptionClass' => $e::class,
                'exceptionMessage' => $e->getMessage()
            ]);

            return null;
        }

        return is_string($url) && $url !== '' ? $url : null;
    }

    // Flysystem operations for storage code, the same on Flysystem 3
    // (emergence/php-core after its Flysystem 3 move) and Flysystem 1
    // (before it). The Flysystem 1 branches can go once every site runs a
    // php-core on Flysystem 3.

    /**
     * Whether $fs is a Flysystem 3 filesystem
     *
     * @param mixed $fs
     */
    public static function isFlysystem3($fs)
    {
        return is_a($fs, 'League\\Flysystem\\FilesystemOperator');
    }

    /**
     * A local-disk filesystem rooted at $root
     *
     * @param string $root
     *
     * @return mixed
     */
    public static function createLocalFilesystem($root)
    {
        if (method_exists(\Emergence\Storage\FilesystemFactory::class, 'createLocal')) {
            return \Emergence\Storage\FilesystemFactory::createLocal($root);
        }

        // Flysystem 1: named as strings, since the classes are gone in 3
        $filesystemClass = implode('\\', ['League', 'Flysystem', 'Filesystem']);
        $adapterClass = implode('\\', ['League', 'Flysystem', 'Adapter', 'Local']);

        return new $filesystemClass(new $adapterClass($root));
    }

    /**
     * Whether a file exists at $path
     *
     * @param mixed $fs
     * @param string $path
     */
    public static function fileExists($fs, $path)
    {
        return static::isFlysystem3($fs) ? $fs->fileExists($path) : (bool) $fs->has($path);
    }

    /**
     * A file's contents, or null when it does not exist. One storage call
     * on Flysystem 3 when the file is there.
     *
     * @param mixed $fs
     * @param string $path
     *
     * @return string|null
     */
    public static function read($fs, $path)
    {
        if (static::isFlysystem3($fs) && class_exists(\Emergence\Storage\StorageReader::class)) {
            return \Emergence\Storage\StorageReader::readIfExists($fs, $path);
        }

        try {
            $data = $fs->read($path);
        } catch (\Exception $e) {
            if (!static::isNotFound($e)) {
                throw $e;
            }

            return null;
        }

        return is_string($data) ? $data : null;
    }

    /**
     * A read stream on a file, or null when it does not exist
     *
     * @param mixed $fs
     * @param string $path
     *
     * @return resource|null
     */
    public static function readStream($fs, $path)
    {
        if (static::isFlysystem3($fs) && class_exists(\Emergence\Storage\StorageReader::class)) {
            return \Emergence\Storage\StorageReader::readStreamIfExists($fs, $path);
        }

        try {
            $stream = $fs->readStream($path);
        } catch (\Exception $e) {
            if (!static::isNotFound($e)) {
                throw $e;
            }

            return null;
        }

        return is_resource($stream) ? $stream : null;
    }

    /**
     * A file's size in bytes, or null when it does not exist
     *
     * @param mixed $fs
     * @param string $path
     *
     * @return int|null
     */
    public static function fileSize($fs, $path)
    {
        try {
            $size = static::isFlysystem3($fs) ? $fs->fileSize($path) : $fs->getSize($path);
        } catch (\Exception $e) {
            if (static::isNotFound($e) || !static::fileExists($fs, $path)) {
                return null;
            }

            throw $e;
        }

        return is_int($size) ? $size : null;
    }

    /**
     * Write a stream to $path, replacing any file there
     *
     * @param mixed $fs
     * @param string $path
     * @param resource $stream
     *
     * @return bool
     */
    public static function writeStream($fs, $path, $stream)
    {
        if (static::isFlysystem3($fs)) {
            // throws on failure
            $fs->writeStream($path, $stream);

            return true;
        }

        return (bool) $fs->putStream($path, $stream);
    }

    protected static function isNotFound(\Exception $e)
    {
        return is_a($e, 'League\\Flysystem\\FileNotFoundException');
    }
}
