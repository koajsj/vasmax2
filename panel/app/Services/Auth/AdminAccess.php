<?php

namespace App\Services\Auth;

use App\Http\Controllers\VasmaXWebController;
use App\Models\User;
use App\Providers\RouteServiceProvider;
use Illuminate\Http\Request;

final class AdminAccess
{
    public const ROLES = [
        'operations' => ['overview', 'nodes', 'online', 'audit', 'traffic', 'security'],
        'billing' => ['plans', 'security'],
        'observer' => ['overview', 'traffic', 'security'],
    ];

    private const DASHBOARD = ['GET dashboard/vasmax'];
    private const OWN_SECURITY_CARD = [
        'GET security-card/status', 'POST security-card/generate',
        'POST security-card/view', 'POST security-card/disable',
    ];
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
            'GET plan/fetch', 'POST plan/save', 'POST plan/drop', 'POST plan/sort',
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

        $path = self::routePath($request->route()?->uri() ?? '');
        if ($path === null) {
            return false;
        }
        $route = $request->method() . ' ' . $path;
        return $route === 'GET vasmax/admin-session'
            || in_array($route, self::OWN_SECURITY_CARD, true)
            || in_array($route, self::ROUTES[$role], true)
            || (in_array('overview', self::ROLES[$role], true) && in_array($route, self::DASHBOARD, true));
    }

    public static function routePath(string $uri): ?string
    {
        $adminPath = '/' . VasmaXWebController::adminPath() . '/';
        foreach ([RouteServiceProvider::apiPrefix(2), '/api/v2'] as $apiPrefix) {
            $prefix = ltrim($apiPrefix, '/') . $adminPath;
            if (str_starts_with($uri, $prefix)) {
                return substr($uri, strlen($prefix));
            }
        }
        return null;
    }
}
