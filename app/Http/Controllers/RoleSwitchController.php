<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Lets a person who holds several roles choose which one they are acting as. Only roles the account really holds are accepted. */
class RoleSwitchController extends Controller
{
    public function __invoke(Request $request, string $role): RedirectResponse
    {
        $user = $request->user();
        $target = Role::tryFrom($role);
        abort_unless($target && $user->hasRole($target->value), 403);
        $from = $user->activeRole()?->value;
        $request->session()->put('active_role', $target->value);
        Audit::log('user.role_switched', $user, ['role' => $from], ['role' => $target->value], null, $user);

        return redirect('/portal')->with('status', 'You are now acting as '.$target->getLabel().'.');
    }
}
