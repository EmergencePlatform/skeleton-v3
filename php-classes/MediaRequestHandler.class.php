<?php

class MediaRequestHandler extends RecordsRequestHandler
{
    // RecordRequestHandler configuration
    public static $recordClass = 'Media';
    public static $accountLevelRead = false;
    public static $accountLevelComment = 'User';
    public static $accountLevelBrowse = 'Staff';
    public static $accountLevelWrite = 'Staff';
    public static $accountLevelAPI = false;
    public static $browseLimit = 100;
    public static $browseOrder = ['ID' => 'DESC'];

    // configurables
    public static $defaultPage = 'browse';
    public static $defaultThumbnailWidth = 100;
    public static $defaultThumbnailHeight = 100;
    public static $uploadFileFieldName = 'mediaFile';
    public static $responseMode = 'html';

    public static $searchConditions = [
        'Caption' => [
            'qualifiers' => ['any','caption']
            ,'points' => 2
            ,'sql' => 'Caption LIKE "%%%s%%"'
        ]
        ,'CaptionLike' => [
            'qualifiers' => ['caption-like']
            ,'points' => 2
            ,'sql' => 'Caption LIKE "%s"'
        ]
        ,'CaptionNot' => [
            'qualifiers' => ['caption-not']
            ,'points' => 2
            ,'sql' => 'Caption NOT LIKE "%%%s%%"'
        ]
        ,'CaptionNotLike' => [
            'qualifiers' => ['caption-not-like']
            ,'points' => 2
            ,'sql' => 'Caption NOT LIKE "%s"'
        ]
    ];

    public static function handleRequest()
    {
        // handle json response mode
        if (static::peekPath() == 'json') {
            static::$responseMode = static::shiftPath();
        }

        // handle action
        switch ($action = static::shiftPath()) {

            #    		case 'media':
            #			{
            #				return static::handleMediaRequest();
            #			}

            case 'upload':
                return static::handleUploadRequest();

            case 'open':
                $mediaID = static::shiftPath();
                return static::handleMediaRequest($mediaID);

            case 'download':
                $mediaID = static::shiftPath();
                $filename = urldecode((string) static::shiftPath());
                return static::handleDownloadRequest($mediaID, $filename);

            case 'info':
                $mediaID = static::shiftPath();
                return static::handleInfoRequest($mediaID);

            case 'caption':
                $mediaID = static::shiftPath();
                return static::handleCaptionRequest($mediaID);

            case 'delete':
                return static::handleDeleteRequest();

            case 'thumbnail':
                return static::handleThumbnailRequest();

            case 'manage':
                return MediaManagerRequestHandler::handleRequest();

            case false:
            case '':
            case 'browse':
                if ($_SERVER['REQUEST_METHOD'] == 'POST') {
                    return static::handleUploadRequest();
                }
                return static::handleBrowseRequest();

            default:
                if (ctype_digit((string) $action)) {
                    return static::handleMediaRequest($action);
                }
                return parent::handleRecordsRequest($action);
        }
    }


    public static function handleUploadRequest($options = [], $authenticationRequired = true)
    {
        global $Session;

        // require authentication
        if ($authenticationRequired) {
            $Session->requireAuthentication();
        }

        if ($_SERVER['REQUEST_METHOD'] == 'POST') {
            // init options
            $options = array_merge([
                'fieldName' => static::$uploadFileFieldName
            ], $options);


            // check upload
            if (empty($_FILES[$options['fieldName']])) {
                return static::throwError('You did not select a file to upload');
            }

            // handle upload errors
            if ($_FILES[$options['fieldName']]['error'] != UPLOAD_ERR_OK) {
                switch ($_FILES[$options['fieldName']]['error']) {
                    case UPLOAD_ERR_NO_FILE:
                        return static::throwError('You did not select a file to upload');

                    case UPLOAD_ERR_INI_SIZE:
                    case UPLOAD_ERR_FORM_SIZE:
                        return static::throwError('Your file exceeds the maximum upload size. Please try again with a smaller file.');

                    case UPLOAD_ERR_PARTIAL:
                        return static::throwError('Your file was only partially uploaded, please try again.');

                    default:
                        return static::throwError('There was an unknown problem while processing your upload, please try again.');
                }
            }

            // init caption
            if (!isset($options['Caption'])) {
                if (!empty($_REQUEST['Caption'])) {
                    $options['Caption'] = $_REQUEST['Caption'];
                } else {
                    $options['Caption'] = preg_replace('/\.[^.]+$/', '', $_FILES[$options['fieldName']]['name']);
                }
            }

            // create media
            try {
                $Media = Media::createFromUpload($_FILES[$options['fieldName']]['tmp_name'], $options);
            } catch (MediaTypeException) {
                return static::throwInvalidRequestError('The file you uploaded is not of a supported media format');
            }
        } elseif ($_SERVER['REQUEST_METHOD'] == 'PUT') {
            $put = fopen("php://input", "r"); // open input stream

            $tmp = tempnam("/tmp", "emr");  // use PHP to make a temporary file
            $fp = fopen($tmp, "w"); // open write stream to temp file

            // write
            while ($data = fread($put, 1024)) {
                fwrite($fp, $data);
            }

            // close handles
            fclose($fp);
            fclose($put);

            // create media
            try {
                $Media = Media::createFromFile($tmp, $options);
            } catch (MediaTypeException) {
                return static::throwInvalidRequestError('The file you uploaded is not of a supported media format');
            }
        } else {
            return static::respond('upload');
        }

        // assign tag
        if (!empty($_REQUEST['Tag']) && ($Tag = Tag::getByHandle($_REQUEST['Tag']))) {
            $Tag->assignItem('Media', $Media->ID);
        }

        // assign context
        if (!empty($_REQUEST['ContextClass']) && !empty($_REQUEST['ContextID'])) {
            if (!is_subclass_of($_REQUEST['ContextClass'], 'ActiveRecord')
                || !in_array($_REQUEST['ContextClass']::getStaticRootClass(), Media::$fields['ContextClass']['values'])
                || !is_numeric($_REQUEST['ContextID'])) {
                return static::throwError('Context is invalid');
            }
            if (!$Media->Context = $_REQUEST['ContextClass']::getByID($_REQUEST['ContextID'])) {
                return static::throwError('Context class not found');
            }
            $Media->save();
        }

        return static::respond('uploadComplete', [
            'success' => (bool)$Media
            ,'data' => $Media
            ,'TagID' => isset($Tag) ? $Tag->ID : null
        ]);
    }


    public static function handleMediaRequest($mediaID)
    {
        if (empty($mediaID) || !is_numeric($mediaID)) {
            static::throwError('Missing or invalid media_id');
        }

        // get media
        try {
            $Media = Media::getById($mediaID);
        } catch (UserUnauthorizedException) {
            return static::throwUnauthorizedError('You are not authorized to download this media');
        }

        if (!$Media) {
            static::throwNotFoundError('Media ID #%u was not found', $mediaID);
        }

        if (!static::checkReadAccess($Media)) {
            return static::throwUnauthorizedError();
        }

        if (static::$responseMode == 'json' || $_SERVER['HTTP_ACCEPT'] == 'application/json') {
            JSON::translateAndRespond([
                'success' => true
                ,'data' => $Media
            ]);
        } else {

            // determine variant
            if ($variant = static::shiftPath()) {
                if ($variant != 'original' && !$Media->isVariantAvailable($variant)) {
                    return static::throwNotFoundError('Requested variant is not available');
                }
            } else {
                $variant = 'original';
            }

            // send caching headers
            $expires = 60 * 60 * 24 * 365;
            header("Cache-Control: public, max-age=$expires");
            header('Expires: '.gmdate('D, d M Y H:i:s \G\M\T', time() + $expires));
            header('Pragma: public');

            // media are immutable for a given URL, so no need to actually check anything if the browser wants to revalidate its cache
            if (!empty($_SERVER['HTTP_IF_NONE_MATCH']) || !empty($_SERVER['HTTP_IF_MODIFIED_SINCE'])) {
                header('HTTP/1.0 304 Not Modified');
                exit();
            }

            // initialize response
            set_time_limit(0);
            $fs = Media::getFilesystem();
            $filePath = $Media->getStoragePath($variant);

            try {
                $size = $fs->getSize($filePath);
                $fp = $fs->readStream($filePath);
            } catch (\League\Flysystem\FileNotFoundException) {
                return static::throwNotFoundError('Media file could not be loaded');
            }

            if ($fp === false || $size === false) {
                return static::throwNotFoundError('Media file could not be loaded');
            }

            $length = $size;
            $start = 0;
            $end = $size - 1;

            // range requests need a seekable stream (local storage); remote
            // storage streams degrade to full-content responses
            $seekable = stream_get_meta_data($fp)['seekable'];

            header('Content-Type: '.$Media->getMIMEType($variant));
            header('ETag: media-'.$Media->ID.'-'.$variant);

            if ($seekable) {
                header('Accept-Ranges: bytes');
            }

            // interpret range requests
            if (!empty($_SERVER['HTTP_RANGE']) && $seekable) {
                $range = static::parseByteRange($_SERVER['HTTP_RANGE'], (int) $size);

                if ($range === false) {
                    header('HTTP/1.1 416 Requested Range Not Satisfiable');
                    header("Content-Range: bytes */$size");
                    exit();
                }

                // null: not a byte range we understand, so serve the full content
                if ($range !== null) {
                    [$start, $end] = $range;
                    $length = $end - $start + 1;

                    fseek($fp, $start);
                    header('HTTP/1.1 206 Partial Content');
                }
            }

            // finish response
            header("Content-Range: bytes $start-$end/$size");
            header("Content-Length: $length");

            $buffer = 1024 * 8;
            while (!feof($fp) && ($p = ftell($fp)) <= $end) {
                if ($p + $buffer > $end) {
                    $buffer = $end - $p + 1;
                }

                echo fread($fp, $buffer);
                flush();
            }

            fclose($fp);

            Site::finishRequest();
        }
    }

    /**
     * Resolve a `Range` request header against a file of $size bytes
     * (RFC 9110 section 14). Only a single byte range is supported.
     *
     * @return array{int, int}|false|null the first and last byte offsets
     *     (inclusive) to send; false when the range cannot be satisfied
     *     (answer 416); null when the header is not a byte range this
     *     handler understands and should be ignored (answer with the full
     *     content)
     */
    public static function parseByteRange(string $header, int $size): array|false|null
    {
        if (!preg_match('/^\s*bytes\s*=\s*(.*?)\s*$/i', $header, $matches)) {
            return null;
        }

        // multiple ranges would need a multipart/byteranges response
        if (str_contains($matches[1], ',')) {
            return false;
        }

        if (!preg_match('/^(\d*)-(\d*)$/', $matches[1], $matches) || $matches[1].$matches[2] === '') {
            return null;
        }

        [, $first, $last] = $matches;

        // suffix range (`bytes=-500`): the final N bytes
        if ($first === '') {
            $suffixLength = (int) $last;

            if ($suffixLength === 0 || $size === 0) {
                return false;
            }

            return [max(0, $size - $suffixLength), $size - 1];
        }

        $first = (int) $first;

        if ($first >= $size) {
            return false;
        }

        // open-ended range (`bytes=100-`) runs to the end of the file
        if ($last === '') {
            return [$first, $size - 1];
        }

        $last = (int) $last;

        // a last offset before the first makes the range invalid, not unsatisfiable
        if ($last < $first) {
            return null;
        }

        return [$first, min($last, $size - 1)];
    }

    public static function handleInfoRequest($mediaID)
    {
        if (empty($mediaID) || !is_numeric($mediaID)) {
            static::throwError('Missing or invalid mediaID');
        }

        // get media
        try {
            $Media = Media::getById($mediaID);
        } catch (UserUnauthorizedException) {
            return static::throwUnauthorizedError('You are not authorized to download this media');
        }

        if (!$Media) {
            static::throwNotFoundError('Media ID #%u was not found', $mediaID);
        }

        if (!static::checkReadAccess($Media)) {
            return static::throwUnauthorizedError();
        }

        return parent::handleRecordRequest($Media);
    }

    public static function handleDownloadRequest($media_id, $filename = false)
    {
        if (empty($media_id) || !is_numeric($media_id)) {
            static::throwError('Missing or invalid media_id');
        }

        // get media
        try {
            $Media = Media::getById($media_id);
        } catch (UserUnauthorizedException) {
            return static::throwUnauthorizedError('You are not authorized to download this media');
        }


        if (!$Media) {
            static::throwNotFoundError('Media ID #%u was not found', $media_id);
        }

        if (!static::checkReadAccess($Media)) {
            return static::throwUnauthorizedError();
        }

        // determine filename
        if (empty($filename)) {
            $filename = $Media->Caption ? $Media->Caption : sprintf('%s_%u', $Media->ContextClass, $Media->ContextID);
        }

        if (!str_contains((string) $filename, '.')) {
            // add extension
            $filename .= '.'.$Media->Extension;
        }

        $fs = Media::getFilesystem();
        $storagePath = $Media->getStoragePath();

        try {
            $size = $fs->getSize($storagePath);
            $stream = $fs->readStream($storagePath);
        } catch (\League\Flysystem\FileNotFoundException) {
            return static::throwNotFoundError('Media file could not be loaded');
        }

        if ($stream === false) {
            return static::throwNotFoundError('Media file could not be loaded');
        }

        header('Content-Type: '.$Media->MIMEType);
        header('Content-Disposition: attachment; filename="'.str_replace('"', '', $filename).'"');
        header('Content-Length: '.$size);

        fpassthru($stream);
        exit();
    }

    public static function handleCaptionRequest($media_id)
    {
        // require authentication
        $GLOBALS['Session']->requireAccountLevel('Staff');

        if (empty($media_id) || !is_numeric($media_id)) {
            static::throwError('Missing or invalid media_id');
        }

        // get media
        try {
            $Media = Media::getById($media_id);
        } catch (UserUnauthorizedException) {
            return static::throwUnauthorizedError('You are not authorized to download this media');
        }


        if (!$Media) {
            static::throwNotFoundError('Media ID #%u was not found', $media_id);
        }

        if ($_SERVER['REQUEST_METHOD'] == 'POST') {
            $Media->Caption = $_REQUEST['Caption'];
            $Media->save();

            return static::respond('mediaCaptioned', [
                'success' => true
                ,'data' => $Media
            ]);
        }

        return static::respond('mediaCaption', [
            'data' => $Media
        ]);
    }

    public static function handleDeleteRequest(ActiveRecord $Record)
    {
        // require authentication
        $GLOBALS['Session']->requireAccountLevel('Staff');

        if ($mediaID = static::peekPath()) {
            $mediaIDs = [$mediaID];
        } elseif (!empty($_REQUEST['mediaID'])) {
            $mediaIDs = [$_REQUEST['mediaID']];
        } elseif (is_array($_REQUEST['media'])) {
            $mediaIDs = $_REQUEST['media'];
        }

        $deleted = [];
        foreach ($mediaIDs as $mediaID) {
            if (!is_numeric($mediaID)) {
                static::throwError('Invalid mediaID');
            }

            // get media
            $Media = Media::getByID($mediaID);

            if (!$Media) {
                static::throwNotFoundError('Media ID #%u was not found', $mediaID);
            }

            if ($Media->destroy()) {
                $deleted[] = $Media;
            }
        }

        return static::respond('mediaDeleted', [
            'success' => true
            ,'data' => $deleted
        ]);
    }






    public static function handleThumbnailRequest(Media $Media = null)
    {
        // send caching headers
        $expires = 60 * 60 * 24 * 365;
        header("Cache-Control: public, max-age=$expires");
        header('Expires: '.gmdate('D, d M Y H:i:s \G\M\T', time() + $expires));
        header('Pragma: public');


        // thumbnails are immutable for a given URL, so no need to actually check anything if the browser wants to revalidate its cache
        if (!empty($_SERVER['HTTP_IF_NONE_MATCH']) || !empty($_SERVER['HTTP_IF_MODIFIED_SINCE'])) {
            header('HTTP/1.0 304 Not Modified');
            exit();
        }


        // get media
        if (!$Media instanceof \Media) {
            if (!$mediaID = static::shiftPath()) {
                return static::throwError('Invalid request');
            }
            if (!$Media = Media::getByID($mediaID)) {
                return static::throwNotFoundError('Media not found');
            }
        }


        // get format
        if (preg_match('/^(\d+)x(\d+)(x([0-9A-F]{6})?)?$/i', (string) static::peekPath(), $matches)) {
            static::shiftPath();
            $maxWidth = $matches[1];
            $maxHeight = $matches[2];
            $fillColor = empty($matches[4]) ? false : $matches[4];
        } else {
            $maxWidth = static::$defaultThumbnailWidth;
            $maxHeight = static::$defaultThumbnailHeight;
            $fillColor = false;
        }

        if (static::peekPath() == 'cropped') {
            static::shiftPath();
            $cropped = true;
        } else {
            $cropped = false;
        }


        // fetch thumbnail
        try {
            $thumbPath = $Media->ensureThumbnail($maxWidth, $maxHeight, $fillColor, $cropped);
        } catch (\Exception $e) {
            // no thumbnail can be made for this media (unsupported type, source
            // missing, frame grab failed): a 404 the browser may retry later,
            // not the year-long cache sent above
            header('Cache-Control: no-cache');
            header_remove('Expires');
            header_remove('Pragma');

            Emergence\Logger::getLogger()->warning('Thumbnail unavailable for media #{mediaId} ({mimeType}): {exceptionClass}: {exceptionMessage}', [
                'mediaId' => $Media->ID,
                'mimeType' => $Media->MIMEType,
                'exceptionClass' => $e::class,
                'exceptionMessage' => $e->getMessage()
            ]);

            return static::throwNotFoundError('Thumbnail could not be created');
        }


        // dump it out
        $fs = Media::getFilesystem();

        try {
            $size = $fs->getSize($thumbPath);
            $stream = $fs->readStream($thumbPath);
        } catch (\League\Flysystem\FileNotFoundException) {
            return static::throwNotFoundError('Thumbnail could not be loaded');
        }

        if ($stream === false) {
            return static::throwNotFoundError('Thumbnail could not be loaded');
        }

        header("ETag: media-$Media->ID-$maxWidth-$maxHeight-$fillColor-$cropped");
        header("Content-Type: $Media->ThumbnailMIMEType");
        header('Content-Length: '.$size);
        fpassthru($stream);
        exit();
    }



    public static function handleManageRequest()
    {
        // access control
        $GLOBALS['Session']->requireAccountLevel('Staff');

        return static::respond('manage');
    }



    public static function handleBrowseRequest($options = [], $conditions = [], $responseID = null, $responseData = [])
    {
        // apply tag filter
        if (!empty($_REQUEST['tag'])) {
            // get tag
            if (!$Tag = Tag::getByHandle($_REQUEST['tag'])) {
                return static::throwNotFoundError('Tag not found');
            }

            $conditions[] = 'ID IN (SELECT ContextID FROM tag_items WHERE TagID = '.$Tag->ID.' AND ContextClass = "Product")';
        }


        // apply context filter
        if (!empty($_REQUEST['ContextClass'])) {
            $conditions['ContextClass'] = $_REQUEST['ContextClass'];
        }

        if (!empty($_REQUEST['ContextID']) && is_numeric($_REQUEST['ContextID'])) {
            $conditions['ContextID'] = $_REQUEST['ContextID'];
        }

        return parent::handleBrowseRequest($options, $conditions, $responseID, $responseData);
    }



    #	public static function handleMediaRequest()
    #	{
    #		if(static::peekPath() == 'delete')
    #		{
    #			return static::handleMediaDeleteRequest();
    #		}
    #
    #
    #		// get media
    #		$media = JSON::translateRecords(Media::getAll(), true);
    #
    #		// get tag media assignments
    #		$media_tags = Tag::getAllItems('media');
    #
    #		// inject album assignments to photo records
    #		foreach($media_tags AS $media_id => $tags)
    #		{
    #			foreach($tags AS $tag)
    #			{
    #				$media[$media_id]['tags'][] = $tag['tag_id'];
    #			}
    #		}
    #
    #		return static::respond('media', array(
    #			'success' => true
    #			,'data' => array_values($media)
    #		));
    #	}


    public static function handleMediaDeleteRequest()
    {
        // sanity check
        if (empty($_REQUEST['media']) || !is_array($_REQUEST['media'])) {
            static::throwError('Invalid request');
        }

        // retrieve photos
        $media_array = [];
        foreach ($_REQUEST['media'] as $media_id) {
            if (!is_numeric($media_id)) {
                static::throwError('Invalid request');
            }

            if ($Media = Media::getById($media_id)) {
                $media_array[$Media->ID] = $Media;

                if (!static::checkWriteAccess($Media)) {
                    return static::throwUnauthorizedError();
                }
            }
        }

        // delete
        $deleted = [];
        foreach ($media_array as $media_id => $Media) {
            if ($Media->delete()) {
                $deleted[] = $media_id;
            }
        }

        return static::respond('mediaDeleted', [
            'success' => true
            ,'deleted' => $deleted
        ]);
    }
}
