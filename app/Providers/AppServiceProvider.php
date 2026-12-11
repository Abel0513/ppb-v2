<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use App\Services\Ppb\Line\{LineSession, LineAuthException};

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(\App\Services\Ppb\Line\LongNumberWp::class, \App\Services\Ppb\Line\HttpLongNumberWp::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('ppb-line-draft',function(Request $request){try{$a=app(LineSession::class)->analyst($request);return Limit::perMinute(90)->by('draft-analyst:'.$a->id);}catch(LineAuthException $e){return Limit::perMinute(20)->by('draft-ip:'.$request->ip());}});
        RateLimiter::for('ppb-line-auth', fn (Request $request) => Limit::perMinute(20)->by('ip:'.$request->ip()));
        RateLimiter::for('ppb-line-portal', function (Request $request) {
            if (!config('ppb_line.enabled')) return Limit::perMinute(60)->by('ip:'.$request->ip());
            try {
                // Do not trust the session ID alone, and do not grant controller authority here.
                $analyst = app(LineSession::class)->analyst($request);
                return Limit::perMinute(120)->by('analyst:'.$analyst->id);
            } catch (LineAuthException $e) {
                return Limit::perMinute(60)->by('ip:'.$request->ip());
            }
        });
    }
}
