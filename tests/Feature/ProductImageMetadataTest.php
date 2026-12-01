<?php

namespace Tests\Feature;

use App\Support\ImageMetadata;
use RuntimeException;
use Tests\Concerns\ProductImageFixtures;
use Tests\TestCase;

/**
 * P5 decision 11: newly uploaded originals lose their metadata (EXIF incl. GPS, XMP, IPTC, comments, text chunks,
 * appended data) without being decoded, so pixels, transparency, colour profile, format and dimensions stay exactly
 * as uploaded. Only an orientation-only EXIF block is written back when the upload asked for a rotation.
 */
class ProductImageMetadataTest extends TestCase
{
    use ProductImageFixtures;

    protected function tearDown(): void
    {
        $this->tearDownProductImageFixtures();
        parent::tearDown();
    }

    private function exifOf(string $bytes): array|false
    {
        return @exif_read_data('data://image/jpeg;base64,' . base64_encode($bytes), null, true);
    }

    /** Every pixel of two images, compared exactly. */
    private function assertSamePixels(string $a, string $b): void
    {
        $ia = imagecreatefromstring($a);
        $ib = imagecreatefromstring($b);
        $this->assertSame([imagesx($ia), imagesy($ia)], [imagesx($ib), imagesy($ib)]);
        for ($y = 0; $y < imagesy($ia); $y++) {
            for ($x = 0; $x < imagesx($ia); $x++) {
                if (imagecolorat($ia, $x, $y) !== imagecolorat($ib, $x, $y)) {
                    $this->fail("pixel ($x, $y) changed");
                }
            }
        }
    }

    // ------------------------------------------------------------------ JPEG

    public function test_the_jpeg_fixture_really_carries_gps_and_the_other_metadata(): void
    {
        $original = $this->jpegWithMetadata($this->jpeg(), 6);
        $exif = $this->exifOf($original);

        $this->assertSame(6, $exif['IFD0']['Orientation']);
        $this->assertSame('SECRET-GPS-CAMERA', $exif['IFD0']['Make']);
        $this->assertArrayHasKey('GPSLatitude', $exif['GPS']);
        foreach (self::SECRETS as $secret) {
            if (!str_contains($secret, 'PNG') && !str_contains($secret, 'WEBP')) {
                $this->assertStringContainsString($secret, $original);
            }
        }
    }

    public function test_jpeg_metadata_and_gps_are_removed_and_the_pixels_are_untouched(): void
    {
        $plain = $this->jpeg(64, 48);
        $original = $this->jpegWithMetadata($plain, 1);

        $clean = ImageMetadata::stripJpeg($original, $orientation);

        $this->assertSame(1, $orientation);
        $this->assertNoSecrets($clean);
        $exif = $this->exifOf($clean);
        $this->assertFalse(isset($exif['GPS']), 'no GPS block');
        $this->assertFalse(isset($exif['IFD0']['Make']), 'no camera data');
        $this->assertFalse(isset($exif['IFD0']['Orientation']), 'orientation 1 needs no EXIF at all');
        $this->assertStringNotContainsString("Exif\0\0", $clean);
        $this->assertStringContainsString("ICC_PROFILE\0", $clean, 'the colour profile stays');
        $this->assertSame(array_slice(getimagesizefromstring($original), 0, 3), array_slice(getimagesizefromstring($clean), 0, 3));
        $this->assertSamePixels($plain, $clean);
        $this->assertStringEndsWith("\xFF\xD9", $clean, 'nothing after the end of the image');
    }

    public function test_a_rotated_jpeg_keeps_only_its_orientation(): void
    {
        foreach ([6, 8, 3] as $o) {
            $clean = ImageMetadata::stripJpeg($this->jpegWithMetadata($this->jpeg(), $o), $orientation);

            $this->assertSame($o, $orientation);
            $exif = $this->exifOf($clean);
            $this->assertSame($o, $exif['IFD0']['Orientation'], "orientation $o is kept so the image still shows upright");
            $this->assertFalse(isset($exif['GPS']));
            $this->assertFalse(isset($exif['IFD0']['Make']));
            $this->assertNoSecrets($clean);
            // the whole EXIF block is the 26-byte orientation-only TIFF
            $this->assertSame(1, substr_count($clean, "Exif\0\0"));
            $this->assertStringContainsString("Exif\0\0" . ImageMetadata::orientationTiff($o), $clean);
        }
    }

    public function test_a_progressive_jpeg_and_a_jpeg_without_metadata_are_handled(): void
    {
        $im = $this->quadrants(60, 30);
        imageinterlace($im, true); // progressive: several scans with tables in between
        ob_start();
        imagejpeg($im, null, 90);
        $progressive = ob_get_clean();

        $clean = ImageMetadata::stripJpeg($this->jpegWithMetadata($progressive, 8), $orientation);
        $this->assertSame(8, $orientation);
        $this->assertSamePixels($progressive, $clean);
        $this->assertNoSecrets($clean);

        // a GD JPEG carries only GD's own "CREATOR" comment: exactly that segment goes, every other byte stays
        $bare = $this->jpeg();
        $comment = strpos($bare, "\xFF\xFE");
        $this->assertNotFalse($comment);
        $withoutComment = substr($bare, 0, $comment) . substr($bare, $comment + 2 + unpack('n', $bare, $comment + 2)[1]);
        $this->assertSame($withoutComment, ImageMetadata::stripJpeg($bare));
    }

    public function test_a_broken_jpeg_is_refused_rather_than_stored_with_its_metadata(): void
    {
        $this->expectException(RuntimeException::class);
        ImageMetadata::stripJpeg(substr($this->jpegWithMetadata($this->jpeg()), 0, 300));
    }

    // ------------------------------------------------------------------ PNG

    public function test_png_text_xmp_time_and_exif_chunks_are_removed_and_transparency_kept(): void
    {
        $plain = $this->png(40, 40, true);
        $original = $this->pngWithMetadata($plain, 1);
        $this->assertStringContainsString('SECRET-PNG-TEXT', $original);

        $clean = ImageMetadata::stripPng($original, $orientation);

        $this->assertSame(1, $orientation);
        $this->assertNoSecrets($clean);
        foreach (['tEXt', 'iTXt', 'tIME', 'eXIf'] as $type) {
            $this->assertStringNotContainsString($type, $clean);
        }
        $this->assertStringContainsString('sRGB', $clean, 'colour chunks stay');
        $this->assertSamePixels($plain, $clean);
        $this->assertSame(127, $this->pixel($clean, 5, 35)[3], 'the transparent half is still transparent');
        $this->assertSame(0, $this->pixel($clean, 5, 5)[3]);
    }

    public function test_a_rotated_png_keeps_an_orientation_only_exif_chunk(): void
    {
        $clean = ImageMetadata::stripPng($this->pngWithMetadata($this->png(), 6), $orientation);

        $this->assertSame(6, $orientation);
        $this->assertNoSecrets($clean);
        $at = strpos($clean, 'eXIf');
        $this->assertNotFalse($at);
        $len = unpack('N', $clean, $at - 4)[1];
        $tiff = substr($clean, $at + 4, $len);
        $this->assertSame(ImageMetadata::orientationTiff(6), $tiff);
        $this->assertSame(crc32('eXIf' . $tiff), unpack('N', $clean, $at + 4 + $len)[1], 'valid chunk CRC');
        $this->assertNotFalse(imagecreatefromstring($clean));
    }

    // ------------------------------------------------------------------ WebP

    public function test_webp_exif_and_xmp_chunks_are_removed_and_the_header_is_corrected(): void
    {
        $plain = $this->webp(40, 40, true);
        $original = $this->webpWithMetadata($plain, 1);
        $this->assertStringContainsString('SECRET-WEBP-XMP', $original);

        $clean = ImageMetadata::stripWebp($original, $orientation);

        $this->assertSame(1, $orientation);
        $this->assertNoSecrets($clean);
        $this->assertStringNotContainsString('EXIF', $clean);
        $this->assertStringNotContainsString('XMP ', $clean);
        $this->assertSame(strlen($clean) - 8, unpack('V', $clean, 4)[1], 'RIFF size matches');
        $this->assertSame(0, ord($clean[20]) & 0x0C, 'EXIF and XMP flags cleared');
        $this->assertSame(array_slice(getimagesizefromstring($plain), 0, 3), array_slice(getimagesizefromstring($clean), 0, 3));
        $this->assertSamePixels($plain, $clean);
        $this->assertGreaterThan(100, $this->pixel($clean, 5, 35)[3], 'transparency kept');
    }

    public function test_a_rotated_webp_keeps_an_orientation_only_exif_chunk(): void
    {
        $clean = ImageMetadata::stripWebp($this->webpWithMetadata($this->webp(), 8), $orientation);

        $this->assertSame(8, $orientation);
        $this->assertNoSecrets($clean);
        $this->assertSame(0x08, ord($clean[20]) & 0x0C, 'EXIF flag set, XMP flag clear');
        $this->assertStringContainsString('EXIF' . pack('V', 26) . ImageMetadata::orientationTiff(8), $clean);
        $this->assertNotFalse(imagecreatefromstring($clean));
    }

    // ------------------------------------------------------------------ helpers

    public function test_orientation_is_read_from_little_and_big_endian_exif(): void
    {
        $le = "II\x2A\x00\x08\x00\x00\x00\x01\x00" . pack('vvVv', 0x0112, 3, 1, 5) . "\0\0" . "\0\0\0\0";
        $this->assertSame(5, ImageMetadata::tiffOrientation($le));
        $this->assertSame(7, ImageMetadata::tiffOrientation("Exif\0\0" . ImageMetadata::orientationTiff(7)));
        $this->assertSame(1, ImageMetadata::tiffOrientation($this->exifTiff(1)));
        $this->assertNull(ImageMetadata::tiffOrientation('garbage'));
    }

    public function test_unsupported_or_broken_containers_are_refused(): void
    {
        foreach ([['png', 'not a png at all'], ['webp', 'RIFF....WEBPxxxx'], ['gif', $this->gif()]] as [$type, $bytes]) {
            try {
                ImageMetadata::strip($bytes, $type);
                $this->fail("$type input must be refused");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
