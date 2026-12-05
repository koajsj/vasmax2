<?php

namespace App\Http\Controllers\Portal;

use App\Exceptions\ApiException;
use App\Http\Controllers\V2\VasmaXDeviceController;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class DeviceController
{
    public function __construct(private readonly VasmaXDeviceController $devices)
    {
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->update($request, function () use ($request) {
            $data = $request->validate(['registration_key' => ['required', 'uuid']]);
            $request->headers->set('Idempotency-Key', $data['registration_key']);

            return $this->devices->store($request);
        });
    }

    public function rename(Request $request): RedirectResponse
    {
        return $this->update($request, fn () => $this->devices->rename($request));
    }

    public function state(Request $request): RedirectResponse
    {
        return $this->update($request, fn () => $this->devices->setEnabled($request));
    }

    public function rotate(Request $request): RedirectResponse
    {
        return $this->update($request, fn () => $this->devices->rotate($request));
    }

    public function destroy(Request $request): RedirectResponse
    {
        return $this->update($request, fn () => $this->devices->destroy($request));
    }

    private function update(Request $request, Closure $operation): RedirectResponse
    {
        if (!$request->user()) {
            return redirect()->route('portal.home')->withErrors(['portal' => '请重新登录。']);
        }

        $back = redirect()->route('portal.account', ['section' => 'devices']);
        $retry = $request->routeIs('portal.devices.store')
            ? array_filter($request->only('registration_key', 'name', 'type'), 'is_string')
            : [];
        try {
            $operation();
        } catch (ValidationException $error) {
            return $back->withErrors($error->errors())->withInput($retry);
        } catch (ApiException $error) {
            return $back->withErrors(['portal' => $error->getMessage()])
                ->withInput($retry);
        }

        return $back->with('status', '设备记录已更新。节点应用结果请查看设备状态。');
    }
}
