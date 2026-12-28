<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;

final class PpbLaborPrivate
{
    public function handle(Request $request, Closure $next)
    {
        if (!$request->is('labor-sign', 'labor-sign/*', 'labor-salary', 'labor-salary/*', 'labor-report', 'labor-report/*', 'admin/labor-reports', 'admin/labor-reports/*')) return $next($request);
        config(['session.secure'=>true]);
        try { $response = $next($request); }
        catch (\Illuminate\Validation\ValidationException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            $response = app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->render($request, $e);
        }
        catch (\Throwable) { $response = response()->json(['message'=>'目前無法完成，請稍後再試。'],503); }
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // Only authorized PDF responses may be embedded by our own preview dialog.
        $staffPreview=$request->routeIs('ppb.labor.staff.document') && $request->route('action')==='preview';
        $pdfPreview=($staffPreview || $request->routeIs('ppb.staff-doc.show','ppb.labor.preview','ppb.labor-sign.document','ppb.labor.salary.preview','ppb.labor-salary.document','ppb.labor-report.document'))
            && in_array($response->getStatusCode(),[200,206],true) && $response->headers->get('Content-Type')==='application/pdf';
        $response->headers->set('X-Frame-Options', $pdfPreview?'SAMEORIGIN':'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors ".($pdfPreview?"'self'":"'none'"));
        return $response;
    }
}
