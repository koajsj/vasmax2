<?php

namespace App\Http\Controllers\Portal;

use App\Services\Auth\AccountInvitations;
use App\Services\Auth\WebCredentials;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class RegistrationController
{
    public function show(Request $request)
    {
        return $request->user()
            ? redirect()->route('portal.account')
            : response()->view('portal.register');
    }

    public function store(Request $request, AccountInvitations $invitations): RedirectResponse
    {
        if ($request->user()) {
            return redirect()->route('portal.account');
        }
        $input = $request->validate([
            'invitation_code' => ['required', 'string', 'regex:/\A[0-9a-f]{48}\z/'],
            'username' => ['required', 'string', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{2,63}\z/'],
            'password' => WebCredentials::passwordRules(),
        ]);
        try {
            $user = $invitations->redeem(
                $input['invitation_code'], strtolower($input['username']), $input['password'], $request->ip(),
            );
        } catch (UniqueConstraintViolationException) {
            $user = null;
        }
        if (!$user) {
            return redirect()->route('portal.register')
                ->withErrors(['portal' => '无法完成注册，请核对邀请码或更换用户名后重试。'])
                ->withInput(['username' => $input['username']]);
        }
        return redirect()->route('portal.account')->with('status', '注册成功，请使用新账号登录。');
    }
}
