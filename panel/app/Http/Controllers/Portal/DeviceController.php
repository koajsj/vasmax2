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
            $response = $operation();
        } catch (ValidationException $error) {
            return $back->withErrors($error->errors())->withInput($retry);
        } catch (ApiException $error) {
            return $back->withErrors(['portal' => $error->getMessage()])
                ->withInput($retry);
        }

        $device = $response->getData(true)['data'];
        if ($request->routeIs('portal.devices.store') && $device['status'] !== 'enabled') {
            return $back->withErrors(['portal' => '此前登记的设备已停用或撤销，本次没有新建设备。请核对列表。']);
        }
        if ($device['node_sync_failed']) {
            return $back->withErrors(['portal' => $device['status'] === 'enabled'
                ? '设备已保存，有节点报告应用失败。请联系管理员检查节点配置。'
                : '面板已停止发放凭证，有节点报告撤销失败。旧凭证可能仍然有效，请联系管理员。']);
        }
        if (!$device['node_sync_confirmed']) {
            $message = $device['status'] === 'enabled'
                ? '设备记录已保存，尚未收到全部节点确认。请查看节点同步状态。'
                : '面板已停止发放该设备的凭证。节点撤销待确认，离线兼容节点仍可能接受旧凭证。';
            return $back->with('status', $message);
        }

        return $back->with('status', '设备记录已更新，相关节点已确认配置。');
    }
}
