<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_aiconnect\local;

/**
 * Plain-text extraction from office documents and PDFs of course files.
 *
 * DOCX / PPTX / ODT / ODP are ZIP packages whose text lives in XML parts; they
 * are read with ZipArchive (no external program). PDF needs the poppler
 * `pdftotext` program; when it is not installed the PDF is refused with a clear
 * reason. Every path has a size cap (input and uncompressed XML) and the PDF
 * converter a time cap, so a crafted file cannot exhaust the server.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class document_text {
    /** @var string[] Extensions this class can turn into text. */
    public const EXTENSIONS = ['docx', 'pptx', 'odt', 'odp', 'pdf'];

    /** @var int Largest input file that is opened at all (bytes). */
    public const MAX_INPUT_BYTES = 20 * 1024 * 1024;

    /** @var int Largest uncompressed XML part that is read (zip-bomb guard). */
    private const MAX_XML_BYTES = 30 * 1024 * 1024;

    /** @var int Seconds pdftotext may run. */
    private const PDF_TIMEOUT = 20;

    /** @var string[] Where pdftotext is looked for (no shell, no PATH lookup). */
    private const PDFTOTEXT_PATHS = ['/usr/bin/pdftotext', '/usr/local/bin/pdftotext'];

    /**
     * Whether the extension is supported and its converter is available here.
     *
     * @param string $extension Lower-case extension.
     * @return bool
     */
    public static function can_extract(string $extension): bool {
        if (!in_array($extension, self::EXTENSIONS, true)) {
            return false;
        }
        if ($extension === 'pdf') {
            return self::pdftotext_path() !== null;
        }
        return class_exists('\ZipArchive');
    }

    /**
     * Extract the text of a stored file.
     *
     * @param \stored_file $file The file.
     * @param string       $extension Lower-case extension.
     * @param int          $maxbytes Output cap in bytes.
     * @return string Plain text (UTF-8, may be truncated to $maxbytes).
     * @throws \moodle_exception When the file is too large or cannot be read.
     */
    public static function extract(\stored_file $file, string $extension, int $maxbytes): string {
        if ((int) $file->get_filesize() > self::MAX_INPUT_BYTES) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', 'File is too large to read as text (max 20 MB).');
        }
        $path = $file->copy_content_to_temp('local_aiconnect');
        if (!$path) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', 'File could not be read.');
        }
        try {
            $text = $extension === 'pdf'
                ? self::pdf($path, $maxbytes)
                : self::zipped_xml($path, $extension, $maxbytes);
        } finally {
            @unlink($path);
        }
        $text = preg_replace("/[ \t]+/u", ' ', $text) ?? $text;
        $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;
        return trim($text);
    }

    /**
     * Text of a DOCX / PPTX / ODT / ODP package.
     *
     * @param string $path Temp file.
     * @param string $extension Extension.
     * @param int    $maxbytes Output cap.
     * @return string
     */
    private static function zipped_xml(string $path, string $extension, int $maxbytes): string {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', 'Document could not be opened.');
        }
        $parts = [];
        if ($extension === 'docx') {
            $parts = ['word/document.xml'];
        } else if ($extension === 'odt' || $extension === 'odp') {
            $parts = ['content.xml'];
        } else {
            $slides = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match('~^ppt/slides/slide(\d+)\.xml$~', $name, $m)) {
                    $slides[(int) $m[1]] = $name;
                }
            }
            ksort($slides);
            $parts = array_values($slides);
        }
        $out = '';
        foreach ($parts as $part) {
            $stat = $zip->statName($part);
            if (!$stat || (int) $stat['size'] > self::MAX_XML_BYTES) {
                continue;
            }
            $xml = $zip->getFromName($part);
            if ($xml === false) {
                continue;
            }
            $out .= self::xml_to_text($xml) . "\n\n";
            if (strlen($out) >= $maxbytes) {
                break;
            }
        }
        $zip->close();
        return $out;
    }

    /**
     * Paragraph-aware text of an office XML part (no entity expansion, no network).
     *
     * @param string $xml XML.
     * @return string
     */
    private static function xml_to_text(string $xml): string {
        // Paragraph / line / slide-text boundaries become new lines, tabs spaces.
        $xml = preg_replace('~</(w:p|a:p|text:p|text:h)>~', "\n", $xml) ?? $xml;
        $xml = preg_replace('~<(w:br|w:cr|text:line-break)\b[^>]*/>~', "\n", $xml) ?? $xml;
        $xml = preg_replace('~<(w:tab|text:tab)\b[^>]*/>~', ' ', $xml) ?? $xml;
        $text = strip_tags($xml);
        return html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * Text of a PDF through pdftotext (array command — no shell).
     *
     * @param string $path Temp file.
     * @param int    $maxbytes Output cap.
     * @return string
     */
    private static function pdf(string $path, int $maxbytes): string {
        $bin = self::pdftotext_path();
        if ($bin === null || !function_exists('proc_open')) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', 'PDF text reading is not available on this site.');
        }
        $proc = proc_open([$bin, '-q', '-enc', 'UTF-8', '-nopgbrk', $path, '-'], [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ], $pipes);
        if (!is_resource($proc)) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', 'PDF text reading failed.');
        }
        stream_set_blocking($pipes[1], false);
        $out = '';
        $deadline = microtime(true) + self::PDF_TIMEOUT;
        while (!feof($pipes[1]) && strlen($out) < $maxbytes + 4) {
            if (microtime(true) > $deadline) {
                break;
            }
            $read = [$pipes[1]];
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 1) > 0) {
                $chunk = fread($pipes[1], 65536);
                if ($chunk !== false) {
                    $out .= $chunk;
                }
            }
        }
        fclose($pipes[1]);
        $status = proc_get_status($proc);
        if (!empty($status['running'])) {
            proc_terminate($proc, 9);
        }
        proc_close($proc);
        return $out;
    }

    /**
     * Absolute path of an executable pdftotext, or null.
     *
     * @return string|null
     */
    private static function pdftotext_path(): ?string {
        foreach (self::PDFTOTEXT_PATHS as $path) {
            if (@is_executable($path)) {
                return $path;
            }
        }
        return null;
    }
}
