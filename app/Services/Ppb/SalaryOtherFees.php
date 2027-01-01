<?php
namespace App\Services\Ppb;

use App\Services\Ppb\Labor\PayrollMonths;
use Illuminate\Support\Facades\{DB,Schema};

/** Native analyst identity + salary month; independent of evaluation caches and issued PDFs. */
final class SalaryOtherFees
{
    public function ready(): bool { return Schema::hasTable('ppb_salary_other_fees'); }
    public function rows(int $analyst,string $month): array
    {
        if(!$this->ready())return [];
        return DB::table('ppb_salary_other_fees')->where('analyst_id',$analyst)->where('salary_month',$month)->orderBy('id')->get()
            ->map(fn($r)=>['id'=>(int)$r->id,'title'=>$r->title,'amount'=>(int)$r->amount,'include_in_labor'=>(bool)$r->include_in_labor,'revision'=>(int)$r->revision])->all();
    }
    public function totals(string $month): array
    {
        if(!$this->ready())return [];
        return DB::table('ppb_salary_other_fees')->where('salary_month',$month)->groupBy('analyst_id')
            ->selectRaw('analyst_id, SUM(amount) AS total, SUM(CASE WHEN title = ? THEN amount ELSE 0 END) AS admin_fee', ['行政費'])
            ->get()->keyBy('analyst_id')->all();
    }
    public function salaryRow(array $row,array $subject,int $total,string $month): array
    {
        $row['other_amount']=$total;
        $row['other_url']=route('ppb.rating.other.index',['type'=>$subject['type'],'id'=>$subject['id']]);
        if (is_numeric($row['total_salary'])) {
            // Add other fees to the signed components, before flooring the final amount.
            $base = $row['signed_base'] ?? ($month < PayrollMonths::ZERO_PAY_FROM ? (int) $row['total_salary']
                : $row['short_analysis'] + $row['long_analysis'] + $row['video_fee'] + $row['late_amount'] + $row['absent_amount']);
            $row['total_salary'] = PayrollMonths::analystAmount($month, $base + $total);
        }
        return $row;
    }
}
