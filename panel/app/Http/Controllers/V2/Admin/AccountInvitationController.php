<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\Auth\AccountInvitations;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AccountInvitationController extends Controller
{
    public function index(Request $request, AccountInvitations $invitations)
    {
        $data = $request->validate(['page' => ['sometimes', 'integer', 'between:1,10000']]);
        return $this->success($invitations->page((int) ($data['page'] ?? 1)));
    }

    public function store(Request $request, AccountInvitations $invitations)
    {
        $data = $request->validate([
            'plan_id' => ['nullable', 'integer', Rule::exists('v2_plan', 'id')->whereNull('archived_at')],
        ]);
        $planId = isset($data['plan_id']) ? (int) $data['plan_id'] : null;
        return $this->success($invitations->issue((int) $request->user()->id, $planId))
            ->header('Cache-Control', 'private, no-store');
    }

    public function destroy(int $id, AccountInvitations $invitations)
    {
        abort_unless($invitations->revoke($id), 409, '邀请码已使用、已撤销或已过期。');
        return $this->success(true);
    }
}
