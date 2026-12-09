<?php

namespace App\Http\Middleware;

use App\Models\AdminAuditLog;
use App\Services\Auth\AdminAccess;
use Closure;

class RequestLog
{
    private const TARGET_FIELDS = ['id', 'user_id', 'server_id', 'plan_id', 'group_id'];
    private const ROUTE_TARGETS = ['id' => 'id', 'userId' => 'user_id', 'serverId' => 'server_id'];
    private const LOGGED_READS = ['server/vasmax/audit/export', 'vasmax/flows/domains/export'];

    public function handle($request, Closure $next)
    {
        // Use the declared route, never URL parameters or a raw request URI.
        $uri = $request->route()?->uri() ?? '';
        $path = AdminAccess::routePath($uri) ?? $uri;
        $method = $request->method();
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            && !($method === 'GET' && in_array($path, self::LOGGED_READS, true))) {
            return $next($request);
        }

        $response = $next($request);

        try {
            $admin = $request->user();
            if (!$admin || !$admin->is_admin) {
                return $response;
            }

            $action = $this->resolveAction($path);
            $data = $this->auditTargets($request);
            if ($path === 'vasmax/connections/disconnect') {
                // The controller supplies a fixed, validated audit record.
                $data = $request->attributes->get('vasmax_disconnect_audit', []);
            }

            $data['http_status'] = $response->getStatusCode();

            AdminAuditLog::insert([
                'admin_id' => $admin->id,
                'action' => $action,
                'method' => $method,
                'uri' => '/' . ltrim($uri, '/'),
                'request_data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                'ip' => $request->getClientIp(),
                'created_at' => time(),
                'updated_at' => time(),
            ]);
        } catch (\Throwable) {
            \Log::warning('Audit log write failed');
        }

        return $response;
    }

    private function auditTargets($request): array
    {
        // Free text, links and plugin-specific inputs may carry secrets under any name.
        $values = $request->only(self::TARGET_FIELDS);
        foreach (self::ROUTE_TARGETS as $parameter => $field) {
            $value = $request->route($parameter);
            if ($value !== null) {
                $values[$field] = $value;
            }
        }

        return array_filter($values, static fn ($value): bool =>
            (is_int($value) || is_string($value)) && preg_match('/\A[1-9][0-9]{0,9}\z/', (string) $value)
        );
    }

    private function resolveAction(string $path): string
    {
        // server/vasmax/audit/export → server_vasmax_audit.export
        $path = str_replace('-', '_', $path);
        // user/update → user.update, server/manage/sort → server_manage.sort
        $segments = explode('/', $path);
        $method = array_pop($segments);
        $resource = implode('_', $segments);

        return $resource . '.' . $method;
    }
}

