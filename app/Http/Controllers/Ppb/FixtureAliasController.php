<?php

namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Fixtures\FixtureIdentity;
use App\Services\Ppb\Schedule\JbotTeam;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FixtureAliasController
{
    public function index()
    {
        return view('ppb.fixture-aliases', [
            'aliases' => DB::table('ppb_fixture_aliases')->orderBy('league')->get(),
            'pending' => DB::table('ppb_fixture_events')->whereNotNull('reason')->orderByDesc('updated_at')->paginate(30),
        ]);
    }

    public function save(Request $request)
    {
        $data = $request->validate(['sport' => 'required|string|max:30', 'league' => 'required|string|max:80', 'alias' => 'required|string|max:100', 'canonical' => 'required|string|max:100']);
        $data['sport'] = FixtureIdentity::sport($data['sport'], $data['league']);
        $data['league'] = FixtureIdentity::league($data['sport'], $data['league']);
        $alias = JbotTeam::key($data['alias']);
        $canonical = JbotTeam::key($data['canonical']);
        DB::transaction(function () use ($data, $alias, $canonical) {
            $rows = DB::table('ppb_fixture_aliases')->where('sport', $data['sport'])->where('league', $data['league'])->lockForUpdate()->get();
            if (! $alias || ! $canonical || $alias === $canonical || $rows->contains(fn ($r) => in_array(JbotTeam::key($r->alias), [$alias, $canonical], true) || JbotTeam::key($r->canonical) === $alias)) {
                throw ValidationException::withMessages(['alias' => '別名重複或對照衝突，請核對後再新增。']);
            }
            DB::table('ppb_fixture_aliases')->insert($data);
        });

        return back()->with('status', '已新增隊名別名');
    }

    public function delete(int $id)
    {
        DB::table('ppb_fixture_aliases')->where('id', $id)->delete();

        return back()->with('status','已移除隊名別名');
    }
}
