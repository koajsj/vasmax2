<?php

namespace App\Services\Auth;

use App\Http\Controllers\VasmaXWebController;
use App\Models\User;
use Illuminate\Http\Request;

final class AdminAccess
{
    public const ROLES = [
        'operations' => ['overview', 'nodes', 'online', 'audit', 'traffic'],
        'billing' => ['plans', 'orders', 'payments'],
        'observer' => ['overview', 'traffic'],
    ];

    private const DASHBOARD = ['GET dashboard/vasmax'];
    private const ROUTES = [
        'operations' => [
            'GET vasmax/nodes', 'GET vasmax/connections', 'GET vasmax/connections/lookup',
            'GET vasmax/connections/nodes/{id}', 'GET vasmax/connections/disconnect/{requestId}',
            'POST vasmax/connections/disconnect', 'POST server/manage/parse-share-link',
            'GET server/vasmax/audit', 'GET server/vasmax/audit/domain',
            'GET vasmax/flows/domains', 'GET server/group/fetch',
            'GET server/route/fetch', 'GET vasmax/node-details/{id}',
        ],
        'billing' => [
            'GET plan/fetch', 'POST plan/save', 'POST plan/drop', 'POST plan/update', 'POST plan/sort',
            'GET order/fetch', 'POST order/fetch', 'POST order/detail', 'POST order/cancel',
            'GET payment/fetch', 'GET payment/getPaymentMethods', 'GET payment/callbacks',
            'POST payment/getPaymentForm', 'POST payment/show',
            'GET server/group/fetch', 'GET vasmax/options',
        ],
        'observer' => [],
    ];

    public static function isFull(User $user): bool
    {
        return (bool) $user->is_admin && $user->administrator_role === null;
    }

    public static function allows(User $user, Request $request): bool
    {
        if (self::isFull($user)) {
            return true;
        }

        $role = $user->administrator_role;
        if (!isset(self::ROLES[$role])) {
            return false;
        }

        $prefix = 'api/v2/' . VasmaXWebController::adminPath() . '/';
        $uri = $request->route()?->uri() ?? '';
        if (!str_starts_with($uri, $prefix)) {
            return false;
        }

        $route = $request->method() . ' ' . substr($uri, strlen($prefix));
        return $route === 'GET vasmax/admin-session'
            || in_array($route, self::ROUTES[$role], true)
            || (in_array('overview', self::ROLES[$role], true) && in_array($route, self::DASHBOARD, true));
    }
}
