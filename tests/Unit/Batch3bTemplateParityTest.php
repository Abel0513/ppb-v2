<?php
namespace Tests\Unit;
use PHPUnit\Framework\TestCase;
/** Golden literal CSS from the owner-provided legacy templates, not redesigned styles. */
final class Batch3bTemplateParityTest extends TestCase {
 public function test_old_template_styles_are_byte_identical_and_rating_uses_only_supplied_css():void {
  preg_match('/<style>(.*?)<\/style>/s',file_get_contents(__DIR__.'/../../resources/views/ppb/legacy-admin/videos.blade.php'),$m);self::assertSame('65b4e38e8d83d099c2f427867ab9451b6aa6639d4065fd1778da4f874b247dde',hash('sha256',$m[1]));
  preg_match('/<style>(.*?)<\/style>/s',file_get_contents(__DIR__.'/../../resources/views/ppb/legacy-admin/analyst-list.blade.php'),$m);self::assertSame('e55b65eb4863bef4226fb6077ed399b838123951b401b3d9cc650e98b6d5e8d1',hash('sha256',$m[1]));
  self::assertSame('703a1a6b3ea4a641ec0a160ed228b8ba4c65384279c4843e5ab3e5bc175cc7cf',hash_file('sha256',__DIR__.'/../../public/assets/ppb/ppb-schedule-dialogs.css'));
 }
}
