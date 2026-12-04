<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\Notice;
use Illuminate\Http\Request;

class NoticeController extends Controller
{
    public function fetch(Request $request)
    {
        $data = $request->validate(['current' => ['sometimes', 'integer', 'between:1,10000']]);
        $notices = Notice::orderBy('sort', 'ASC')
            ->orderBy('id', 'DESC')
            ->where('show', true)
            ->paginate(5, ['*'], 'current', (int) ($data['current'] ?? 1));

        return $this->paginate($notices)->header('Cache-Control', 'no-store, private');
    }
}
