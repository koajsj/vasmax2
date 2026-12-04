<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\NoticeSave;
use App\Models\Notice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NoticeController extends Controller
{
    public function fetch(Request $request)
    {
        return $this->success(
            Notice::orderBy('sort', 'ASC')
                ->orderBy('id', 'DESC')
                ->get()
        )->header('Cache-Control', 'no-store, private');
    }

    public function save(NoticeSave $request)
    {
        $data = $request->validated();
        $id = $data['id'] ?? null;
        unset($data['id']);
        $notice = $id === null ? new Notice() : Notice::findOrFail($id);

        if (!$notice->fill($data)->save()) {
            return $this->fail([500, '保存失败']);
        }

        return $this->success(true);
    }

    public function update(Request $request)
    {
        $rules = NoticeSave::fieldRules();
        foreach (['title', 'content', 'img_url', 'tags'] as $field) {
            array_unshift($rules[$field], 'sometimes');
        }
        $data = $request->validate(['id' => ['required', 'integer', 'min:1'], ...$rules]);
        $notice = Notice::findOrFail($data['id']);
        unset($data['id']);
        abort_if($data === [], 422, '请提供需要更新的公告字段');
        $notice->fill($data)->saveOrFail();
        return $this->success(true);
    }

    public function show(Request $request)
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        DB::transaction(function () use ($data): void {
            $notice = Notice::query()->lockForUpdate()->findOrFail($data['id']);
            $notice->show = !$notice->show;
            $notice->saveOrFail();
        }, 3);

        return $this->success(true);
    }

    public function drop(Request $request)
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        $notice = Notice::findOrFail($data['id']);
        if (!$notice->delete()) {
            return $this->fail([500, '删除失败']);
        }
        return $this->success(true);
    }

    public function sort(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'list', 'max:1000'],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $ids = $data['ids'];
        DB::transaction(function () use ($ids): void {
            $notices = Notice::query()->whereIntegerInRaw('id', $ids)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($notices->count() === count($ids), 409, '公告已变化，请刷新后重新排序。');
            foreach ($ids as $rank => $id) {
                $notices[$id]->sort = $rank + 1;
                $notices[$id]->saveOrFail();
            }
        }, 3);
        return $this->success(true);
    }
}
