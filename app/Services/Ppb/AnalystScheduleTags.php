<?php

namespace App\Services\Ppb;

use Illuminate\Support\Facades\{DB, Schema};

final class AnalystScheduleTags
{
    public static function options(): array
    {
        return Schema::hasTable('ppb_analyst_tag_links')
            ? DB::table('ppb_analyst_tags')->orderBy('id')->pluck('name', 'id')->all()
            : [];
    }

    public static function forAnalysts(array $ids): array
    {
        return DB::table('ppb_analyst_tag_links')->whereIn('analyst_id', $ids)->get()
            ->groupBy('analyst_id')->map(fn ($rows) => $rows->pluck('tag_id')->all())->all();
    }

    // Called inside the analyst write transaction. Older forms omit the settings entirely.
    public static function save(int $analystId, array $settings): void
    {
        if (!array_key_exists('schedule_visible', $settings)) {
            return;
        }
        DB::table('ppb_analysts')->where('id', $analystId)->update(['schedule_visible'=>$settings['schedule_visible']]);
        $ids = $settings['schedule_tags'] ?? [];
        if (filled($settings['new_schedule_tag'] ?? null)) {
            $name = trim($settings['new_schedule_tag']);
            DB::table('ppb_analyst_tags')->upsert([['name'=>$name]], ['name'], ['name']);
            $ids[] = DB::table('ppb_analyst_tags')->where('name', $name)->value('id');
        }
        DB::table('ppb_analyst_tag_links')->where('analyst_id', $analystId)->delete();
        DB::table('ppb_analyst_tag_links')->insert(array_map(
            fn ($id) => ['analyst_id'=>$analystId, 'tag_id'=>$id], array_unique($ids)
        ));
    }
}
