<?php

namespace App\Http\Controllers\Portal;

use App\Exceptions\ApiException;
use App\Http\Controllers\V1\User\SubscriptionController as SubscriptionApi;
use App\Services\SubscriptionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class SubscriptionController
{
    public function __construct(
        private readonly SubscriptionCatalog $catalog,
        private readonly SubscriptionApi $subscriptions,
    ) {
    }

    public function link(Request $request): JsonResponse
    {
        abort_unless($user = $request->user(), 401, '请重新登录。');
        if ($request->filled('node_id')) {
            return $this->subscriptions->share($request);
        }

        $selection = $request->validate(SubscriptionCatalog::selectionRules());
        $catalog = $this->catalog->forUser($user, $request);
        $url = $catalog['subscribe_url'];
        if (isset($selection['format'])) {
            $formats = isset($selection['protocol'])
                ? collect($catalog['groups'])->firstWhere('id', $selection['protocol'])['formats'] ?? []
                : $catalog['formats'];
            $url = collect($formats)->firstWhere('id', $selection['format'])['url'] ?? null;
        }
        abort_unless($url, 422, '当前订阅链接不可用，请刷新目录。');

        return response()->json(['data' => ['url' => $url]]);
    }

    public function reset(Request $request): RedirectResponse
    {
        if (!$request->user()) {
            return redirect()->route('portal.home')->withErrors(['portal' => '请重新登录。']);
        }
        $back = redirect()->route('portal.account', ['section' => 'subscription']);
        try {
            $this->subscriptions->reset($request);
        } catch (ValidationException $error) {
            return $back->withErrors($error->errors());
        } catch (ApiException $error) {
            return $back->withErrors(['portal' => $error->getMessage()]);
        }

        return $back->with('status', '订阅令牌已轮换，请重新复制账号和设备的订阅链接。');
    }
}
