<?php
namespace App\Services\Ppb\Line;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

class LongTextReader
{
    public const MAX_BYTES = 5242880;
    public const MAX_CHARS = 60000;

    private function reject(bool $empty = false): never
    {
        $exception = $empty ? EmptyLongText::class : ValidationException::class;
        throw $exception::withMessages(['file' => '檔案無法安全轉為純文字；請使用有效 docx／odt／UTF-8 txt／可擷取文字的 pdf（最多 5 MiB、60,000 字）。']);
    }

    public function text(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8') || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)) $this->reject();
        if(mb_strlen($text)>self::MAX_CHARS)$this->reject();
        $text = LongTextFormatter::normalize($text);
        if (trim($text) === '') $this->reject(true);
        if (!mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0") || mb_strlen($text) > self::MAX_CHARS) $this->reject();
        return $text;
    }

    public function read(UploadedFile $file): string
    {
        if (!$file->isValid() || $file->getSize() > self::MAX_BYTES) $this->reject();
        $extension = strtolower($file->getClientOriginalExtension());
        if (!in_array($extension, ['docx', 'odt', 'txt', 'pdf'], true)) $this->reject();
        if ($file->getSize() === 0) $this->reject(true);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        if ($extension === 'txt') {
            if (!in_array($mime, ['text/plain', 'application/octet-stream'], true)) $this->reject();
            return $this->text((string) file_get_contents($file->getRealPath()));
        }
        if ($extension === 'pdf') {
            if ($mime !== 'application/pdf' || file_get_contents($file->getRealPath(), false, null, 0, 5) !== '%PDF-') $this->reject();
            $binary = (string) config('ppb_line.pdftotext_binary');
            $limit = (string) config('ppb_line.prlimit_binary');
            if (!str_starts_with($binary, '/') || !str_starts_with($limit, '/') || !is_executable($binary) || !is_executable($limit)) $this->reject();
            // No shell, URLs, persistent upload or external fetch. CPU/address-space/output/time bounded.
            $process = new Process([$limit, '--as=268435456', '--cpu=8', '--', $binary, '-enc', 'UTF-8', '-nopgbrk', $file->getRealPath(), '-']);
            $process->setTimeout(10);
            $out = '';
            $errorBytes = 0;
            try {
                $process->run(function ($type, $chunk) use (&$out, &$errorBytes) {
                    if ($type === Process::OUT) {
                        $out .= $chunk;
                        if (strlen($out) > self::MAX_CHARS * 4) $this->reject();
                    } else { $errorBytes += strlen($chunk); if ($errorBytes > 65536) $this->reject(); }
                });
                if (!$process->isSuccessful()) $this->reject();
            } catch (\Throwable $e) { $this->reject(); }
            finally { if ($process->isRunning()) $process->stop(0); }
            return $this->text($this->joinPdfWraps($out));
        }
        if (!class_exists(\ZipArchive::class) || !in_array($mime, ['application/zip', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.oasis.opendocument.text'], true)) $this->reject();
        $zip = new \ZipArchive;
        if ($zip->open($file->getRealPath(), \ZipArchive::RDONLY) !== true) $this->reject();
        try {
            if ($zip->numFiles > 200) $this->reject();
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $total += $entry['size'];
                if ($total > 10485760 || $entry['size'] > 2097152 || preg_match('/vbaProject|\.bin$/i', $entry['name'])) $this->reject();
            }
            $name = $extension === 'docx' ? 'word/document.xml' : 'content.xml';
            if ($extension === 'docx' && $zip->locateName('[Content_Types].xml') === false) $this->reject();
            if ($extension === 'odt' && $zip->getFromName('mimetype', 100) !== 'application/vnd.oasis.opendocument.text') $this->reject();
            $xml = $zip->getFromName($name, 2097153);
            if (!is_string($xml) || strlen($xml) > 2097152 || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) $this->reject();
            $previous = libxml_use_internal_errors(true);
            try {
                $doc = new \DOMDocument;
                if (!$doc->loadXML($xml, LIBXML_NONET)) $this->reject();
                if ($doc->doctype !== null) $this->reject();
                $xpath = new \DOMXPath($doc);
                $namespace = $extension === 'docx' ? 'http://schemas.openxmlformats.org/wordprocessingml/2006/main' : 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';
                $xpath->registerNamespace('t', $namespace);
                $parts = [];
                foreach ($xpath->query('//t:p | //t:h') as $node) $parts[] = $this->runs($node,$namespace);
                return $this->text(implode("\n", $parts));
            } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
        } finally { $zip->close(); }
    }

private function runs(\DOMNode $n, string $ns): string {
    $o = '';
    foreach ($n->childNodes as $c) {
        if ($c instanceof \DOMText) { $o .= $c->data; continue; }
        if (!$c instanceof \DOMElement) continue;
        switch ($c->localName) {
            case 'br': if ($c->getAttributeNS($ns, 'type') !== 'page') $o .= "\n"; break;   // docx soft break
            case 'line-break': $o .= "\n"; break;                                           // odt
            case 'tab': $o .= ' '; break;
            case 's': $count=max(1,(int)$c->getAttributeNS($ns,'c')); if($count>self::MAX_CHARS)$this->reject();$o.=str_repeat(' ',$count);break;
            case 'noBreakHyphen': $o .= '-'; break;
            case 'instrText': case 'delText': case 'rPr': case 'pPr': break;               // field codes / deleted text / properties
            default: $o .= $this->runs($c, $ns);
        }
    }
    if(mb_strlen($o)>self::MAX_CHARS)$this->reject();
    return $o;
}

private function joinPdfWraps(string $text): string {
    $lines = explode("\n", $text); $out = []; $physLen = 0;
    $max = max(array_map(fn($l) => mb_strlen(trim($l)), $lines)); // visual width ≈ longest line
    foreach ($lines as $l) {
        $prev = $out ? end($out) : null; $t = trim($l);
        $wrap = $prev !== null && trim($prev) !== '' && $t !== ''
            && $physLen >= 0.85 * $max                              // previous line filled the visual width
            && !preg_match('/[。！？!?：:」』）)】\]；;]$/u', trim($prev))     // and is not a finished sentence
            && !preg_match('/^(?:▍|本場推薦|運彩編號|賽事時間|文[\/／]|[#＃]|[—－─━\-]{3,})/u', $t);
        if ($wrap) $out[count($out) - 1] = rtrim($prev).$t; else $out[] = $l;
        $physLen = mb_strlen($t);
    }
    return implode("\n", $out);
}

}
