<?php

namespace App\Support;

use RuntimeException;

/**
 * Lossless metadata removal for newly uploaded product images (P5, decision 11).
 *
 * The image is never decoded: only the container is rewritten, so the pixel data, transparency, colour profile,
 * format and dimensions stay exactly as uploaded and memory stays at about twice the file size (a GD re-encode
 * would need ~4.1 bytes per pixel - 137 MB for an allowed 6000 x 6000 image - and would be lossy for JPEG).
 *
 * Removed: all EXIF (GPS, camera, dates, maker notes, embedded thumbnails), XMP, IPTC / Photoshop, comments,
 * PNG text chunks, unknown chunks and anything after the end of the image (e.g. appended secondary images).
 * Kept: what is needed to show the image exactly as before - JPEG JFIF / ICC / Adobe colour segments, PNG
 * transparency / colour / animation chunks, WebP ICC / alpha / animation chunks.
 * Orientation: when the upload said "rotate" (EXIF orientation 2-8), a minimal EXIF block holding ONLY that one
 * orientation value is written back, so the image keeps displaying the right way round. No other EXIF survives.
 *
 * Every method throws RuntimeException for a file it cannot rewrite safely; the caller rejects such an upload
 * rather than storing it with its metadata.
 */
final class ImageMetadata
{
    /** PNG ancillary chunks that affect how the image looks (everything else ancillary is dropped). */
    private const PNG_KEEP = ['tRNS', 'gAMA', 'cHRM', 'sRGB', 'iCCP', 'sBIT', 'bKGD', 'pHYs', 'acTL', 'fcTL', 'fdAT'];

    /** WebP chunks that make up the image; EXIF, XMP and unknown chunks are dropped. */
    private const WEBP_KEEP = ['VP8X', 'ICCP', 'ANIM', 'ANMF', 'ALPH', 'VP8 ', 'VP8L'];

    /**
     * @param  string  $type  'jpg', 'png' or 'webp'
     * @param  int|null  $orientation  set to the upload's EXIF orientation (1 when none)
     */
    public static function strip(string $bytes, string $type, ?int &$orientation = null): string
    {
        return match ($type) {
            'jpg' => self::stripJpeg($bytes, $orientation),
            'png' => self::stripPng($bytes, $orientation),
            'webp' => self::stripWebp($bytes, $orientation),
            default => throw new RuntimeException("Unsupported image type: {$type}"),
        };
    }

    public static function stripJpeg(string $b, ?int &$orientation = null): string
    {
        $len = strlen($b);
        if ($len < 4 || substr($b, 0, 2) !== "\xFF\xD8") {
            throw new RuntimeException('Not a JPEG file.');
        }
        $orientation = null;
        $out = "\xFF\xD8";
        $insertAt = 2;      // where the orientation block goes: after SOI, or after a JFIF APP0 that directly follows it
        $first = true;
        $ended = false;
        $pos = 2;

        while ($pos < $len) {
            if ($b[$pos] !== "\xFF") {
                throw new RuntimeException('Malformed JPEG: data between segments.');
            }
            while ($pos < $len && $b[$pos] === "\xFF") {
                $pos++; // fill bytes
            }
            if ($pos >= $len) {
                break;
            }
            $marker = ord($b[$pos++]);

            if ($marker === 0xD9) { // EOI - anything after the image (appended images, trailers) is dropped
                $out .= "\xFF\xD9";
                $ended = true;
                break;
            }
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                $out .= "\xFF" . chr($marker); // stand-alone markers carry no data
                continue;
            }
            if ($pos + 2 > $len) {
                throw new RuntimeException('Malformed JPEG: truncated segment.');
            }
            $segLen = unpack('n', $b, $pos)[1];
            if ($segLen < 2 || $pos + $segLen > $len) {
                throw new RuntimeException('Malformed JPEG: bad segment length.');
            }
            $segment = "\xFF" . chr($marker) . substr($b, $pos, $segLen);
            $data = substr($b, $pos + 2, $segLen - 2);
            $pos += $segLen;

            if ($marker === 0xDA) {
                // Start of scan: header, then entropy-coded data up to the next real marker
                // (0xFF00 is a stuffed byte, 0xFFD0-D7 restart markers, 0xFFFF fill - none of them end the scan).
                $out .= $segment;
                $start = $pos;
                while (true) {
                    $ff = strpos($b, "\xFF", $pos);
                    if ($ff === false || $ff + 1 >= $len) {
                        throw new RuntimeException('Malformed JPEG: no end of image.');
                    }
                    $next = ord($b[$ff + 1]);
                    if ($next === 0x00 || ($next >= 0xD0 && $next <= 0xD7)) {
                        $pos = $ff + 2;
                        continue;
                    }
                    if ($next === 0xFF) {
                        $pos = $ff + 1;
                        continue;
                    }
                    $out .= substr($b, $start, $ff - $start);
                    $pos = $ff;
                    break;
                }
                $first = false;
                continue;
            }

            if ($marker === 0xE1 && $orientation === null && str_starts_with($data, "Exif\0\0")) {
                $orientation = self::tiffOrientation(substr($data, 6));
            }
            $keep = match (true) {
                $marker === 0xE0 => str_starts_with($data, "JFIF\0"),          // JFIF only (JFXX holds a thumbnail)
                $marker === 0xE2 => str_starts_with($data, "ICC_PROFILE\0"),   // colour profile
                $marker === 0xEE => str_starts_with($data, 'Adobe'),           // colour transform, needed to decode
                $marker >= 0xE1 && $marker <= 0xEF => false,                   // EXIF, XMP, MPF, IPTC, ...
                $marker === 0xFE => false,                                     // comment
                default => true,                                               // tables, frame and scan headers
            };
            if ($keep) {
                $out .= $segment;
                if ($first && $marker === 0xE0) {
                    $insertAt = strlen($out);
                }
            }
            $first = false;
        }

        if (!$ended) {
            throw new RuntimeException('Malformed JPEG: no end of image.');
        }
        $orientation ??= 1;
        if ($orientation !== 1) {
            $app1 = "Exif\0\0" . self::orientationTiff($orientation);
            $out = substr($out, 0, $insertAt) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($out, $insertAt);
        }

        return $out;
    }

    public static function stripPng(string $b, ?int &$orientation = null): string
    {
        $len = strlen($b);
        if ($len < 8 || substr($b, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            throw new RuntimeException('Not a PNG file.');
        }
        $orientation = null;
        $out = substr($b, 0, 8);
        $firstIdat = null;
        $ended = false;
        $pos = 8;

        while ($pos + 12 <= $len) {
            $n = unpack('N', $b, $pos)[1];
            $type = substr($b, $pos + 4, 4);
            if ($n > $len - $pos - 12 || !preg_match('/^[A-Za-z]{4}$/', $type)) {
                throw new RuntimeException('Malformed PNG chunk.');
            }
            $chunk = substr($b, $pos, 12 + $n);
            $data = substr($b, $pos + 8, $n);
            $pos += 12 + $n;

            if ($type === 'eXIf') {
                $orientation ??= self::tiffOrientation($data);
                continue;
            }
            // critical chunks (upper-case first letter) always stay; ancillary ones only if they affect the image
            if (ctype_upper($type[0]) || in_array($type, self::PNG_KEEP, true)) {
                if ($type === 'IDAT' && $firstIdat === null) {
                    $firstIdat = strlen($out);
                }
                $out .= $chunk;
            }
            if ($type === 'IEND') {
                $ended = true;
                break; // trailing bytes are dropped
            }
        }

        if (!$ended || $firstIdat === null) {
            throw new RuntimeException('Malformed PNG: missing image data or end.');
        }
        $orientation ??= 1;
        if ($orientation !== 1) {
            $tiff = self::orientationTiff($orientation);
            $exif = pack('N', strlen($tiff)) . 'eXIf' . $tiff . pack('N', crc32('eXIf' . $tiff));
            $out = substr($out, 0, $firstIdat) . $exif . substr($out, $firstIdat);
        }

        return $out;
    }

    public static function stripWebp(string $b, ?int &$orientation = null): string
    {
        $len = strlen($b);
        if ($len < 20 || substr($b, 0, 4) !== 'RIFF' || substr($b, 8, 4) !== 'WEBP') {
            throw new RuntimeException('Not a WebP file.');
        }
        $orientation = null;
        $end = min($len, 8 + unpack('V', $b, 4)[1]);
        $chunks = [];
        $hasImage = false;
        $pos = 12;

        while ($pos + 8 <= $end) {
            $fourcc = substr($b, $pos, 4);
            $n = unpack('V', $b, $pos + 4)[1];
            if ($n > $end - $pos - 8) {
                throw new RuntimeException('Malformed WebP chunk.');
            }
            $data = substr($b, $pos + 8, $n);
            $pos += 8 + $n + ($n & 1); // chunks are padded to an even size

            if ($fourcc === 'EXIF') {
                $orientation ??= self::tiffOrientation($data);
                continue;
            }
            if (in_array($fourcc, self::WEBP_KEEP, true)) {
                $chunks[] = [$fourcc, $data];
                $hasImage = $hasImage || in_array($fourcc, ['VP8 ', 'VP8L', 'ANMF'], true);
            }
        }

        if (!$hasImage) {
            throw new RuntimeException('Malformed WebP: no image data.');
        }
        $orientation ??= 1;
        $extended = false;
        foreach ($chunks as $i => [$fourcc, $data]) {
            if ($fourcc === 'VP8X' && strlen($data) >= 1) {
                $extended = true;
                $flags = ord($data[0]) & ~0x0C; // clear the EXIF (0x08) and XMP (0x04) flags
                if ($orientation !== 1) {
                    $flags |= 0x08;
                }
                $chunks[$i][1] = chr($flags) . substr($data, 1);
            }
        }
        // EXIF can only exist in the extended format; a simple WebP never carried an orientation
        if ($orientation !== 1 && $extended) {
            $chunks[] = ['EXIF', self::orientationTiff($orientation)];
        }

        $body = 'WEBP';
        foreach ($chunks as [$fourcc, $data]) {
            $body .= $fourcc . pack('V', strlen($data)) . $data . (strlen($data) & 1 ? "\0" : '');
        }

        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    /** A TIFF block (as used inside EXIF payloads) holding nothing but the orientation tag. */
    public static function orientationTiff(int $orientation): string
    {
        return "MM\x00\x2A\x00\x00\x00\x08"                 // big-endian TIFF header, IFD0 at offset 8
            . "\x00\x01"                                     // one entry
            . pack('nnNn', 0x0112, 3, 1, $orientation) . "\x00\x00" // Orientation, SHORT, count 1, value
            . "\x00\x00\x00\x00";                            // no next IFD
    }

    /** The orientation (1-8) in a TIFF / EXIF block, or null when there is none. */
    public static function tiffOrientation(string $t): ?int
    {
        if (str_starts_with($t, "Exif\0\0")) {
            $t = substr($t, 6);
        }
        $len = strlen($t);
        if ($len < 8) {
            return null;
        }
        $order = substr($t, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            return null;
        }
        [$s, $l] = $order === 'II' ? ['v', 'V'] : ['n', 'N'];
        $u16 = fn (int $o) => $o + 2 <= $len ? unpack($s, $t, $o)[1] : null;
        $u32 = fn (int $o) => $o + 4 <= $len ? unpack($l, $t, $o)[1] : null;
        if ($u16(2) !== 42) {
            return null;
        }
        $ifd = $u32(4);
        $count = $ifd !== null ? $u16($ifd) : null;
        if ($count === null) {
            return null;
        }
        for ($i = 0; $i < $count; $i++) {
            $e = $ifd + 2 + 12 * $i;
            if ($e + 12 > $len) {
                break;
            }
            if ($u16($e) === 0x0112) {
                $value = match ($u16($e + 2)) {
                    3 => $u16($e + 8),
                    4 => $u32($e + 8),
                    default => null,
                };

                return $value !== null && $value >= 1 && $value <= 8 ? $value : null;
            }
        }

        return null;
    }
}
