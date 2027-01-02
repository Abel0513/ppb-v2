<?php

namespace Tests\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Crypt, DB, Schema, Storage};

trait SignerFixture
{
    private function signerDetails(string $name): array
    {
        return ['name'=>$name, 'phone'=>'0900000000', 'identity_number'=>'SYNTHETIC',
            'registered_address'=>'戶籍路', 'mailing_address'=>'通訊路', 'account'=>'',
            'payment_method'=>'cash', 'nationality'=>'domestic'];
    }

    private function completeSigner(string $type = 'analyst', int $id = 7): void
    {
        $table = "ppb_{$type}_labor_details";
        if (!Schema::hasTable($table)) {
            $prefix = $type === 'staff' ? '2026_12_31_000047' : '2026_12_26_000036';
            (require database_path("migrations/{$prefix}_create_{$table}.php"))->up();
        }
        $name = DB::table($type === 'staff' ? 'ppb_staff' : 'ppb_analysts')->find($id)->name;
        $data = [$type.'_id'=>$id, 'details_encrypted'=>Crypt::encryptString(json_encode($this->signerDetails($name)))];
        foreach (['front','back'] as $side) {
            $path = $data[$side.'_path'] = "$type/$id/$side.png";
            Storage::disk('labor_private')->put($path, UploadedFile::fake()->image('example.png', 96, 60)->get());
        }
        DB::table($table)->insert($data);
    }
}
