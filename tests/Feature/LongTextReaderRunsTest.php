<?php
namespace Tests\Feature;
use App\Services\Ppb\Line\LongTextReader;
use Tests\TestCase;
class LongTextReaderRunsTest extends TestCase
{
    private function runs(string $xml,string $ns):string{$d=new \DOMDocument;$d->loadXML($xml,LIBXML_NONET);return (new \ReflectionMethod(LongTextReader::class,'runs'))->invoke(new LongTextReader,$d->documentElement,$ns);}
    public function test_docx_runs_preserve_soft_break_tab_and_hyphen_but_not_codes():void
    {
        $ns='http://schemas.openxmlformats.org/wordprocessingml/2006/main';$xml='<w:p xmlns:w="'.$ns.'"><w:r><w:t>小標題</w:t><w:br/><w:t>內文</w:t><w:tab/><w:t>接續</w:t><w:noBreakHyphen/><w:t>尾</w:t><w:br w:type="page"/><w:instrText>FIELD</w:instrText><w:delText>DELETED</w:delText></w:r></w:p>';self::assertSame("小標題\n內文 接續-尾",$this->runs($xml,$ns));
    }
    public function test_odt_runs_preserve_linebreak_and_space_counts():void
    {
        $ns='urn:oasis:names:tc:opendocument:xmlns:text:1.0';self::assertSame("小標題\n內文   接續 尾",$this->runs('<text:p xmlns:text="'.$ns.'">小標題<text:line-break/>內文<text:s text:c="3"/>接續<text:tab/>尾</text:p>',$ns));
    }
    public function test_odt_space_expansion_is_bounded():void
    {
        $ns='urn:oasis:names:tc:opendocument:xmlns:text:1.0';$this->expectException(\Illuminate\Validation\ValidationException::class);$this->runs('<text:p xmlns:text="'.$ns.'"><text:s text:c="999999999"/></text:p>',$ns);
    }
    public function test_pdf_joins_only_after_full_physical_lines_and_keeps_structural_boundaries():void
    {
        $f=new \ReflectionMethod(LongTextReader::class,'joinPdfWraps');$r=new LongTextReader;$full=str_repeat('文',25);$text=$full."\n".$full."\n末尾\n短標\n".$full."\n\n▍小標\n".$full."\n本場推薦：大分\n".$full."。\n保留";self::assertSame($full.$full."末尾\n短標\n".$full."\n\n▍小標\n".$full."\n本場推薦：大分\n".$full."。\n保留",$f->invoke($r,$text));
    }
    public function test_unicode_blank_edges_are_removed_but_body_blanks_are_preserved():void
    {
        self::assertSame("  原稿  \n　\n正文",(new LongTextReader)->text("　\n\u{FEFF}\u{200B}\n  原稿  \r\n　\r正文\n\u{00A0}"));
    }
}
