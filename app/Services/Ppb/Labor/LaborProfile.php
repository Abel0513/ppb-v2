<?php

namespace App\Services\Ppb\Labor;

use App\Services\Ppb\StaffPayroll;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};

/** Only the named owner routes select the identity namespace, never a submitted field. */
enum LaborProfile: string
{
    case Analyst = 'analyst';
    case Staff = 'staff';

    public static function forRoute(Request $request): self
    {
        $profile = match (true) {
            $request->routeIs('ppb.analysts.labor.*') => self::Analyst,
            $request->routeIs('ppb.staff.labor.*') => self::Staff,
            default => abort(404),
        };
        abort_unless(Schema::hasTable($profile->table()), 503, '勞報資料表尚未建立，請依 migration 閘門處理。');
        return $profile;
    }

    public function key(): string
    {
        return $this->value.'_id';
    }

    public function table(): string
    {
        return 'ppb_'.$this->value.'_labor_details';
    }

    public function person(int $id, bool $lock = false): object
    {
        $query = $this === self::Staff
            ? DB::table('ppb_staff')->whereIn('category', array_keys(StaffPayroll::TYPES))
            : DB::table('ppb_analysts');
        return $query->where('id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail(['id', 'name']);
    }

    public function details(int $id): ?object
    {
        return DB::table($this->table())->where($this->key(), $id)->first();
    }
}
