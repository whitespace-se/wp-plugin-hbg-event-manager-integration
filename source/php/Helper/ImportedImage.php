<?php

namespace EventManagerIntegration\Helper;

class ImportedImage
{
    public static function getContentHash($contents): string
    {
        return hash('sha256', $contents);
    }

    public static function getFilename($slug, $hash, $extension): string
    {
        return $slug . '-' . substr($hash, 0, 16) . '.' . $extension;
    }
}
