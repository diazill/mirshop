<?php

namespace App\Support;

use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/** QR code sebagai SVG inline (dibuat di server, tanpa layanan luar). Isi teks tidak ikut tertulis di SVG. */
final class QrCode
{
    public static function svg(string $text, int $size = 200): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle($size, 2), new SvgImageBackEnd())))->writeString($text);

        // Buang deklarasi XML supaya bisa ditempel langsung di HTML.
        return (string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $svg);
    }
}
