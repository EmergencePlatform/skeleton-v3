<?php

class PDFMedia extends Media
{
    // configurables
    public static $extractPageCommand = 'convert %1$s JPEG:- 2>/dev/null'; // 1=pre-escaped "pdfpath[page]" shell argument
    public static $extractPageIndex = 0;


    // magic methods
    public static function __classLoaded()
    {
        $className = static::class;

        Media::$mimeHandlers['application/pdf'] = $className;
        Media::$mimeHandlers['application/postscript'] = $className;
        Media::$mimeHandlers['image/svg+xml'] = $className;
        parent::__classLoaded();
    }


    public function getValue($name)
    {
        switch ($name) {
            case 'ThumbnailMIMEType':
                return 'image/png';

            case 'Extension':

                switch ($this->MIMEType) {
                    case 'application/pdf':
                        return 'pdf';
                    case 'application/postscript':
                        return 'eps';
                    case 'image/svg+xml':
                        return 'svg';
                    default:
                        throw new Exception('Unable to find document extension for mime-type: '.$this->MIMEType);
                }

                // no break
            default:
                return parent::getValue($name);
        }
    }


    // public methods
    public function getImage(array $options = [])
    {
        $localPath = $this->getLocalPath();

        try {
            foreach ([$localPath, $this->BlankPath] as $sourcePath) {
                if (!$sourcePath) {
                    continue;
                }

                $cmd = sprintf(static::$extractPageCommand, escapeshellarg(sprintf('%s[%u]', $sourcePath, static::$extractPageIndex)));

                if ($imageData = shell_exec($cmd)) {
                    return imagecreatefromstring($imageData);
                }
            }

            return null;
        } finally {
            static::deleteTempCopy($localPath);
        }
    }

    // static methods
    public static function analyzeFile($filename, $mediaInfo = [])
    {
        $cmd = sprintf(static::$extractPageCommand, escapeshellarg(sprintf('%s[%u]', $filename, static::$extractPageIndex)));
        $pageIm = @imagecreatefromstring(shell_exec($cmd));

        if (!$pageIm) {
            throw new MediaTypeException('Unable to convert PDF, ensure that imagemagick is installed on the server');
        }

        $mediaInfo['width'] = imagesx($pageIm);
        $mediaInfo['height'] = imagesy($pageIm);

        return $mediaInfo;
    }
}
