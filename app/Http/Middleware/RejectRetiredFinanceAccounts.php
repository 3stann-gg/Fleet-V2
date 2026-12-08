<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RejectRetiredFinanceAccounts
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->isRetiredFinanceAccount()) {
            return $next($request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => false,
                'message' => 'This account is inactive.',
                'code' => 'ACCOUNT_INACTIVE',
            ], 403);
        }

        return redirect()->route('login')->withErrors(['email' => 'This account is inactive. Contact an IT Admin (Super Admin).']);
    }
}
