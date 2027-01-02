<?php
namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Labor\{LaborProfileEditor, LaborProfile};
use Illuminate\Http\Request;

/** Owner-only JSON dialog. Never flash private inputs or return storage paths. */
final class AnalystLaborController
{
    public function __construct(private LaborProfileEditor $editor) {}

    public function show(Request $request, int $id)
    {
        return $this->editor->show($request, LaborProfile::forRoute($request), $id);
    }

    public function save(Request $request, int $id)
    {
        return $this->editor->save($request, LaborProfile::forRoute($request), $id);
    }

    public function upload(Request $request, int $id, string $side)
    {
        return $this->editor->upload($request, LaborProfile::forRoute($request), $id, $side);
    }

    public function image(Request $request, int $id, string $side)
    {
        return $this->editor->image($request, LaborProfile::forRoute($request), $id, $side);
    }
}
