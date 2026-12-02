<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class CheckAppAuth
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next, ...$roles): Response
    {
        // Check Auth or session
        $userId = Auth::check() ? Auth::id() : session('user_id');

        if (!$userId) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['error' => 'Unauthorized'], 401);
            }
            return redirect()->route('login');
        }

        // Always reload fresh user, roles, and direct permissions from DB so RBAC edits take effect immediately
        $user = User::with(['roles', 'permissions'])->find($userId);
        if (!$user) {
            session()->flush();
            Auth::logout();
            return redirect()->route('login');
        }

        $user->refreshPermissionState();

        if ($user->is_blocked) {
            session()->flush();
            Auth::logout();
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['error' => 'Account is blocked'], 403);
            }
            return redirect()->route('login')->with('danger', 'Your account has been blocked. Please contact the administrator.');
        }

        $effectiveRoleSlug = method_exists($user, 'effectiveRoleSlug')
            ? $user->effectiveRoleSlug()
            : (string) $user->role;

        // Sync session details
        session([
            'user_id' => $user->id,
            'username' => $user->username,
            'role' => $effectiveRoleSlug,
            'email' => $user->email,
        ]);

        if (!Auth::check() || Auth::id() !== $user->id) {
            Auth::login($user);
        } else {
            Auth::setUser($user);
        }

        // Role check if explicitly specified
        if (!empty($roles)) {
            $allowedRoles = array_map(fn ($r) => strtolower(trim((string) $r)), is_array($roles) ? $roles : explode(',', (string) $roles));
            $hasAccess = false;

            if ($user->isAdminRole() && in_array('admin', $allowedRoles, true)) {
                $hasAccess = true;
            } elseif (method_exists($user, 'hasRole') && $user->roles->isNotEmpty()) {
                $spatieVariants = [];
                foreach ($allowedRoles as $roleToCheck) {
                    $spatieVariants[] = $roleToCheck;
                    if ($roleToCheck === 'admin') {
                        $spatieVariants[] = 'Admin';
                    } elseif ($roleToCheck === 'manager') {
                        $spatieVariants[] = 'Manager';
                    } elseif ($roleToCheck === 'line_manager') {
                        $spatieVariants[] = 'Line Manager';
                        $spatieVariants[] = 'line_manager';
                    } elseif (in_array($roleToCheck, ['user', 'employee'], true)) {
                        $spatieVariants[] = 'Employee';
                    }
                }
                if ($user->hasAnyRole(array_unique($spatieVariants))) {
                    $hasAccess = true;
                }
            } else {
                // Fallback only when no Spatie roles exist (unseeded isolated tests)
                $hasAccess = in_array(strtolower(trim((string) $user->role)), $allowedRoles, true);
            }

            if (!$hasAccess) {
                if ($request->expectsJson() || $request->is('api/*')) {
                    return response()->json(['error' => 'Unauthorized access.'], 403);
                }
                abort(403, 'Unauthorized access.');
            }
        }

        return $next($request);
    }
}
