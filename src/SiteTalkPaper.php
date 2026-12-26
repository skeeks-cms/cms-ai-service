<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;
use yii\web\BadRequestHttpException;

/**
 * What a file of a guest is by its contents, whatever its name says (SiteTalkFiles), and the text of a document. Nothing of it is run, unpacked to the disk or loaded
 * from outside; a picture is drawn anew, so neither the place of the shot nor anything put beside the picture is left in it.
 */
final class SiteTalkPaper
{
    /** Letters of one document for the assistant; the employee has the whole file. */
    public const TEXT = 8000;
    private const SIDE = 3000;
    private const PIXELS = 40000000;
    /** Of a part of an office document, unpacked; of a PDF that is read at all. */
    private const PART = 20971520;
    private const PDF = 6291456;
    private const PLAIN = 1048576;
    private const WANTED = 'Подойдут картинки JPG, PNG и WebP, документы PDF, DOCX, XLSX и TXT.';

    /** @return array{ext:string,kind:string,bytes:string,text:?string} kind — image or document; text is null when there is none to be read */
    public static function take(string $path): array
    {
        $head = (string)file_get_contents($path, false, null, 0, 4096);
        if ($head === '') {
            throw new BadRequestHttpException('Файл пустой.');
        }
        if ($image = @getimagesize($path)) {
            return self::image($path, $image) + ['kind' => 'image', 'text' => null];
        }
        $document = static fn(string $ext, ?string $text): array => ['ext' => $ext, 'kind' => 'document', 'bytes' => (string)file_get_contents($path), 'text' => self::tidy($text)];
        if (str_starts_with($head, '%PDF-')) {
            return $document('pdf', self::pdf($path));
        }
        if (str_starts_with($head, "PK\x03\x04")) {
            return $document(...self::office($path));
        }
        if (str_starts_with($head, "\xD0\xCF\x11\xE0")) {
            throw new BadRequestHttpException('Это документ старого вида или с паролем. Сохраните его как DOCX, XLSX или PDF без пароля.');
        }
        if (preg_match('/^....ftyp(heic|heix|hevc|mif1|msf1|avif)/s', $head)) {
            throw new BadRequestHttpException('Такой снимок откроется не везде. Сохраните его как JPG.');
        }
        $text = filesize($path) <= self::PLAIN ? self::plain((string)file_get_contents($path)) : null;
        if ($text === null) {
            throw new BadRequestHttpException('Такой файл не принять. ' . self::WANTED);
        }
        return ['ext' => 'txt', 'kind' => 'document', 'bytes' => $text, 'text' => self::tidy($text)];
    }

    // ---------- pictures ----------

    private static function image(string $path, array $info): array
    {
        [$width, $height, $type] = $info;
        $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'png'][$type] ?? throw new BadRequestHttpException('Такую картинку не принять. ' . self::WANTED);
        if ($width < 1 || $height < 1 || $width * $height > self::PIXELS) {
            throw new BadRequestHttpException('Картинка слишком большая: до 40 мегапикселей. Уменьшите её и приложите снова.');
        }
        self::room($width * $height * 5 + 96 * 1048576);
        $source = @imagecreatefromstring((string)file_get_contents($path)) ?: throw new BadRequestHttpException('Картинка не открывается. Сохраните её заново как JPG или PNG.');
        $k = min(1, self::SIDE / max($width, $height));
        [$w, $h] = [max(1, (int)round($width * $k)), max(1, (int)round($height * $k))];
        $image = imagecreatetruecolor($w, $h);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 255, 255, $ext === 'jpg' ? 0 : 127));
        imagecopyresampled($image, $source, 0, 0, 0, 0, $w, $h, $width, $height);
        unset($source);
        // How the phone was held is written beside the picture, and that is not kept: the picture itself is turned.
        $turn = $type === IMAGETYPE_JPEG && function_exists('exif_read_data') ? (int)((@exif_read_data($path) ?: [])['Orientation'] ?? 1) : 1;
        in_array($turn, [2, 4, 5, 7], true) && imageflip($image, in_array($turn, [2, 5, 7], true) ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL);
        $angle = [3 => 180, 5 => 90, 6 => 270, 7 => 270, 8 => 90][$turn] ?? 0;
        $image = $angle ? imagerotate($image, $angle, 0) : $image;
        imagesavealpha($image, true);
        ob_start();
        $done = $ext === 'jpg' ? imagejpeg($image, null, 88) : ($ext === 'webp' ? imagewebp($image, null, 88) : imagepng($image, null, 8));
        $bytes = (string)ob_get_clean();
        return $done && $bytes !== '' ? ['ext' => $ext, 'bytes' => $bytes] : throw new BadRequestHttpException('Картинка не открывается. Сохраните её заново как JPG или PNG.');
    }

    private static function room(int $need): void
    {
        $limit = (string)ini_get('memory_limit');
        $have = (int)$limit * (['K' => 1024, 'M' => 1048576, 'G' => 1073741824][strtoupper(substr($limit, -1))] ?? 1);
        $have < 0 || $have - memory_get_usage() >= $need || ini_set('memory_limit', (string)($need + memory_get_usage()));
    }

    // ---------- documents ----------

    private static function plain(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\xFF\xFE") || str_starts_with($bytes, "\xFE\xFF")) {
            $bytes = (string)@mb_convert_encoding(substr($bytes, 2), 'UTF-8', $bytes[0] === "\xFF" ? 'UTF-16LE' : 'UTF-16BE');
        }
        $bytes = str_starts_with($bytes, "\xEF\xBB\xBF") ? substr($bytes, 3) : $bytes;
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            // A text of the Notepad: whatever is not Russian text in it is not a text.
            $bytes = (string)@mb_convert_encoding($bytes, 'UTF-8', 'Windows-1251');
            if (mb_strlen((string)preg_replace('/[^а-яёa-z0-9\s.,:;!?()"\'«»№₽%+–—\/-]+/ui', '', $bytes)) < mb_strlen($bytes) * .95) {
                return null;
            }
        }
        // Drawings and pages are texts too, but not such ones: a browser would run them.
        return trim($bytes) === '' || preg_match('/[\x00-\x08\x0E-\x1F]/', $bytes) || preg_match('/^\s*<|<(svg|script|html|!doctype|\?xml)/i', $bytes) ? null : $bytes;
    }

    /** @return array{0:string,1:?string} */
    private static function office(string $path): array
    {
        $refuse = new BadRequestHttpException('Архивы не принимаем: приложите сами файлы. ' . self::WANTED);
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw $refuse;
        }
        try {
            $types = self::part($zip, '[Content_Types].xml');
            $ext = $types === null ? null : ($zip->locateName('word/document.xml') !== false ? 'docx' : ($zip->locateName('xl/workbook.xml') !== false ? 'xlsx' : null));
            if ($ext === null) {
                throw $refuse;
            }
            if (stripos($types, 'macroEnabled') !== false || stripos($types, 'vbaProject') !== false) {
                throw new BadRequestHttpException('Документ с макросами не принять. Сохраните его как обычный DOCX или XLSX.');
            }
            try {
                return [$ext, $ext === 'docx' ? self::docx($zip) : self::xlsx($zip)];
            } catch (\ValueError | \ErrorException $e) {
                return [$ext, null];
            }
        } finally {
            $zip->close();
        }
    }

    private static function part(\ZipArchive $zip, string $name): ?string
    {
        // One letter more than allowed: the size written in the archive may lie.
        $text = $zip->getFromName($name, self::PART + 1);
        return is_string($text) && strlen($text) <= self::PART && !preg_match('/<!(DOCTYPE|ENTITY)/i', $text) ? $text : null;
    }

    private static function reader(?string $xml): ?\XMLReader
    {
        return $xml === null || $xml === '' ? null : (@\XMLReader::XML($xml, null, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT) ?: null);
    }

    private static function docx(\ZipArchive $zip): ?string
    {
        $r = self::reader(self::part($zip, 'word/document.xml'));
        $text = '';
        while ($r && @$r->read() && strlen($text) < self::TEXT * 4) {
            if ($r->nodeType === \XMLReader::ELEMENT) {
                $text .= $r->localName === 't' ? $r->readString() : (in_array($r->localName, ['tab', 'br', 'cr'], true) ? ' ' : '');
            } elseif ($r->nodeType === \XMLReader::END_ELEMENT) {
                $text .= $r->localName === 'p' ? "\n" : ($r->localName === 'tc' ? ' | ' : '');
            }
        }
        // A cell ends with a paragraph of its own: the row is one line.
        return str_replace("\n | ", ' | ', $text);
    }

    /** Sheets in their order, a row — a line; hidden sheets are not for us. */
    private static function xlsx(\ZipArchive $zip): ?string
    {
        $links = [];
        for ($r = self::reader(self::part($zip, 'xl/_rels/workbook.xml.rels')); $r && @$r->read();) {
            $r->nodeType === \XMLReader::ELEMENT && $r->localName === 'Relationship' && $links[(string)$r->getAttribute('Id')] = 'xl/' . preg_replace('~^/?(xl/)?~', '', (string)$r->getAttribute('Target'));
        }
        $sheets = [];
        for ($r = self::reader(self::part($zip, 'xl/workbook.xml')); $r && @$r->read();) {
            if ($r->nodeType === \XMLReader::ELEMENT && $r->localName === 'sheet' && in_array($r->getAttribute('state'), [null, '', 'visible'], true)) {
                $sheets[] = $links[(string)$r->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships')] ?? '';
            }
        }
        $words = [];
        for ($r = self::reader(self::part($zip, 'xl/sharedStrings.xml')); $r && @$r->read();) {
            if ($r->nodeType === \XMLReader::ELEMENT && $r->localName === 'si') {
                $words[] = '';
            } elseif ($r->nodeType === \XMLReader::ELEMENT && $r->localName === 't' && $words) {
                $words[count($words) - 1] .= $r->readString();
            }
        }
        $text = '';
        foreach (array_slice($sheets, 0, 10) as $sheet) {
            $cells = [];
            $type = null;
            for ($r = self::reader(self::part($zip, $sheet)); $r && strlen($text) < self::TEXT * 4 && @$r->read();) {
                if ($r->nodeType === \XMLReader::ELEMENT && $r->localName === 'c') {
                    $type = $r->getAttribute('t');
                } elseif ($r->nodeType === \XMLReader::ELEMENT && ($r->localName === 'v' || ($r->localName === 't' && $type === 'inlineStr'))) {
                    $v = $r->readString();
                    $cells[] = $type === 's' ? ($words[(int)$v] ?? '') : ($type === null || $type === 'n' ? (is_numeric($v) ? rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.') : $v) : $v);
                } elseif ($r->nodeType === \XMLReader::END_ELEMENT && $r->localName === 'row') {
                    $cells = array_filter(array_map('trim', $cells), static fn(string $c): bool => $c !== '');
                    $cells && $text .= implode(' | ', $cells) . "\n";
                    $cells = [];
                }
            }
        }
        return $text;
    }

    /** By a parser in PHP: a file of a stranger never goes to a program of the machine. Not read — it is still a file for the employee. */
    private static function pdf(string $path): ?string
    {
        if (!class_exists(\Smalot\PdfParser\Parser::class) || filesize($path) > self::PDF) {
            return null;
        }
        try {
            self::room(256 * 1048576);
            $config = new \Smalot\PdfParser\Config();
            $config->setRetainImageContent(false);
            $config->setDecodeMemoryLimit(self::PART);
            $text = '';
            foreach ((new \Smalot\PdfParser\Parser([], $config))->parseFile($path)->getPages() as $page) {
                $text .= $page->getText() . "\n";
                if (strlen($text) > self::TEXT * 4) {
                    break;
                }
            }
            return $text;
        } catch (\Throwable $e) {
            Yii::info('SkeekS Сайт: PDF гостя не прочитан, ' . get_class($e), self::class);
            return null;
        }
    }

    private static function tidy(?string $text): ?string
    {
        $text = mb_scrub((string)$text, 'UTF-8');
        $text = (string)preg_replace(['/[^\S\n]+/u', '/\p{C}(?<!\n)/u', '/ ?\n[\s|]*\n?/u'], [' ', '', "\n"], $text);
        $text = trim($text, " \n|");
        return mb_strlen($text) < 3 ? null : mb_substr($text, 0, self::TEXT);
    }
}
