<?php
namespace Tests\Feature;

use App\Services\Ppb\Line\LongTextReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LongTextReaderTest extends TestCase
{
    private function archive(string $extension,array $parts): UploadedFile
    {
        $path=tempnam(sys_get_temp_dir(),'ppb-liff-zip-');
        try {$zip=new \ZipArchive;$zip->open($path,\ZipArchive::OVERWRITE);foreach($parts as $name=>$data)$zip->addFromString($name,$data);$zip->close();$bytes=file_get_contents($path);}
        finally {unlink($path);}
        return UploadedFile::fake()->createWithContent('analysis.'.$extension,$bytes);
    }
    public function test_valid_docx_odt_and_txt_extract_only_local_plain_text(): void
    {
        $reader=new LongTextReader;
        $docx=$this->archive('docx',['[Content_Types].xml'=>'<Types/>','word/document.xml'=>'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>第一段</w:t></w:r></w:p><w:p><w:r><w:t>第二段</w:t></w:r></w:p></w:body></w:document>']);
        self::assertSame("第一段\n第二段",$reader->read($docx));
        $odt=$this->archive('odt',['mimetype'=>'application/vnd.oasis.opendocument.text','content.xml'=>'<o:document xmlns:o="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><text:p>ODT 純文字</text:p></o:document>']);
        self::assertSame('ODT 純文字',$reader->read($odt));
        self::assertSame('0',$reader->read(UploadedFile::fake()->createWithContent('analysis.txt','0')));
    }
    public static function invalidText(): array {return [[""],["\0private"],["\xff"],[str_repeat('a',60001)]];}
    #[DataProvider('invalidText')]
    public function test_empty_binary_and_oversize_text_fail_closed(string $text): void
    {
        $this->expectException(ValidationException::class);(new LongTextReader)->text($text);
    }
    public function test_archive_entity_and_compressed_bomb_are_rejected_independently(): void
    {
        $file=$this->archive('docx',['[Content_Types].xml'=>'<Types/>','word/document.xml'=>'<!DOCTYPE x [<!ENTITY secret SYSTEM "file:///etc/passwd">]><x>&secret;</x>']);
        $this->expectException(ValidationException::class);(new LongTextReader)->read($file);
    }
    public function test_zip_expansion_limit_rejects_small_compressed_bomb(): void
    {
        $file=$this->archive('docx',['[Content_Types].xml'=>'<Types/>','word/document.xml'=>str_repeat('a',2097153)]);
        $this->expectException(ValidationException::class);(new LongTextReader)->read($file);
    }
    public static function encodedDoctypeCases(): array
    {
        return [['UTF-8',false],['UTF-8',true],['UTF-16LE',false],['UTF-16LE',true],['UTF-16BE',false],['UTF-16BE',true]];
    }
    #[DataProvider('encodedDoctypeCases')]
    public function test_dom_doctype_is_rejected_in_all_supported_xml_encodings(string $encoding,bool $bom): void
    {
        // Same valid document with an unused internal entity: without the DOM guard,
        // UTF-16 bypasses the byte regex and would otherwise produce valid plain text.
        $xml='<?xml version="1.0" encoding="'.$encoding.'"?><!DOCTYPE w:document [<!ENTITY unused "ENTITY_MARKER">]><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Safe visible text</w:t></w:r></w:p></w:body></w:document>';
        $bytes=mb_convert_encoding($xml,$encoding,'UTF-8');
        if($bom)$bytes=match($encoding){'UTF-8'=>"\xef\xbb\xbf",'UTF-16LE'=>"\xff\xfe",'UTF-16BE'=>"\xfe\xff"}.$bytes;
        $file=$this->archive('docx',['[Content_Types].xml'=>'<Types/>','word/document.xml'=>$bytes]);
        $this->expectException(ValidationException::class);
        (new LongTextReader)->read($file);
    }
    public function test_extension_and_content_signature_are_both_required(): void
    {
        $this->expectException(ValidationException::class);(new LongTextReader)->read(UploadedFile::fake()->createWithContent('analysis.pdf','not a PDF'));
    }
    public function test_forbidden_extension_is_not_parsed(): void
    {
        $this->expectException(ValidationException::class);(new LongTextReader)->read(UploadedFile::fake()->createWithContent('analysis.php','<?php echo "do not run";'));
    }
    public function test_original_file_size_limit(): void
    {
        $this->expectException(ValidationException::class);(new LongTextReader)->read(UploadedFile::fake()->createWithContent('analysis.txt',str_repeat('x',LongTextReader::MAX_BYTES+1)));
    }
    public function test_pdf_parser_is_bounded_or_explicitly_unavailable(): void
    {
        // Valid, unencrypted text PDF. No URL or shell; real parser when installed.
        config(['ppb_line.pdftotext_binary'=>'/usr/bin/pdftotext','ppb_line.prlimit_binary'=>'/usr/bin/prlimit']);
        $objects=['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
        $stream="BT /F1 12 Tf 30 200 Td (PDF plain text) Tj ET\n";$objects[]='<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream';
        $pdf="%PDF-1.4\n";$offsets=[0];foreach($objects as $i=>$object){$offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n".$object."\nendobj\n";}
        $xref=strlen($pdf);$pdf.="xref\n0 6\n0000000000 65535 f \n";foreach(array_slice($offsets,1) as $offset)$pdf.=sprintf("%010d 00000 n \n",$offset);
        $pdf.="trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
        if(!is_executable('/usr/bin/pdftotext')||!is_executable('/usr/bin/prlimit'))$this->expectException(ValidationException::class);
        $text=(new LongTextReader)->read(UploadedFile::fake()->createWithContent('analysis.pdf',$pdf));
        self::assertSame("PDF plain text\n\n",$text);
    }
}
