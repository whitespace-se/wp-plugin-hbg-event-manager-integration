<?php

namespace EventManagerIntegration\tests\Helper;

use EventManagerIntegration\Helper\ImportedImage;
use WP_Mock\Tools\TestCase;

class ImportedImageTest extends TestCase
{
    public function testSameContentKeepsTheSamePublicFilename()
    {
        $hash = ImportedImage::getContentHash('image-a');

        $this->assertEquals(
            'event-84127d9feb934570.jpg',
            ImportedImage::getFilename('event', $hash, 'jpg')
        );
    }

    public function testChangedContentGetsANewPublicFilename()
    {
        $firstHash = ImportedImage::getContentHash('image-a');
        $secondHash = ImportedImage::getContentHash('image-b');

        $this->assertNotEquals(
            ImportedImage::getFilename('event', $firstHash, 'jpg'),
            ImportedImage::getFilename('event', $secondHash, 'jpg')
        );
    }
}
