<?php

use Emergence\Site\Storage;

class VideoMedia extends Media
{
    // configurables
    // 1=video path, 2=position (seconds), 3=timeout (seconds); arguments arrive shell-escaped
    public static $ExtractFrameCommand = 'timeout -k 1 %3$s ffmpeg -nostdin -loglevel error -ss %2$s -i %1$s -an -frames:v 1 -f image2pipe -c:v mjpeg -';
    public static $ExtractFramePosition = 3;
    public static $ExtractFrameTimeout = 5; // seconds ffmpeg may run before it is killed
    public static $ExtractFrameMaxSourceBytes = 268435456; // 256 MiB: larger originals get no frame grab
    public static $encodingProfiles = [
        // from https://www.virag.si/2012/01/web-video-encoding-tutorial-with-ffmpeg-0-9/
        'h264-high-480p' => [
            'enabled' => true,
            'extension' => 'mp4',
            'mimeType' => 'video/mp4',
            'inputOptions' => [],
            'videoCodec' => 'h264',
            'videoOptions' => [
                'profile:v' => 'high',
                'preset' => 'slow',
                'b:v' => '500k',
                'maxrate' => '500k',
                'bufsize' => '1000k',
                'vf' => 'scale="trunc(oh*a/2)*2:480"' // http://superuser.com/questions/571141/ffmpeg-avconv-force-scaled-output-to-be-divisible-by-2
            ],
            'audioCodec' => 'aac',
            'audioOptions' => [
                'strict' => 'experimental'
            ]
        ],

        // from http://superuser.com/questions/556463/converting-video-to-webm-with-ffmpeg-avconv
        'webm-480p' => [
            'enabled' => true,
            'extension' => 'webm',
            'mimeType' => 'video/webm',
            'inputOptions' => [],
            'videoCodec' => 'libvpx',
            'videoOptions' => [
                'vf' => 'scale=-1:480'
            ],
            'audioCodec' => 'libvorbis'
        ]
    ];


    // magic methods
    public static function __classLoaded()
    {
        $className = static::class;

        Media::$mimeHandlers['video/x-flv'] = $className;
        Media::$mimeHandlers['video/mp4'] = $className;
        Media::$mimeHandlers['video/quicktime'] = $className;

        parent::__classLoaded();
    }


    public function getValue($name)
    {
        switch ($name) {
            case 'ThumbnailMIMEType':
                return 'image/jpeg';

            case 'Extension':

                switch ($this->MIMEType) {
                    case 'video/x-flv':
                        return 'flv';

                    case 'video/mp4':
                        return 'mp4';

                    case 'video/quicktime':
                        return 'mov';

                    default:
                        throw new Exception('Unable to find video extension for mime-type: '.$this->MIMEType);
                }

                // no break
            default:
                return parent::getValue($name);
        }
    }


    // public methods
    /**
     * Grab one frame near the start of the video with ffmpeg and return it as
     * a GD image, so createThumbnailImage() scales and caches it like any
     * image thumbnail. Without a frame (original missing or over the size
     * cap, ffmpeg missing, failing or timing out) it falls back to the
     * context's default image, else returns null.
     */
    public function getImage(array $options = [])
    {
        if (($frameData = $this->extractFrame()) && ($image = @imagecreatefromstring($frameData))) {
            return $image;
        }

        if (($blankPath = $this->BlankPath) && ($blankData = @file_get_contents($blankPath))) {
            $blankImage = @imagecreatefromstring($blankData);

            return $blankImage === false ? null : $blankImage;
        }

        return null;
    }

    /**
     * Return one JPEG frame of the original as a string, or null
     */
    public function extractFrame()
    {
        if (!$storagePath = $this->getStoragePath()) {
            return null; // phantom
        }

        // refuse to pull a huge original through the worker for one frame;
        // the storage layer reads whole objects, so check the size first
        if (static::$ExtractFrameMaxSourceBytes && Storage::isRemote('media')) {
            try {
                $sourceSize = static::getFilesystem()->getSize($storagePath);
            } catch (\League\Flysystem\FileNotFoundException) {
                return null;
            }

            if ($sourceSize === false || $sourceSize > static::$ExtractFrameMaxSourceBytes) {
                return null;
            }
        }

        // a local path to the original: the file itself for local storage,
        // a temporary copy fetched through the media filesystem otherwise
        if (!$sourcePath = $this->getLocalPath()) {
            return null;
        }

        try {
            $cmd = sprintf(
                static::$ExtractFrameCommand,
                escapeshellarg((string) $sourcePath),
                escapeshellarg((string) (int) min(static::$ExtractFramePosition, floor((float) $this->Duration))),
                escapeshellarg((string) (int) static::$ExtractFrameTimeout)
            );

            $frameData = shell_exec($cmd.' 2>/dev/null');
        } finally {
            if (Storage::isRemote('media')) {
                @unlink($sourcePath);
            }
        }

        return is_string($frameData) && $frameData !== '' ? $frameData : null;
    }

    // static methods
    public static function analyzeFile($filename, $mediaInfo = [])
    {
        // examine media with ffprobe
        $output = shell_exec('ffprobe -of json -show_streams -v quiet '.escapeshellarg((string) $filename));

        if (!$output || !($output = json_decode($output, true)) || empty($output['streams'])) {
            throw new MediaTypeException('Unable to examine video with ffprobe, ensure ffmpeg is installed on the host system');
        }

        // extract video streams
        $videoStreams = array_filter($output['streams'], fn ($streamInfo) => $streamInfo['codec_type'] == 'video');

        if (!count($videoStreams)) {
            throw new MediaTypeException('ffprobe did not detect any video streams');
        }

        // convert and write interesting information to mediaInfo
        $mediaInfo['streams'] = $output['streams'];
        $mediaInfo['videoStream'] = array_shift($videoStreams);

        $mediaInfo['width'] = (int)$mediaInfo['videoStream']['width'];
        $mediaInfo['height'] = (int)$mediaInfo['videoStream']['height'];
        $mediaInfo['duration'] = (float)$mediaInfo['videoStream']['duration'];

        return $mediaInfo;
    }

    public function writeFile($sourceFile)
    {
        parent::writeFile($sourceFile);


        // determine rotation metadata with exiftool
        $exifToolOutput = exec("exiftool -S -Rotation $this->FilesystemPath");

        if (!$exifToolOutput || !preg_match('/Rotation\s*:\s*(?<rotation>\d+)/', $exifToolOutput, $matches)) {
            throw new MediaTypeException('Unable to examine video with exiftool, ensure libimage-exiftool-perl is installed on the host system');
        }

        $sourceRotation = intval($matches['rotation']);


        // fork encoding job with each configured profile
        foreach (static::$encodingProfiles as $profileName => $profile) {
            if (empty($profile['enabled'])) {
                continue;
            }


            // build paths and create directories if needed
            $outputPath = $this->getFilesystemPath($profileName);
            if (!is_dir($outputDir = dirname((string) $outputPath))) {
                mkdir($outputDir, static::$newDirectoryPermissions, true);
            }

            $tmpOutputPath = $outputDir.'/'.'tmp-'.basename((string) $outputPath);
            ;


            // build avconv command
            $cmd = ['avconv', '-loglevel quiet'];

            // -- input options
            if (!empty($profile['inputOptions'])) {
                static::_appendAvconvOptions($cmd, $profile['inputOptions']);
            }
            $cmd[] = '-i';
            $cmd[] = $this->FilesystemPath;

            // -- video output options
            $cmd[] = '-codec:v';
            $cmd[] = $profile['videoCodec'];
            if (!empty($profile['videoOptions'])) {
                static::_appendAvconvOptions($cmd, $profile['videoOptions']);
            }

            // -- audio output options
            $cmd[] = '-codec:a';
            $cmd[] = $profile['audioCodec'];
            if (!empty($profile['audioOptions'])) {
                static::_appendAvconvOptions($cmd, $profile['audioOptions']);
            }

            // -- normalize smartphone rotation
            $cmd[] = '-metadata:s:v rotate="0"';

            if ($sourceRotation === 90) {
                $cmd[] = '-vf "transpose=1"';
            } elseif ($sourceRotation === 180) {
                $cmd[] = '-vf "transpose=1,transpose=1"';
            } elseif ($sourceRotation === 270) {
                $cmd[] = '-vf "transpose=1,transpose=1,transpose=1"';
            }

            // -- general output options
            if (!empty($profile['outputOptions'])) {
                static::_appendAvconvOptions($cmd, $profile['outputOptions']);
            }
            $cmd[] = $tmpOutputPath;


            // move to final path after it finished
            $cmd[] = "&& mv $tmpOutputPath $outputPath";


            // convert command to string and decorate for process control
            $cmd = '(nohup '.implode(' ', $cmd).') > /dev/null 2>/dev/null & echo $! &';


            // execute command and retrieve the spawned PID
            $pid = exec($cmd);
            // TODO: store PID somewhere in APCU cache so we can do something smarter when a video is requested before it's done encoding
        }
    }

    protected static function _appendAvconvOptions(array &$cmd, array $options)
    {
        foreach ($options as $key => $value) {
            if (!is_int($key)) {
                $cmd[] = '-'.$key;
            }

            if ($value) {
                $cmd[] = $value;
            }
        }
    }

    public function getFilesystemPath($variant = 'original', $filename = null)
    {
        if (!$filename && array_key_exists($variant, static::$encodingProfiles)) {
            $filename = $this->ID.'.'.static::$encodingProfiles[$variant]['extension'];
            $variant = 'video-'.$variant;
        }

        return parent::getFilesystemPath($variant, $filename);
    }

    public function getMIMEType($variant = 'original')
    {
        if (array_key_exists($variant, static::$encodingProfiles)) {
            return static::$encodingProfiles[$variant]['mimeType'];
        }

        return parent::getMIMEType($variant, $filename);
    }

    public function isVariantAvailable($variant)
    {
        if (
            array_key_exists($variant, static::$encodingProfiles) &&
            !empty(static::$encodingProfiles[$variant]['enabled']) &&
            is_readable($this->getFilesystemPath($variant))
        ) {
            return true;
        }

        return parent::isVariantAvailable($variant);
    }
}
