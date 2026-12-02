<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;

class RegisterService
{
    public function register(Request $request): array
    {
        return [false, [403, __('Registration has closed')]];
    }
}
