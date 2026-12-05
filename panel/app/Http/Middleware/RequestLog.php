<?php

namespace App\Http\Middleware;

use App\Models\AdminAuditLog;
use App\Services\Auth\AdminAccess;
use Closure;

class RequestLog
{
    private const SENSITIVE_KEY = '/password|token|secret|(?:^|_)key(?:$|_)|uuid|credential|auth_data|authorization|subscribe_url|captcha|security_card/i';

    public function handle($request, Closure $next)
    {
        if (!in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $response = $next($request);

        try {
            $admin = $request->user();
            if (!$admin || !$admin->is_admin) {
                return $response;
            }

            $action = $this->resolveAction($request->path());
            $path = $request->path();
            $data = preg_match('~/(?:user/(?:create|generate|resetPassword|resetSecret|resetSubscription)|server/vasmax/credentials(?:/|$))~', $path)
                ? array_intersect_key($request->all(), ['id' => true, 'username' => true])
                : $this->redact($request->all());
            if (preg_match('/^(?:ticket|notice)\./', $action)) {
                $data = array_filter($request->only(['id', 'show']), fn ($value) =>
                    is_bool($value) || is_int($value) || (is_string($value) && ctype_digit($value) && strlen($value) <= 10)
                );
            }
            if (preg_match('~/(?:payment|plugin|config|theme)(?:/|$)~', $path)) {
                $data = array_intersect_key($request->all(), array_flip(['id', 'code', 'show', 'enable']));
                $data = array_filter($data, fn ($value) => is_scalar($value) && strlen((string) $value) <= 80);
            }
            if (str_ends_with($path, '/server/manage/parse-share-link')
                || str_contains($path, '/vasmax/initial-setup/')) {
                $data = [];
            }
            if (str_ends_with($path, '/server/manage/save')) {
                $data = array_filter(array_intersect_key($request->all(), array_flip(['id', 'type', 'name'])), 'is_scalar');
            }
            if (str_ends_with($path, '/vasmax/connections/disconnect')) {
                $data = $request->attributes->get('vasmax_disconnect_audit', []);
            }

            AdminAuditLog::insert([
                'admin_id' => $admin->id,
                'action' => $action,
                'method' => $request->method(),
                'uri' => $request->getPathInfo(),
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

    private function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (preg_match(self::SENSITIVE_KEY, (string) $key)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = $this->redact($value);
            }
        }
        return $data;
    }

    private function resolveAction(string $path): string
    {
        // api/v2/{secure_path}/user/update → user.update
        $path = AdminAccess::routePath($path) ?? $path;
        // gift-card/create-template → gift_card.create_template
        $path = str_replace('-', '_', $path);
        // user/update → user.update, server/manage/sort → server_manage.sort
        $segments = explode('/', $path);
        $method = array_pop($segments);
        $resource = implode('_', $segments);

        return $resource . '.' . $method;
    }
}

