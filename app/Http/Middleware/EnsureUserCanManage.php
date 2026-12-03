<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserCanManage
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        $user = $request->user();

        // Unauthenticated users must log in.
        if (! $user) {
            return redirect()->route('login');
        }

        // Deactivated users must immediately lose
        // access to management functionality.
        if (! $user->is_active) {
            auth()->logout();

            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()
                ->route('login')
                ->withErrors([
                    'email' => 'Your account has been deactivated.',
                ]);
        }

        // Only active administrators can access
        // management functionality.
        abort_unless(
            in_array(
                $user->role,
                [
                    User::ROLE_SITE_ADMIN,
                    User::ROLE_ORGANISATION_ADMIN,
                ],
                true
            ),
            403,
            'You are not authorised to access management pages.'
        );

        return $next($request);
    }
}
