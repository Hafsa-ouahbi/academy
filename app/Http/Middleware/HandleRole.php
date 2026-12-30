<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HandleRole
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        $allowedRoles = array_filter(array_map('trim', $roles));

        if (! $user || $allowedRoles === [] || ! method_exists($user, 'hasAnyRole') || ! $user->hasAnyRole($allowedRoles)) {
            return redirect('/dashboard');
        }

        return $next($request);
    }
}
